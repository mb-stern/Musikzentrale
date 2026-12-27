<?php
declare(strict_types=1);

require_once __DIR__ . '/MusicNetwork.php';
require_once __DIR__ . '/MusicCatalog.php';
require_once __DIR__ . '/MusicPlayers.php';
require_once __DIR__ . '/MusicAirPlay.php';

use SymconMusic\MusicCatalog;
use SymconMusic\MusicNetwork;
use SymconMusic\MusicPlayers;
use SymconMusic\MusicAirPlay;

class Musikzentrale extends IPSModule
{
    private const MODULE = '{B9C3C7D5-C578-445A-A123-D2774902CDD0}';
    private const SPEAKER = '{AC4EC68E-0577-4D25-B53E-C43E9857FC74}';
    private const KINDS = ['artist', 'album', 'track', 'station', 'playlist'];
    private const FAVORITE_KINDS = ['album', 'station', 'playlist'];
    private const COMMANDS = ['start', 'pause', 'stop', 'previous', 'next'];
    private const TIMELINE = ['jump_supported', 'position', 'duration', 'position_at', 'queue_index', 'queue_count', 'queue_revision', 'queue_available'];
    private const PLAYBACK_METADATA = [...self::TIMELINE, 'title', 'album', 'artist', 'station', 'radio_text', 'uri', 'cover_url', 'playback_source'];
    private ?MusicNetwork $network = null;

    public function Create()
    {
        parent::Create();
        foreach (['MusicServerList', 'MusicPlayerList'] as $property) {
            $this->RegisterPropertyString($property, '[]');
            $this->RegisterAttributeString('Applied' . $property, '');
        }
        foreach (['Sources', 'Players', 'Selection', 'LastRadio', 'SonosSatellites', 'RecentPlayback', 'Favorites',
            'SonosAirPlayStopped'] as $attribute) {
            $this->RegisterAttributeString($attribute, '{}');
        }
        $this->RegisterTimer('MusicStatus', 0, 'MUSIKZENTRALE_UpdatePlayback($_IPS["TARGET"]);');
        $this->RegisterTimer('SpeechTargetsSync', 0, 'MUSIKZENTRALE_SyncSpeechTargets($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $primary = $this->Primary();
        $this->SetVisualizationType($primary ?
            (defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1) : 0);
        $this->SetTimerInterval('MusicStatus', $primary ? 1000 : 0);
        $this->SetTimerInterval('SpeechTargetsSync', $primary ? 15000 : 0);
        $sources = $this->ApplyMusicActivation('MusicServerList', 'Sources', 'enabled');
        $players = $this->ApplyMusicActivation('MusicPlayerList', 'Players', 'allowed');
        if ($sources || $players) {
            $this->PublishMusicConfiguration();
            $this->RefreshMusicLists();
        }
    }

    private function ApplyMusicActivation(string $property, string $attribute, string $key): bool
    {
        $submitted = $this->ReadPropertyString($property);
        $hash = hash('sha256', $submitted);
        if ($this->ReadAttributeString('Applied' . $property) === $hash) return false;
        $rows = json_decode($submitted, true);
        if (!is_array($rows)) return false;
        $records = $this->Attribute($attribute);
        $edited = false;
        foreach ($rows as $row) {
            $id = $row['Ident'] ?? null;
            $enabled = $row['Enabled'] ?? null;
            $original = $row['WasEnabled'] ?? null;
            if (!is_string($id) || !is_bool($enabled) || !is_bool($original) || $enabled === $original) continue;
            $edited = true;
            if (isset($records[$id])) $records[$id][$key] = $enabled;
        }
        if ($edited) $this->Store($attribute, $records);
        $this->WriteAttributeString('Applied' . $property, $hash);
        return $edited;
    }

    private function Primary(): bool
    {
        $instances = IPS_GetInstanceListByModuleID(self::MODULE);
        return $instances !== [] && min($instances) === $this->InstanceID;
    }

    public function GetVisualizationTile(): string
    {
        return $this->Primary() ? file_get_contents(__DIR__ . '/tile.html') : '';
    }

    protected function Network(): MusicNetwork
    {
        return $this->network ??= new MusicNetwork();
    }

    private function Attribute(string $name): array
    {
        return json_decode($this->ReadAttributeString($name), true) ?? [];
    }

    private function Store(string $name, array $value): void
    {
        $this->WriteAttributeString($name, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function Players(): array
    {
        return array_filter(array_diff_key($this->Attribute('Players'), $this->Attribute('SonosSatellites')),
            static fn (array $player): bool => ($player['provider'] ?? '') !== 'airplay' ||
                !MusicNetwork::isAppleTV($player));
    }

    protected function AirPlay(string $action, array $data): array
    {
        return (new MusicAirPlay($this->Network(), $this->InstanceID))->call($action, $data);
    }

    private function AirPlayTarget(array $target, string $action, array $data = []): array
    {
        $sonosMembers = [];
        if ($action === 'play') $data['sonos'] = str_starts_with(strtolower($target['model'] ?? ''), 'sonos');
        if (in_array($action, ['play', 'start', 'next', 'previous', 'queue_play', 'seek'], true)) {
            $players = $this->Players();
            foreach ($players as $player) {
                if ($player['provider'] !== 'sonos' || parse_url($player['url'], PHP_URL_HOST) !== $target['url']) continue;
                if ($action === 'play') $data['sonos'] = true;
                $volume = (new MusicPlayers($this->Network()))->readVolume($player, []);
                if ($volume === null) throw new RuntimeException('Die aktuelle Sonos-Lautstärke konnte nicht gelesen werden.');
                $data['initial_volume'] = $volume;
                $sonosMembers = $this->Snapshot()[$player['id']]['members'] ?? [$player['id']];
                break;
            }
        }
        $result = $this->AirPlay($action, ['recipient' => $target['uid'], 'address' => $target['url']] + $data);
        if ($sonosMembers !== []) $this->RememberSonosAirPlayStop($sonosMembers, false);
        return $result;
    }

    private function BufferArray(string $name): array
    {
        return json_decode($this->GetBuffer($name), true) ?? [];
    }

    private function StoreBuffer(string $name, array $data): void
    {
        $this->SetBuffer($name, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function Sources(): array
    {
        return [MusicCatalog::RADIO['id'] => MusicCatalog::RADIO] + array_filter(
            $this->Attribute('Sources'),
            static fn (array $source): bool => $source['enabled'] ?? true
        );
    }

    private function Player(array $targets, string $id): array
    {
        if (!isset($targets[$id]) || empty($targets[$id]['allowed'])) {
            throw new RuntimeException('Dieser Player ist in Symcon nicht freigegeben.');
        }
        return $targets[$id];
    }

    private function Server(array $target): array
    {
        $sourceId = $target['source_id'] ?? '';
        return $sourceId === '' ? [] : ($this->Attribute('Sources')[$sourceId] ??
            throw new RuntimeException('Der LMS-Server dieses Players ist nicht mehr eingerichtet.'));
    }

    public function DiscoverMusic(): string
    {
        return $this->ScanMusic(true, true, '');
    }

    public function DiscoverServers(string $activation = ''): string
    {
        return $this->ScanMusic(true, false, $activation);
    }

    public function DiscoverPlayers(string $activation = ''): string
    {
        return $this->ScanMusic(false, true, $activation);
    }

    private function ScanMusic(bool $scanServers, bool $scanPlayers, string $activation): string
    {
        try {
            $knownServers = $this->MusicServerRows();
            $knownPlayers = $this->Players();
            $network = $this->Network();
            $api = new MusicPlayers($network);
            $airPlay = $scanPlayers ? $network->discoverAirPlay() : [];
            try {
                $candidates = $scanServers && $scanPlayers ? $network->discover()
                    : $network->discoverScope($scanServers ? 'servers' : 'players');
            } catch (RuntimeException $error) {
                if ($airPlay === []) throw $error;
                $candidates = [];
            }
            $players = $this->Attribute('Players');
            $sources = [];
            $networks = [];
            $deadline = microtime(true) + 8;
            foreach ($candidates as $candidate) {
                if ($candidate['provider'] !== 'upnp') {
                    if ($scanServers) $sources[] = $candidate;
                    continue;
                }
                if (!$scanPlayers || microtime(true) >= $deadline) continue;
                $host = parse_url($candidate['url'], PHP_URL_HOST);
                $key = $host . '|' . (int) parse_url($candidate['url'], PHP_URL_PORT);
                if (isset($networks[$key])) continue;
                $networks[$key] = true;
                try {
                    $target = $api->describe('http://' . $host, $candidate['url']);
                    $this->RememberPlayer($players, $target);
                    if ($target['provider'] !== 'sonos') continue;
                    foreach ($api->sonosGroups($target) as $group) {
                        foreach ($group as $uid => $location) {
                            $id = MusicPlayers::id('sonos', $uid);
                            $memberHost = (string) parse_url($location, PHP_URL_HOST);
                            if ((!empty($players[$id]['model']) && parse_url($players[$id]['url'], PHP_URL_HOST) === $memberHost) ||
                                !MusicNetwork::isLocalIp($memberHost) ||
                                microtime(true) >= $deadline) continue;
                            $member = $api->describe('http://' . $memberHost, $location);
                            if ($member['id'] === $id) $this->RememberPlayer($players, $member);
                        }
                    }
                } catch (RuntimeException) {
                    // An advertisement is insufficient to admit a device.
                }
            }
            $saved = $this->Attribute('Sources');
            $catalog = new MusicCatalog($network);
            $checked = [];
            $deadline = microtime(true) + 6;
            foreach ($sources as $candidate) {
                if (microtime(true) >= $deadline) break;
                $provider = $candidate['provider'];
                if (!in_array($provider, ['lms', 'plex'], true)) continue;
                try {
                    $url = MusicNetwork::endpoint($candidate['url']);
                    $id = MusicPlayers::id($provider, $url);
                    if (isset($checked[$id]) || isset($saved[$id])) continue;
                    $checked[$id] = true;
                    $server = ['id' => $id, 'provider' => $provider, 'url' => $url,
                        'name' => $candidate['name'], 'token' => '', 'user' => '', 'password' => '', 'enabled' => true];
                    $catalog->probe($server);
                    $saved[$id] = $server;
                } catch (RuntimeException) {
                    // Keep servers requiring configuration in the discovery list.
                }
            }
            if ($scanServers) {
                $this->StoreBuffer('DiscoveredSources', $sources);
                $this->Store('Sources', $saved);
            }
            if ($scanPlayers) {
                foreach ($saved as $server) {
                    if ($server['provider'] !== 'lms') continue;
                    try {
                        foreach ($api->discoverLms($server) as $target) $this->RememberPlayer($players, $target);
                    } catch (RuntimeException) {}
                }
                $nativeModels = [];
                foreach ($players as $target) {
                    if (!in_array($target['provider'], ['sonos', 'bose'], true)) continue;
                    $host = parse_url($target['url'], PHP_URL_HOST);
                    $nativeModels[$host] = ($target['model'] ?? '') ?: ($target['provider'] === 'sonos' ? 'Sonos' : 'Bose');
                }
                foreach ($airPlay as $receiver) {
                    if (MusicNetwork::isAppleTV($receiver)) continue;
                    $receiver['model'] = $nativeModels[$receiver['url']] ?? $receiver['model'];
                    $this->RememberPlayer($players, ['id' => MusicPlayers::id('airplay', $receiver['uid']),
                        'provider' => 'airplay'] + $receiver);
                }
                $this->Store('Players', $players);
                $this->SetBuffer('SonosGroups', '');
                $this->SonosGroups($players);
            }
            $this->PublishMusicConfiguration();
            $this->RefreshMusicLists($activation);
            $newServers = count(array_diff_key($this->MusicServerRows(), $knownServers));
            $newPlayers = array_diff_key($this->Players(), $knownPlayers);
            $newAirPlay = count(array_filter($newPlayers, static fn ($player) => $player['provider'] === 'airplay'));
            $otherPlayers = count($newPlayers) - $newAirPlay;
            $found = [];
            if ($newServers > 0) $found[] = $newServers . ($newServers === 1 ? ' neuer Musikserver' : ' neue Musikserver');
            if ($otherPlayers > 0) $found[] = $otherPlayers . ($otherPlayers === 1 ? ' neues Wiedergabegerät' : ' neue Wiedergabegeräte');
            if ($newAirPlay > 0) $found[] = $newAirPlay . ($newAirPlay === 1 ? ' neuer AirPlay-Empfänger' : ' neue AirPlay-Empfänger');
            $empty = $scanServers && $scanPlayers ? 'Keine neuen Musikserver oder Wiedergabegeräte gefunden.'
                : ($scanServers ? 'Keine neuen Musikserver gefunden.' : 'Keine neuen Wiedergabegeräte gefunden.');
            $summary = $found === [] ? $empty
                : implode(', ', $found) . ' gefunden.';
            return $summary;
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    private function RememberPlayer(array &$players, array $target): void
    {
        $old = $players[$target['id']] ?? [];
        if ($target['name'] === '') $target['name'] = $old['name'] ?? $target['uid'];
        if (trim($target['model'] ?? '') === '') $target['model'] = $old['model'] ?? '';
        if (isset($old['custom_name'])) {
            $target['name'] = $old['custom_name'];
            $target['custom_name'] = $old['custom_name'];
        }
        $players[$target['id']] = $target + ['allowed' => $old['allowed'] ?? true, 'av' => $old['av'] ?? ''];
    }

    public function SaveMusicServer(string $provider, string $url, string $name, string $token, string $user, string $password): string
    {
        try {
            $this->StoreMusicServer($provider, $url, $name, $token, $user, $password);
            $this->RefreshMusicLists();
            return 'Musikserver gespeichert und Verbindung geprüft.';
        } catch (RuntimeException $error) {
            $this->RefreshMusicLists();
            return $error->getMessage();
        }
    }

    private function StoreMusicServer(string $provider, string $url, string $name, string $token, string $user,
        string $password, string $previousId = '', ?bool $enabled = null): void
    {
        if (!in_array($provider, ['lms', 'plex'], true)) throw new RuntimeException('Bitte Plex oder LMS auswählen.');
        $url = MusicNetwork::endpoint($url);
        foreach ([$name, $token, $user, $password] as $value) {
            if (strlen($value) > 512 || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new RuntimeException('Ungültige Serverangabe.');
        }
        $id = MusicPlayers::id($provider, $url);
        $all = $this->Attribute('Sources');
        $moving = $previousId !== '' && $previousId !== $id;
        if ($moving && isset($all[$id])) throw new RuntimeException('Diese Serveradresse ist bereits eingerichtet.');
        $prior = $all[$id] ?? [];
        $source = ['id' => $id, 'provider' => $provider, 'url' => $url,
            'name' => trim($name) ?: (string) ($prior['name'] ?? strtoupper($provider)),
            'token' => $provider === 'plex' ? ($token ?: ($prior['token'] ?? '')) : '',
            'user' => $provider === 'lms' ? ($user ?: ($prior['user'] ?? '')) : '',
            'password' => $provider === 'lms' ? ($password ?: ($prior['password'] ?? '')) : '',
            'enabled' => $enabled ?? $prior['enabled'] ?? $all[$previousId]['enabled'] ?? true];
        (new MusicCatalog($this->Network()))->probe($source);
        $players = $this->Attribute('Players');
        if ($moving && isset($all[$previousId])) {
            unset($all[$previousId]);
            $players = array_filter($players, static fn ($target) => ($target['source_id'] ?? '') !== $previousId);
        }
        if ($provider === 'lms') {
            foreach ((new MusicPlayers($this->Network()))->discoverLms($source) as $target) {
                $this->RememberPlayer($players, $target);
            }
        }
        $all[$id] = $source;
        $this->Store('Sources', $all);
        $this->Store('Players', $players);
        if ($moving) {
            $discovered = array_filter($this->BufferArray('DiscoveredSources'), static function (array $candidate) use ($previousId): bool {
                try {
                    return MusicPlayers::id($candidate['provider'], MusicNetwork::endpoint($candidate['url'])) !== $previousId;
                } catch (RuntimeException) {
                    return true;
                }
            });
            $this->StoreBuffer('DiscoveredSources', array_values($discovered));
        }
        $this->PublishMusicConfiguration();
    }

    public function DeleteMusicServer(string $id, string $activation = ''): string
    {
        $sources = $this->Attribute('Sources');
        if (!isset($sources[$id])) return 'Bitte einen eingerichteten Musikserver wählen.';
        unset($sources[$id]);
        $players = array_filter($this->Attribute('Players'), static fn ($target) => ($target['source_id'] ?? '') !== $id);
        $this->Store('Sources', $sources);
        $this->Store('Players', $players);
        $this->PublishMusicConfiguration();
        $this->RefreshMusicLists($activation);
        return 'Musikserver und seine zugehörigen Player entfernt.';
    }

    public function DeleteSelectedMusicServer(string $choice, string $provider, string $url): string
    {
        try {
            $editedId = MusicPlayers::id($provider, MusicNetwork::endpoint($url));
            if ($choice === '' || $choice !== $editedId) {
                return 'Bitte den Server, dessen Zugang gelöscht werden soll, oben nochmals auswählen.';
            }
            return $this->DeleteMusicServer($choice);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function AddPlayer(string $address, string $activation = ''): string
    {
        try {
            $api = new MusicPlayers($this->Network());
            $target = $api->describe('http://' . trim($address));
            $targets = $this->Attribute('Players');
            $this->RememberPlayer($targets, $target);
            $this->Store('Players', $targets);
            $this->PublishMusicConfiguration();
            return 'Player gefunden und in der Liste aktualisiert.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            $this->RefreshMusicLists($activation);
        }
    }

    public function SetPlayerAllowed(string $id, bool $allowed): string
    {
        $targets = $this->Attribute('Players');
        if (!isset($targets[$id])) return 'Bitte einen Player wählen.';
        if ($targets[$id]['allowed'] === $allowed) return '';
        $targets[$id]['allowed'] = $allowed;
        $this->Store('Players', $targets);
        $this->PublishMusicConfiguration();
        return $allowed ? 'Player freigegeben.' : 'Player ausgeblendet.';
    }

    public function SetMusicServerEnabled(string $id, bool $enabled): void
    {
        $sources = $this->Attribute('Sources');
        if (!isset($sources[$id]) || ($sources[$id]['enabled'] ?? true) === $enabled) return;
        $sources[$id]['enabled'] = $enabled;
        $this->Store('Sources', $sources);
        $this->PublishMusicConfiguration();
    }

    private function ServerListValues(): array
    {
        return array_values(array_map(static fn (array $server): array => [
            'Ident' => $server['id'], 'WasEnabled' => $server['enabled'],
            'Enabled' => $server['enabled'], 'Name' => $server['name'],
            'Provider' => $server['provider'] === 'plex' ? 'Plex' : 'LMS', 'Address' => $server['url'],
            'Connection' => $server['saved'] ? 'Eingerichtet' : 'Einrichtung erforderlich',
            'deletable' => $server['saved'],
        ], $this->MusicServerRows()));
    }

    private function PlayerListValues(): array
    {
        return array_values(array_map(static fn (array $player): array => [
            'Ident' => $player['id'], 'WasEnabled' => $player['allowed'],
            'Enabled' => $player['allowed'], 'Name' => $player['name'],
            'Provider' => ['sonos' => 'Sonos', 'bose' => 'Bose', 'lms' => 'LMS', 'airplay' => 'AirPlay'][$player['provider']],
            'Model' => ($player['model'] ?? '') ?: '—',
            'Address' => in_array($player['provider'], ['lms', 'airplay'], true) ? $player['url'] : parse_url($player['url'], PHP_URL_HOST),
        ], $this->Players()));
    }

    private function RefreshMusicLists(string $activation = ''): void
    {
        $pending = json_decode($activation, true) ?? [];
        foreach (['MusicServerList' => $this->ServerListValues(), 'MusicPlayerList' => $this->PlayerListValues()] as $name => $rows) {
            foreach ($rows as &$row) {
                if (is_bool($pending[$name][$row['Ident']] ?? null)) $row['Enabled'] = $pending[$name][$row['Ident']];
            }
            unset($row);
            $this->UpdateFormField($name, 'values', json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 16, JSON_THROW_ON_ERROR);
        $form['elements'][0]['items'][0]['values'] = $this->ServerListValues();
        $form['elements'][1]['items'][0]['values'] = $this->PlayerListValues();
        $captureActivation = <<<'PHP'
            $draft = [];
            foreach (['MusicServerList' => $MusicServerList ?? [], 'MusicPlayerList' => $MusicPlayerList ?? []] as $name => $rows) {
                foreach ($rows as $row) {
                    if (!empty($row['Ident']) && isset($row['Enabled'], $row['WasEnabled']) &&
                        $row['Enabled'] !== $row['WasEnabled']) {
                        $draft[$name][$row['Ident']] = (bool) $row['Enabled'];
                    }
                }
            }
            $activation = json_encode($draft);
            PHP;
        foreach ($form['elements'] as &$panel) {
            $panel['items'][1]['onClick'] = $captureActivation . "\n" . $panel['items'][1]['onClick'];
            $list = &$panel['items'][0];
            foreach (['onEdit', 'onAdd', 'onDelete'] as $event) {
                if (isset($list[$event])) $list[$event] = $captureActivation . "\n" . $list[$event];
            }
            unset($list);
        }
        unset($panel);
        if (!$this->Primary()) {
            array_unshift($form['actions'], ['type' => 'Label', 'caption' => 'Die erste Musikzentrale stellt die Kachel bereit.']);
        }
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function ServerRowForm(string $id): string
    {
        $server = $this->MusicServerRows()[$id] ?? [];
        $lms = ($server['provider'] ?? 'lms') === 'lms';
        $form = $id === '' ? [
            'type' => 'Select', 'name' => 'EditServerProvider', 'caption' => 'Servertyp', 'value' => 'lms',
            'options' => [['caption' => 'LMS', 'value' => 'lms'], ['caption' => 'Plex', 'value' => 'plex']],
            'onChange' => 'MUSIKZENTRALE_ShowServerCredentials($id, $EditServerProvider);',
        ] : ['type' => 'Label', 'caption' => $lms ? 'LMS' : 'Plex'];
        return json_encode([
            $form,
            ['type' => 'ValidationTextBox', 'name' => 'EditServerName', 'caption' => 'Name', 'value' => $server['name'] ?? ''],
            ['type' => 'ValidationTextBox', 'name' => 'EditServerAddress', 'caption' => 'Lokale Serveradresse mit Port',
                'value' => $server['url'] ?? '', 'validate' => '^\s*\S.*$'],
            ['type' => 'PasswordTextBox', 'name' => 'EditPlexToken', 'caption' => 'Plex-Token', 'visible' => !$lms, 'value' => ''],
            ['type' => 'ValidationTextBox', 'name' => 'EditLmsUser', 'caption' => 'LMS-Benutzer (optional)', 'visible' => $lms,
                'value' => $this->Attribute('Sources')[$id]['user'] ?? ''],
            ['type' => 'PasswordTextBox', 'name' => 'EditLmsPassword', 'caption' => 'LMS-Passwort (optional)', 'visible' => $lms, 'value' => ''],
            ...(!empty($server['saved']) ? [['type' => 'Label', 'caption' => 'Leere Zugangsfelder behalten die gespeicherten Werte dieser Adresse.']] : []),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function ServerEditValues(string $json): array
    {
        $values = json_decode($json, true, 5);
        if (!is_array($values) || array_keys($values) !== [0, 1, 2, 3, 4] ||
            ($values[0] !== null && !is_string($values[0])) ||
            count(array_filter(array_slice($values, 1), 'is_string')) !== 4) {
            throw new RuntimeException('Ungültige Serverangabe.');
        }
        return $values;
    }

    public function AddServerRow(string $provider, string $json, string $activation = ''): string
    {
        try {
            [$address, $name, $token, $user, $password] = $this->ServerEditValues($json);
            $this->StoreMusicServer($provider, $address ?? '', $name, $token, $user, $password);
            return 'Musikserver gespeichert und Verbindung geprüft.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            $this->RefreshMusicLists($activation);
        }
    }

    public function EditServerRow(string $id, bool $enabled, string $json, string $activation = ''): string
    {
        try {
            $server = $this->MusicServerRows()[$id] ?? null;
            if ($server === null) return 'Dieser Musikserver ist nicht mehr in der Liste.';
            [$address, $name, $token, $user, $password] = $this->ServerEditValues($json);
            $previousUser = $this->Attribute('Sources')[$id]['user'] ?? '';
            if ($address !== null && $server['saved'] && trim($address) === $server['url'] &&
                trim($name) === $server['name'] && $token === '' && $password === '' &&
                ($user === '' || $user === $previousUser) && $enabled !== $server['enabled']) {
                // A change to activation alone does not need a new connection test.
                $this->SetMusicServerEnabled($id, $enabled);
                return '';
            }
            if ($address !== null) {
                $this->StoreMusicServer($server['provider'], $address, $name, $token, $user, $password, $id,
                    $server['saved'] ? $enabled : true);
                return 'Musikserver gespeichert und Verbindung geprüft.';
            }
            if (!$server['saved'] && $enabled) return 'Bitte zuerst den Zugang in dieser Zeile einrichten.';
            $this->SetMusicServerEnabled($id, $enabled);
            return '';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            $this->RefreshMusicLists($activation);
        }
    }

    public function PlayerRowForm(string $id): string
    {
        $player = $this->Players()[$id] ?? null;
        $address = ['type' => 'ValidationTextBox', 'name' => 'EditPlayerAddress',
            'caption' => 'Sonos- oder Bose-IPv4-Adresse', 'value' => ''];
        $form = [$address];
        if ($player !== null) {
            $address['value'] = parse_url($player['url'], PHP_URL_HOST);
            $form = [
                ['type' => 'ValidationTextBox', 'name' => 'EditPlayerName', 'caption' => 'Name',
                    'value' => $player['name'], 'validate' => '^\s*\S.*$'],
                match ($player['provider']) {
                    'lms' => ['type' => 'Label', 'caption' => 'LMS-Server · ' . $player['url']],
                    'airplay' => ['type' => 'Label', 'caption' => 'AirPlay · ' . $player['url']],
                    default => $address,
                },
            ];
        }
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function EditPlayerRow(string $id, bool $enabled, string $json, string $activation = ''): string
    {
        try {
            $targets = $this->Attribute('Players');
            if (!isset($targets[$id])) return 'Dieser Player ist nicht mehr in der Liste.';
            $values = json_decode($json, true, 5);
            if (!is_array($values) || array_keys($values) !== [0, 1]) return 'Ungültige Playerangabe.';
            [$name, $address] = $values;
            if ($name === null && $address === null) {
                $this->SetPlayerAllowed($id, $enabled);
                return '';
            }
            if (!is_string($name) || trim($name) === '' || strlen($name) > 127 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                return 'Bitte einen gültigen Playernamen eingeben.';
            }
            $name = trim($name);
            $player = $targets[$id];
            if (!in_array($player['provider'], ['lms', 'airplay'], true)) {
                if (!is_string($address) || !MusicNetwork::isLocalIp(trim($address))) return 'Bitte eine lokale IPv4-Adresse eingeben.';
                $address = trim($address);
                if ($address !== parse_url($player['url'], PHP_URL_HOST)) {
                    $remote = (new MusicPlayers($this->Network()))->describe('http://' . $address);
                    if ($remote['id'] !== $id) return 'Unter dieser Adresse antwortet ein anderer Player.';
                    $this->RememberPlayer($targets, $remote);
                }
            }
            if ($name !== $player['name']) {
                $targets[$id]['name'] = $name;
                $targets[$id]['custom_name'] = $name;
            }
            $targets[$id]['allowed'] = $enabled;
            if ($targets[$id] !== $player) {
                $this->Store('Players', $targets);
                $this->PublishMusicConfiguration();
            }
            return '';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            $this->RefreshMusicLists($activation);
        }
    }

    private function MusicServerRows(): array
    {
        $rows = array_map(static fn (array $server): array => [
            'id' => $server['id'], 'provider' => $server['provider'], 'url' => $server['url'],
            'name' => $server['name'], 'saved' => true, 'enabled' => $server['enabled'] ?? true,
        ], $this->Attribute('Sources'));
        foreach ($this->BufferArray('DiscoveredSources') as $server) {
            try {
                $url = MusicNetwork::endpoint($server['url']);
            } catch (RuntimeException) {
                continue;
            }
            $id = MusicPlayers::id($server['provider'], $url);
            $rows[$id] ??= [
                'id' => $id, 'provider' => $server['provider'], 'url' => $url,
                'name' => $server['name'], 'saved' => false, 'enabled' => false,
            ];
        }
        return $rows;
    }

    public function ShowServerCredentials(string $provider): void
    {
        if (!in_array($provider, ['plex', 'lms'], true)) return;
        $lms = $provider === 'lms';
        $this->UpdateFormField('EditPlexToken', 'visible', !$lms);
        $this->UpdateFormField('EditLmsUser', 'visible', $lms);
        $this->UpdateFormField('EditLmsPassword', 'visible', $lms);
    }

    private function Snapshot(): array
    {
        return $this->BufferArray('Playback');
    }

    public function UpdatePlayback(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY || !$this->Primary()) return;
        $before = $this->Attribute('SonosSatellites');
        $this->SonosGroups($this->Players());
        $targets = array_filter($this->Players(), static fn ($row) => $row['allowed']);
        if ($targets !== []) {
            // Refresh a changed/playing room first. Reserve rotation slots for idle players
            // so that playback launched by another app is still discovered.
            $ids = array_keys($targets);
            $snapshot = $this->Snapshot();
            $pending = array_values(array_intersect($this->BufferArray('PlaybackRefresh'), $ids));
            $active = array_values(array_filter($ids, static function ($id) use ($snapshot) {
                $row = $snapshot[$id] ?? [];
                return in_array($row['state'] ?? '', ['playing', 'buffering'], true)
                    && (empty($row['group_id']) || $row['group_id'] === $id);
            }));
            $step = (int) $this->GetBuffer('StatusStep');
            $turn = (int) $this->GetBuffer('ActiveStep');
            $first = $pending[0] ?? ($active ? $active[$turn % count($active)] : null);
            $deadline = microtime(true) + 0.45;
            $done = [];
            if ($first !== null) {
                $this->ReadPlayer($targets[$first], $targets);
                $this->AdvanceBose($first);
                $done[] = $first;
                if (!$pending) $this->SetBuffer('ActiveStep', (string) (($turn + 1) % count($active)));
            }
            for ($n = 0; $n < count($ids) && count($done) < 3; ++$n) {
                if (microtime(true) >= $deadline && count($done) >= 2) break;
                $id = $ids[$step % count($ids)];
                $step = ($step + 1) % count($ids);
                if ($id === $first) continue;
                $this->ReadPlayer($targets[$id], $targets);
                $this->AdvanceBose($id);
                $done[] = $id;
            }
            $this->SetBuffer('StatusStep', (string) $step);
            if ($pending) $this->StoreBuffer('PlaybackRefresh', array_values(array_diff($this->BufferArray('PlaybackRefresh'), $done)));
            $this->RefreshSonosGroupSnapshots($targets);
        }
        if ($before !== $this->Attribute('SonosSatellites')) {
            $this->PublishMusicConfiguration();
        } else {
            $this->PublishPlayback($targets);
        }
    }

    private function QueuePlaybackRefresh(string $id): void
    {
        $pending = array_values(array_unique([...$this->BufferArray('PlaybackRefresh'), $id]));
        $this->StoreBuffer('PlaybackRefresh', array_slice($pending, -24));
    }

    private function RememberVolume(string $id, int $level): void
    {
        $snapshot = $this->Snapshot();
        if (!isset($snapshot[$id])) {
            $this->QueuePlaybackRefresh($id);
            return;
        }
        $snapshot[$id]['volume'] = $level;
        $this->StoreBuffer('Playback', $snapshot);
    }

    private function RememberSonosPause(string $coordinator, bool $paused): void
    {
        $current = $this->BufferArray('SonosPaused');
        if (isset($current[$coordinator]) === $paused) return;
        if ($paused) {
            $current[$coordinator] = true;
        } else {
            unset($current[$coordinator]);
        }
        $this->StoreBuffer('SonosPaused', $current);
    }

    private function SonosPlaybackState(string $coordinator, string $reported): string
    {
        // Sonos can report STOPPED after accepting Pause for a live stream.
        if ($reported === 'stopped' && isset($this->BufferArray('SonosPaused')[$coordinator])) return 'paused';
        if ($reported === 'playing' || $reported === 'buffering') $this->RememberSonosPause($coordinator, false);
        return $reported;
    }

    private function StoppedSonosAirPlay(): array
    {
        $stopped = $this->Attribute('SonosAirPlayStopped');
        $previous = $this->BufferArray('SonosAirPlayStopped');
        if ($previous !== []) {
            $stopped += $previous;
            $this->Store('SonosAirPlayStopped', $stopped);
            $this->SetBuffer('SonosAirPlayStopped', '');
        }
        return $stopped;
    }

    private function RememberSonosAirPlayStop(array $members, bool $stopping): void
    {
        $stopped = $this->StoppedSonosAirPlay();
        $previous = $stopped;
        $record = ['pending_until' => time() + 4];
        $playing = $this->BufferArray('SonosRestartEvidence');
        $previousPlaying = $playing;
        foreach ($members as $id) {
            unset($stopped[$id], $playing[$id]);
            if ($stopping) $stopped[$id] = $record;
        }
        if ($stopped !== $previous) $this->Store('SonosAirPlayStopped', array_slice($stopped, -64, null, true));
        if ($playing !== $previousPlaying) $this->StoreBuffer('SonosRestartEvidence', $playing);
    }

    private function SonosStatusAfterAirPlayStop(string $coordinator, array $members, array $status): string
    {
        $state = $status['state'];
        $stopped = $this->StoppedSonosAirPlay()[$coordinator] ?? null;
        if ($stopped === null) return $state;
        $uri = $status['uri'] ?? '';
        $airplay = ($status['playback_source'] ?? '') === 'airplay';
        if ($uri !== '' && !$airplay) {
            $this->RememberSonosAirPlayStop($members, false);
            return $state;
        }
        // A retained AirPlay transport can alternate between paused and stale playing reports.
        // Two consistent playing observations confirm an external restart.
        $playing = $this->BufferArray('SonosRestartEvidence');
        $observation = $playing[$coordinator] ?? null;
        if ($state === 'playing' && $airplay && $uri !== '' && time() >= $stopped['pending_until']) {
            $now = microtime(true);
            if (($observation['uri'] ?? '') === $uri && $now - $observation['time'] < 30) {
                if ($now - $observation['time'] >= 1) {
                    $this->RememberSonosAirPlayStop($members, false);
                    return $state;
                }
            } else {
                $playing[$coordinator] = ['uri' => $uri, 'time' => $now];
                $this->StoreBuffer('SonosRestartEvidence', $playing);
            }
        } elseif ($observation !== null) {
            unset($playing[$coordinator]);
            $this->StoreBuffer('SonosRestartEvidence', $playing);
        }
        return $state === 'unavailable' ? $state : 'stopped';
    }

    private function RefreshTransport(array $target, array $members, array $targets, MusicPlayers $api, bool $stoppedAirPlay = false): void
    {
        if ($target['provider'] !== 'sonos') {
            $this->ReadPlayer($target, $targets);
            return;
        }
        if ($stoppedAirPlay) {
            $this->RememberSonosAirPlayStop($members, true);
            $this->QueuePlaybackRefresh($target['id']);
            $transport = 'stopped';
        } else {
            try {
                $transport = $this->SonosPlaybackState($target['id'], $api->sonosTransportState($target));
            } catch (RuntimeException) {
                $this->QueuePlaybackRefresh($target['id']);
                return;
            }
        }
        $snapshot = $this->Snapshot();
        foreach ($members as $id) {
            if ($transport === 'unavailable' || !($snapshot[$id]['status_known'] ?? false) ||
                ($snapshot[$id]['group_id'] ?? '') !== $target['id']) {
                $this->QueuePlaybackRefresh($id);
                continue;
            }
            $snapshot[$id]['state'] = $transport;
        }
        $this->StoreBuffer('Playback', $snapshot);
    }

    private function FinishManagedAirPlayStop(string $sender, ?array $sonos, array $members, array $targets, MusicPlayers $api): void
    {
        $snapshot = $this->Snapshot();
        if (isset($snapshot[$sender])) {
            $snapshot[$sender]['state'] = 'stopped';
            $this->StoreBuffer('Playback', $snapshot);
        }
        $this->QueuePlaybackRefresh($sender);
        if ($sonos === null) return;

        // Stopping our AirPlay sender ends the stream. Also stop the receiver's
        // transport so Sonos does not keep the old session as a paused source.
        try {
            $api->transport($sonos, [], 'stop');
        } catch (RuntimeException $error) {
            $this->SendDebug('AirPlay-Stopp', $error->getMessage(), 0);
        }
        $this->RememberSonosPause($sonos['id'], false);
        $this->RefreshTransport($sonos, $members, $targets, $api, true);
    }

    private function SonosGroups(array $targets): array
    {
        $saved = $this->BufferArray('SonosGroups');
        if (($saved['time'] ?? 0) >= time() - 5) return $saved['groups'];
        $groups = [];
        $examined = [];
        $satellites = $this->Attribute('SonosSatellites');
        $previous = $satellites;
        $api = new MusicPlayers($this->Network());
        foreach ($targets as $target) {
            if ($target['provider'] !== 'sonos' || isset($examined[$target['uid']]) || isset($satellites[$target['id']])) continue;
            try {
                $bonded = [];
                foreach ($api->sonosGroups($target, $bonded) as $leader => $members) {
                    $groups[$leader] = $members;
                    $examined += $members;
                }
                $satellites += array_fill_keys($bonded, true);
            } catch (RuntimeException) {}
        }
        foreach ($examined as $uid => $location) unset($satellites[MusicPlayers::id('sonos', $uid)]);
        if ($satellites !== $previous) $this->Store('SonosSatellites', $satellites);
        $this->StoreBuffer('SonosGroups', ['time' => time(), 'groups' => $groups]);
        return $groups;
    }

    private function ReadPlayer(array $target, array $targets): array
    {
        $last = $this->Snapshot();
        $id = $target['id'];
        $api = new MusicPlayers($this->Network());
        $row = ['target_id' => $id, 'target_name' => $target['name'], 'allowed' => true, 'volume_max' => 100];
        $members = [$id];
        $coordinator = $id;
        try {
            $reader = $target;
            if ($target['provider'] === 'sonos') {
                foreach ($this->SonosGroups($targets) as $leader => $rooms) {
                    if (!isset($rooms[$target['uid']])) continue;
                    $members = array_map(static fn ($uid) => MusicPlayers::id('sonos', $uid), array_keys($rooms));
                    $coordinator = MusicPlayers::id('sonos', $leader);
                    if (isset($targets[$coordinator])) {
                        $reader = $targets[$coordinator];
                    } elseif (MusicNetwork::isLocalIp((string) parse_url($rooms[$leader], PHP_URL_HOST))) {
                        $reader = $api->describe('http://' . parse_url($rooms[$leader], PHP_URL_HOST), $rooms[$leader]);
                    }
                    break;
                }
            }
            $status = $target['provider'] === 'airplay'
                ? $this->AirPlayStatus($target)
                : $api->status($target, $this->Server($target), $reader, true, $last[$id] ?? []);
            if ($target['provider'] === 'sonos') {
                $status['state'] = $this->SonosPlaybackState($coordinator, $status['state']);
                $status['state'] = $this->SonosStatusAfterAirPlayStop($coordinator, $members, $status);
                if (!isset($status['volume']) && isset($last[$id]['volume'])) $status['volume'] = $last[$id]['volume'];
                if (str_starts_with($status['uri'] ?? '', 'x-sonos-htastream:')) $status['tv_seen_at'] = microtime(true);
                if ($status['state'] === 'paused' && empty($status['input_changed']) && empty($last[$id]['tv_seen_at']) && ($last[$id]['group_id'] ?? '') === $coordinator) {
                    $status += array_intersect_key($last[$id], array_fill_keys(self::PLAYBACK_METADATA, true));
                }
            }
            if (isset($status['cover_base'])) {
                $status['cover_url'] = $this->ResolvePlayerArt($status['cover_base'], $status['cover_url']);
                unset($status['cover_base']);
            }
            if ($target['provider'] === 'lms' && ($status['master'] || $status['slaves'])) {
                $master = $status['master'] ?: $target['uid'];
                $members = array_values(array_unique(array_map(
                    static fn ($uid) => MusicPlayers::id('lms', $target['url'] . '|' . $uid),
                    array_filter([$master, $target['uid'], ...explode(',', $status['slaves'])])
                )));
                $coordinator = MusicPlayers::id('lms', $target['url'] . '|' . $master);
            }
            if ($target['provider'] === 'bose') {
                $queue = $this->BufferArray('QueueBose')[$id] ?? [];
                $item = $queue['items'][$queue['index'] ?? 0] ?? [];
                if ($item && $this->BoseOwns($item, $status)) {
                    $status['queue_index'] = $queue['index'];
                    $status['queue_count'] = count($queue['items']);
                    if (empty($status['duration'])) $status['duration'] = $item['duration'] ?? 0;
                    if (empty($status['cover_url'])) $status['cover_url'] = $item['cover_url'] ?? '';
                    $status['title'] = $item['title'];
                    $status['artist'] = $item['artist'];
                    $status['album'] = $item['album'];
                }
            }
            if (!empty($status['duration']) && isset($status['position'])) $status['position_at'] = time();
            $allowedGroup = $members !== [] && count(array_diff($members, array_keys(array_filter($targets, static fn ($t) => $t['allowed'])))) === 0;
            $row += $status + [
                'status_known' => $status['state'] !== 'unavailable', 'stale' => false,
                'group_id' => $target['provider'] === 'airplay' ? '' : $coordinator,
                'members' => $members, 'group_size' => count($members),
                'grouped' => count($members) > 1, 'group_volume_sync' => $allowedGroup,
                'card_transport' => $allowedGroup && $id === $coordinator,
            ];
        } catch (RuntimeException) {
            $row += ['state' => 'unavailable', 'status_known' => false, 'stale' => false];
        }
        if ($target['provider'] === 'sonos') {
            $old = $last[$id] ?? [];
            $now = microtime(true);
            $uri = $row['uri'] ?? '';
            if (($old['group_id'] ?? '') === $coordinator && ($old['members'] ?? []) === $members &&
                ($old['tv_seen_at'] ?? 0) >= $now - 4 && str_starts_with($old['uri'] ?? '', 'x-sonos-htastream:') &&
                in_array($old['state'], ['playing', 'buffering', 'paused'], true) &&
                in_array($row['state'], ['playing', 'buffering', 'paused', 'unavailable'], true) &&
                empty($row['input_changed']) && empty($row['title']) && empty($row['artist']) &&
                ($uri === '' || $uri === 'NOT_IMPLEMENTED')) {
                // A missed poll must never extend the time since the last confirmed TV input.
                $volume = $row['volume'] ?? $old['volume'] ?? null;
                $state = $row['state'] === 'unavailable' ? $old['state'] : $row['state'];
                $row = ['volume' => $volume, 'state' => $state] + $old;
            }
            unset($row['input_changed']);
        }
        $last[$id] = $row;
        if ($target['provider'] === 'sonos' && $row['status_known']) {
            $fields = array_fill_keys(['state', 'tv_seen_at', ...self::PLAYBACK_METADATA], true);
            $shared = array_intersect_key($row, $fields);
            foreach ($members as $member) {
                if ($member === $id || !($last[$member]['status_known'] ?? false) ||
                    $last[$member]['group_id'] !== $coordinator) continue;
                $last[$member] = $shared + array_diff_key($last[$member], $fields);
            }
        }
        $this->StoreBuffer('Playback', $last);
        return $row;
    }

    private function RefreshSonosGroupSnapshots(array $targets, ?array $affected = null): void
    {
        $snapshot = $this->Snapshot();
        $changed = false;
        $allowed = array_filter($targets, static fn ($target) => $target['allowed']);
        foreach ($this->SonosGroups($targets) as $leader => $rooms) {
            $members = array_map(static fn ($uid) => MusicPlayers::id('sonos', $uid), array_keys($rooms));
            if ($affected !== null && !array_intersect($members, $affected)) continue;
            $coordinator = MusicPlayers::id('sonos', $leader);
            $allAllowed = array_diff($members, array_keys($allowed)) === [];
            foreach ($members as $member) {
                if (!isset($allowed[$member], $snapshot[$member])) continue;
                $row = array_replace($snapshot[$member], [
                    'group_id' => $coordinator, 'members' => $members, 'group_size' => count($members),
                    'grouped' => count($members) > 1, 'group_volume_sync' => $allAllowed,
                    'card_transport' => $allAllowed && $member === $coordinator,
                ]);
                if ($row === $snapshot[$member]) continue;
                $snapshot[$member] = $row;
                $changed = true;
            }
        }
        if ($changed) $this->StoreBuffer('Playback', $snapshot);
    }

    private function ResolvePlayerArt(string $origin, string $art): string
    {
        $local = MusicNetwork::localResource($origin, $art);
        if ($local !== '') return $local;
        if (MusicNetwork::mediaUrl($art) === '') return '';
        foreach ($this->Attribute('Sources') as $server) {
            if (parse_url($server['url'], PHP_URL_HOST) === parse_url($art, PHP_URL_HOST) &&
                parse_url($server['url'], PHP_URL_PORT) === parse_url($art, PHP_URL_PORT)) return $art;
        }
        return '';
    }

    private function BoseOwns(array $item, array $status): bool
    {
        return ($status['source'] ?? '') === 'UPNP' && ($status['uri'] ?? '') !== '' &&
            html_entity_decode($status['uri'], ENT_QUOTES | ENT_XML1) === $item['url'];
    }

    private function AdvanceBose(string $id): void
    {
        $queue = $this->BufferArray('QueueBose');
        if (!isset($queue[$id])) return;
        $entry = $queue[$id];
        $current = $entry['items'][$entry['index']];
        $status = $this->Snapshot()[$id] ?? [];
        // The ESP temporarily owns Bose's transport during a spoken response.
        $uri = html_entity_decode((string) ($status['uri'] ?? ''), ENT_QUOTES | ENT_XML1);
        if (preg_match('~\Ahttp://([0-9.]+):8767/voice/[0-9a-f]{32}\.mp3\z~', $uri, $match) &&
            MusicNetwork::isLocalIp($match[1])) return;
        if ($this->BoseOwns($current, $status)) {
            $seconds = ($status['duration'] ?? 0) ?: ($current['duration'] ?? 0);
            if ($seconds > 0 && ($status['position'] ?? 0) >= $seconds - 4 && $status['state'] === 'playing') {
                $queue[$id]['at_end'] = true;
            }
            if (!($queue[$id]['at_end'] ?? false) || $status['state'] !== 'stopped') {
                $this->StoreBuffer('QueueBose', $queue);
                return;
            }
        } else {
            $onAnotherSource = in_array($status['state'] ?? '', ['playing', 'paused'], true) &&
                (($status['uri'] ?? '') !== '' || ($status['source'] ?? '') !== 'UPNP');
            if ($onAnotherSource && time() - ($entry['started'] ?? 0) >= 3) {
                unset($queue[$id]);
                $this->StoreBuffer('QueueBose', $queue);
                return;
            }
            if (($status['state'] ?? '') !== 'stopped' || !($entry['at_end'] ?? false)) return;
        }
        try {
            if ($this->SkipBose($id, 1)) return;
        } catch (RuntimeException) {
            // A failed track start does not retry or replace a new source.
        }
        unset($queue[$id]);
        $this->StoreBuffer('QueueBose', $queue);
    }

    private function SkipBose(string $id, int $offset): bool
    {
        $queues = $this->BufferArray('QueueBose');
        if (!isset($queues[$id])) return false;
        $entry = $queues[$id];
        $index = $entry['index'] + $offset;
        if (!isset($entry['items'][$index])) return false;
        $target = $this->Player($this->Attribute('Players'), $id);
        (new MusicPlayers($this->Network()))->play($target, [], [], [$entry['items'][$index]]);
        $queues[$id]['index'] = $index;
        $queues[$id]['at_end'] = false;
        $queues[$id]['started'] = time();
        $this->StoreBuffer('QueueBose', $queues);
        return true;
    }

    private static function DistinctRadioText(array $item): string
    {
        $text = (string) $item['radio_text'];
        if (trim($text) === '') return $text;

        $normalize = static function (string $value): string {
            $value = preg_replace('/\s*[-–—]\s*/u', ' - ', $value) ?? $value;
            return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        };
        $title = trim((string) ($item['title'] ?? ''));
        $artist = trim((string) ($item['artist'] ?? ''));
        $displayed = [(string) ($item['station'] ?? ''), $title, $artist, (string) ($item['album'] ?? '')];
        if ($title !== '' && $artist !== '') {
            $displayed[] = $artist . ' - ' . $title;
            $displayed[] = $title . ' - ' . $artist;
        }
        $pattern = '/\A' . preg_quote($normalize($text), '/') . '\z/iu';
        foreach ($displayed as $value) {
            if (preg_match($pattern, $normalize($value)) === 1) return '';
        }
        return $text;
    }

    private function SonosAirPlaySessions(array $targets, array $snapshot): array
    {
        $senders = [];
        foreach ($targets as $id => $target) {
            if ($target['allowed'] && $target['provider'] === 'airplay' && ($snapshot[$id]['status_known'] ?? false) &&
                ($snapshot[$id]['playback_source'] ?? '') === 'airplay' &&
                in_array($snapshot[$id]['state'], ['playing', 'buffering', 'paused'], true)) {
                $senders[$target['url']] = $id;
            }
        }
        $sessions = [];
        foreach ($targets as $id => $target) {
            if (!$target['allowed'] || $target['provider'] !== 'sonos' || !isset($snapshot[$id])) continue;
            $row = $snapshot[$id];
            if (($row['grouped'] ?? false) && ($row['group_id'] ?? '') !== $id) continue;
            $sender = $senders[parse_url($target['url'], PHP_URL_HOST)] ?? null;
            foreach ($row['members'] ?? [] as $member) {
                if ($sender !== null) break;
                $host = parse_url($targets[$member]['url'] ?? '', PHP_URL_HOST);
                if (is_string($host)) $sender = $senders[$host] ?? null;
            }
            if ($sender === null) continue;
            // Keep an unrelated Sonos playback visible when a sender status is still cached.
            if (($row['playback_source'] ?? '') === 'airplay' ||
                in_array($row['state'], ['stopped', 'unavailable'], true)) {
                $sessions[$id] = $sender;
            }
        }
        return $sessions;
    }

    private function Outputs(array $targets): array
    {
        $snapshot = $this->Snapshot();
        $stopped = $this->StoppedSonosAirPlay();
        $references = $this->BufferArray('CoverReferences');
        $result = [];
        foreach ($this->SonosAirPlaySessions($targets, $snapshot) as $id => $sender) {
            if (isset($stopped[$id])) {
                unset($snapshot[$sender]);
                continue;
            }
            $row = $snapshot[$id];
            $stream = $snapshot[$sender];
            $metadata = array_fill_keys(self::PLAYBACK_METADATA, true);
            if (($row['playback_source'] ?? '') !== 'airplay') $row = array_diff_key($row, $metadata);
            $row = array_filter(array_intersect_key($stream, $metadata), static fn ($value) => $value !== '' && $value !== null) + array_diff_key($row, array_flip(self::TIMELINE));
            if (($stream['cover_url'] ?? '') !== '') $row['cover_target'] = $sender;
            $row['state'] = $stream['state'] === 'buffering' && $row['state'] === 'playing' ? 'playing' : $stream['state'];
            $row['status_known'] = true;
            $row['transport_commands'] = $stream['transport_commands'];
            $snapshot[$id] = $row;
            unset($snapshot[$sender]);
        }
        $fields = array_fill_keys([...self::TIMELINE, 'target_id', 'target_name', 'allowed', 'state', 'title', 'album', 'artist',
            'station', 'radio_text', 'volume', 'volume_max', 'status_known', 'stale', 'group_id', 'group_size',
            'grouped', 'group_volume_sync', 'card_transport', 'transport_commands', 'playback_error', 'playback_source'], true);
        foreach ($targets as $id => $target) {
            if (!$target['allowed'] || !isset($snapshot[$id])) continue;
            $row = $snapshot[$id];
            if ($target['provider'] === 'sonos' && isset($stopped[$row['group_id'] ?? $id]) &&
                ($row['playback_source'] ?? '') === 'airplay') {
                $row['state'] = 'stopped';
            }
            $item = array_intersect_key($row, $fields);
            $item['jump_supported'] = self::SupportsJump($target, $row);
            if (!empty($item['radio_text'])) {
                $item['radio_text'] = self::DistinctRadioText($item);
            }
            $station = trim($row['station'] ?? '');
            $uri = preg_replace('~^x-rincon-mp3radio://~i', 'http://', $row['uri'] ?? '');
            if (empty($row['cover_url']) && ($station !== '' || $uri !== '')) {
                foreach ($this->Attribute('RecentPlayback') + $this->Attribute('Favorites') as $entry) {
                    if (($entry['kind'] ?? '') !== 'station') continue;
                    $sameStream = $uri !== '' && ($entry['stream_hash'] ?? '') === hash('sha256', $uri);
                    if (!$sameStream && ($station === '' || strcasecmp($entry['title'], $station) !== 0)) continue;
                    $art = $this->CatalogArtwork([$entry], ['radio' => MusicCatalog::RADIO]);
                    if (isset($art[0]['cover'])) $item['cover'] = $art[0]['cover'];
                    break;
                }
            }
            if (($row['cover_url'] ?? '') !== '') {
                $label = ($row['album'] ?? '') ?: (($row['title'] ?? '') ?: ($row['station'] ?? ''));
                $ref = hash('sha256', $id . '|' . $row['cover_url'] . '|' . $label);
                $references[$ref] = ['target' => $row['cover_target'] ?? $id, 'url' => $row['cover_url']];
                $item['cover'] = $ref;
            }
            $result[] = $item;
        }
        $this->StoreBuffer('CoverReferences', array_slice($references, -32, null, true));
        return $result;
    }

    private function CatalogArtwork(array $items, array $sources): array
    {
        $references = $this->BufferArray('CatalogCoverReferences');
        foreach ($items as &$item) {
            $source = $item['source_id'];
            $url = $item['browse_art'] ?? '';
            unset($item['browse_art'], $item['stream_hash']);
            $stationId = $source === 'radio' && ($item['kind'] ?? '') === 'station' ? ($item['id'] ?? '') : '';
            if (($url === '' && $stationId === '') || !isset($sources[$source])) continue;
            $reference = hash('sha256', 'catalog|' . $source . '|' . ($url ?: $stationId));
            unset($references[$reference]);
            $references[$reference] = ['source' => $source, 'url' => $url, 'station_id' => $stationId];
            $item['cover'] = $reference;
        }
        unset($item);
        $this->StoreBuffer('CatalogCoverReferences', array_slice($references, -256, null, true));
        return $items;
    }

    private function Cover(string $reference, array $targets, array $sources): string
    {
        $catalog = $this->BufferArray('CatalogCoverReferences')[$reference] ?? null;
        if ($catalog !== null) {
            $source = $sources[$catalog['source']] ?? null;
            if ($source === null) return '';
            $cached = $this->CachedCatalogArtwork($reference);
            if ($cached !== '') return $cached;
            $url = $catalog['url'];
            if ($source['provider'] === 'radio') {
                $failed = $this->BufferArray('MissingStationArt');
                if (($failed[$reference] ?? 0) > time()) return '';
                $network = $this->Network();
                $urls = [$url];
                for ($attempt = 0; $attempt < 2; ++$attempt) {
                    foreach ($urls as $candidate) {
                        if ($candidate === '') continue;
                        try {
                            $image = self::ImageData($network->publicArtwork($candidate), true);
                            if ($image !== '') {
                                $this->SaveCatalogArtwork($reference, $image);
                                return $image;
                            }
                        } catch (RuntimeException) {}
                    }
                    if ($attempt || empty($catalog['station_id'])) break;
                    try {
                        $urls = array_diff((new MusicCatalog($network))->stationImages($catalog['station_id']), [$url]);
                    } catch (RuntimeException) { break; }
                }
                $failed[$reference] = time() + 600;
                $this->StoreBuffer('MissingStationArt', array_slice($failed, -256, null, true));
                return '';
            }
            if (MusicNetwork::sameOrigin($url, $source['url'])) {
                $headers = $source['provider'] === 'plex' && !empty($source['token']) ? ['X-Plex-Token: ' . $source['token']] : [];
                $reply = $this->Network()->request($url, null, $headers, $source, 1500, 393216);
            } else {
                $reply = $this->Network()->publicArtwork($url);
            }
            $image = self::ImageData($reply, true);
            if ($image !== '') $this->SaveCatalogArtwork($reference, $image);
            return $image;
        }
        $stored = $this->BufferArray('CoverReferences')[$reference] ?? null;
        if ($stored === null) return '';
        $target = $this->Player($targets, $stored['target']);
        $source = $this->Server($target);
        $headers = [];
        foreach ($sources as $server) {
            if (!in_array($server['provider'], ['lms', 'plex'], true) ||
                parse_url($stored['url'], PHP_URL_SCHEME) !== parse_url($server['url'], PHP_URL_SCHEME) ||
                parse_url($stored['url'], PHP_URL_HOST) !== parse_url($server['url'], PHP_URL_HOST) ||
                parse_url($stored['url'], PHP_URL_PORT) !== parse_url($server['url'], PHP_URL_PORT)) continue;
            if ($server['provider'] === 'plex' && !empty($server['token'])) {
                $headers[] = 'X-Plex-Token: ' . $server['token'];
                break;
            }
            if ($server['provider'] === 'lms' && $target['provider'] === 'airplay') {
                $source = $server;
                break;
            }
        }
        return self::ImageData($this->Network()->request($stored['url'], null, $headers, $source, 1900, 524288));
    }

    private function CachedCatalogArtwork(string $reference): string
    {
        $entry = $this->BufferArray('ArtworkCacheIndex')[$reference] ?? [];
        return ($entry['expires'] ?? 0) > time() ? $this->GetBuffer('ArtworkCache_' . $reference) : '';
    }

    private function SaveCatalogArtwork(string $reference, string $image): void
    {
        $entries = $this->BufferArray('ArtworkCacheIndex');
        unset($entries[$reference]);
        $now = time();
        $size = strlen($image);
        $saved = [$reference => ['expires' => $now + 86400, 'size' => $size]];
        foreach ($entries as $key => $entry) {
            if ($entry['expires'] <= $now || count($saved) >= 48 || $size + $entry['size'] > 3145728) {
                $this->SetBuffer('ArtworkCache_' . $key, '');
                continue;
            }
            $size += $entry['size'];
            $saved[$key] = $entry;
        }
        $this->SetBuffer('ArtworkCache_' . $reference, $image);
        $this->StoreBuffer('ArtworkCacheIndex', $saved);
    }

    private static function ImageData(array $reply, bool $catalog = false): string
    {
        $image = $reply['body'];
        $mime = match (true) {
            str_starts_with($image, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($image, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($image, 'GIF87a'), str_starts_with($image, 'GIF89a') => 'image/gif',
            str_starts_with($image, 'RIFF') && substr($image, 8, 4) === 'WEBP' => 'image/webp',
            $catalog && str_starts_with($image, "\x00\x00\x01\x00") => 'image/x-icon',
            default => '',
        };
        if ($catalog && $mime === '' && str_starts_with(strtolower($reply['content_type'] ?? ''), 'image/svg+xml')) {
            try {
                if (MusicNetwork::xml($image)->getName() === 'svg') $mime = 'image/svg+xml';
            } catch (RuntimeException) {}
        }
        return $mime === '' ? '' : 'data:' . $mime . ';base64,' . base64_encode($image);
    }

    private static function CatalogKey(array $item): string
    {
        return $item['source_id'] . ':' . $item['kind'] . ':' . $item['id'];
    }

    private function RememberRecent(array $item, string $kind, string $id): void
    {
        $entry = array_intersect_key($item, array_fill_keys(['source_id', 'source_name', 'kind', 'id',
            'title', 'artist', 'album', 'browse_art'], true));
        if ($kind === 'station' && !empty($item['url'])) $entry['stream_hash'] = hash('sha256', $item['url']);
        if ($kind === 'album' && !empty($entry['album'])) {
            $entry['kind'] = 'album';
            $entry['id'] = $id;
            $entry['title'] = $entry['album'];
        }
        $recent = $this->Attribute('RecentPlayback');
        $key = self::CatalogKey($entry);
        unset($recent[$key]);
        $this->Store('RecentPlayback', array_slice([$key => $entry] + $recent, 0, 24, true));
    }

    private function RecentAlbums(array $sources, MusicCatalog $catalog): array
    {
        $native = $this->BufferArray('RecentAlbumCache');
        $recent = array_filter($this->Attribute('RecentPlayback'), static fn ($item) => isset($sources[$item['source_id']]));
        foreach ($sources as $id => $source) {
            if ($source['provider'] === 'radio' || ($native[$id]['time'] ?? 0) > time() - 60) continue;
            $items = $native[$id]['items'] ?? [];
            try {
                $items = $catalog->recentAlbums($source);
            } catch (RuntimeException) {}
            $native[$id] = ['time' => time(), 'items' => $items];
        }
        $this->StoreBuffer('RecentAlbumCache', array_intersect_key($native, $this->Sources()));
        for ($index = 0; $index < 8 && count($recent) < 12; ++$index) {
            foreach ($sources as $id => $source) {
                $item = $native[$id]['items'][$index] ?? null;
                if ($item !== null) $recent[self::CatalogKey($item)] ??= $item;
            }
        }
        return $this->CatalogArtwork(array_slice(array_values($recent), 0, 12), $sources);
    }

    private function Favorites(array $sources): array
    {
        $items = [];
        foreach ($this->Attribute('Favorites') as $item) {
            $source = $sources[$item['source_id']] ?? null;
            if ($source === null) continue;
            $item['source_name'] = $source['name'];
            $items[] = $item;
        }
        return $this->CatalogArtwork($items, $sources);
    }

    private function SetFavorite(array $input, array $sources, MusicCatalog $catalog): array
    {
        $sourceId = self::Text($input['source_id'] ?? null);
        $source = $sources[$sourceId] ?? throw new RuntimeException('Musikquelle fehlt.');
        $kind = $input['kind'] ?? '';
        $enabled = $input['enabled'] ?? null;
        if (!in_array($kind, self::FAVORITE_KINDS, true) || !is_bool($enabled) ||
            ($kind === 'station') !== ($source['provider'] === 'radio')) {
            throw new RuntimeException('Bitte einen Sender, ein Album oder eine Playlist wählen.');
        }
        $id = MusicCatalog::catalogId(self::Text($input['id'] ?? null), $kind === 'station');
        $item = ['source_id' => $sourceId, 'kind' => $kind, 'id' => $id];
        $key = self::CatalogKey($item);
        $favorites = $this->Attribute('Favorites');
        if (!$enabled) {
            unset($favorites[$key]);
        } elseif (!isset($favorites[$key])) {
            if (count($favorites) >= 48) throw new RuntimeException('Die Favoriten-Reihe hat bereits 48 Einträge.');
            $item['title'] = self::Text($input['title'] ?? null);
            $artist = $input['artist'] ?? '';
            $item['artist'] = $artist === '' ? '' : self::Text($artist);
            $ref = $input['cover'] ?? '';
            $art = is_string($ref) ? ($this->BufferArray('CatalogCoverReferences')[$ref] ?? []) : [];
            if (($art['source'] ?? '') === $sourceId) {
                $item['browse_art'] = $art['url'];
            } elseif ($kind === 'playlist') {
                try {
                    $item['browse_art'] = $catalog->playlistArtwork($source, $id);
                } catch (RuntimeException) {}
            }
            $favorites[$key] = $item;
        }
        $this->Store('Favorites', $favorites);
        return ['favorites' => $this->Favorites($sources)];
    }

    private function State(array $sources, array $targets): array
    {
        $selection = $this->Attribute('Selection');
        $permitted = array_filter($targets, static fn ($target) => $target['allowed']);
        $sourceIds = array_values(array_intersect($selection['sources'] ?? [], array_keys($sources)));
        $targetIds = array_values(array_intersect($selection['targets'] ?? [], array_keys($permitted)));
        $seen = $this->Snapshot();
        return [
            'enabled' => true, 'voice_active' => false,
            'playback_push' => true,
            'source_ids' => $sourceIds ?: (isset($selection['sources']) ? ['radio'] : array_slice(array_keys($sources), 0, 4)),
            'target_ids' => $targetIds ?: array_slice(array_keys($permitted), 0, 1),
            'sources' => array_values(array_map(static fn ($s) => array_intersect_key($s, array_fill_keys(['id', 'name', 'provider', 'url'], true)), $sources)),
            'targets' => array_values(array_map(static fn ($t) => [
                'id' => $t['id'], 'name' => $t['name'], 'provider' => $t['provider'],
                'model' => $t['model'] ?? '',
                'address' => $t['provider'] === 'airplay' ? $t['url'] : '',
                'server_url' => $t['provider'] === 'lms' ? $t['url'] : '',
                'available' => ($seen[$t['id']]['state'] ?? '') !== 'unavailable',
            ], $permitted)),
            'outputs' => $this->Outputs($targets),
            'favorites' => $this->Favorites($sources),
        ];
    }

    private function PublishPlayback(array $targets): void
    {
        $value = json_encode(['event' => 'music_playback_changed', 'outputs' => $this->Outputs($targets)],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $hash = hash('sha256', $value);
        $now = time();
        if ($hash === $this->GetBuffer('PlaybackPushHash') && $now - (int) $this->GetBuffer('PlaybackPushAt') < 12) return;
        $this->UpdateVisualizationValue($value);
        $this->SetBuffer('PlaybackPushHash', $hash);
        $this->SetBuffer('PlaybackPushAt', (string) $now);
    }

    private function PublishMusicConfiguration(): void
    {
        $this->UpdateVisualizationValue(json_encode([
            'event' => 'music_configuration_changed',
            'state' => $this->State($this->Sources(), $this->Players()),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($this->Primary()) $this->SetTimerInterval('SpeechTargetsSync', 1500);
    }

    public function SyncSpeechTargets(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) return;
        if (!$this->Primary()) {
            $this->SetTimerInterval('SpeechTargetsSync', 0);
            return;
        }
        $this->SetTimerInterval('SpeechTargetsSync', 15000);
        if (!function_exists('ESPVOICE_ReceiveCentreTargets') || !function_exists('ESPVOICE_UsesMusicCentre') || $this->ReadAttributeString('Players') === '{}') return;
        $rows = [];
        $servers = [];
        $sources = $this->Attribute('Sources');
        foreach ($this->Players() as $target) {
            if (!$target['allowed'] || count($rows) >= 24) continue;
            $row = ['provider' => $target['provider'], 'name' => $target['name'], 'uuid' => $target['uid']];
            if ($target['provider'] === 'lms') {
                $server = $sources[$target['source_id']] ?? null;
                if ($server === null || (!isset($servers[$server['id']]) && count($servers) >= 4)) continue;
                $servers[$server['id']] = ['url' => $server['url'], 'user' => $server['user'] ?? '',
                    'password' => $server['password'] ?? ''];
                $row['server'] = $server['url'];
            } else {
                if (!in_array($target['provider'], ['sonos', 'bose'], true)) continue;
                $row['host'] = parse_url($target['url'], PHP_URL_HOST);
            }
            $rows[] = $row;
        }
        $plan = ['targets' => $rows, 'servers' => array_values($servers)];
        $json = json_encode($plan, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $revision = hash('sha256', $json);
        foreach (IPS_GetInstanceListByModuleID(self::SPEAKER) as $speaker) {
            $status = @IPS_GetInstance($speaker)['InstanceStatus'] ?? IS_NOTCREATED;
            if (in_array($status, [IS_CREATING, IS_DELETING, IS_NOTCREATED], true)) continue;
            if (@ESPVOICE_UsesMusicCentre($speaker, $this->InstanceID)) {
                @ESPVOICE_ReceiveCentreTargets($speaker, $this->InstanceID, $revision, $json);
            }
        }
    }

    private static function Text($value, int $limit = 384): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Ein Suchbegriff oder eine Auswahl fehlt oder ist ungültig.');
        }
        return trim($value);
    }

    private static function Ids($value, array $available, bool $empty = false): array
    {
        if (!is_array($value) || count($value) > 24 || (!$empty && $value === [])) throw new RuntimeException('Bitte eine gültige Auswahl treffen.');
        $ids = array_values(array_unique(array_map(static fn ($id) => self::Text($id, 100), $value)));
        if (array_diff($ids, array_keys($available))) throw new RuntimeException('Die Auswahl hat sich geändert. Bitte neu wählen.');
        return $ids;
    }

    private static function Level($value): int
    {
        if (!is_int($value) || $value < 0 || $value > 100) throw new RuntimeException('Ungültige Lautstärke.');
        return $value;
    }

    private static function Offset(array $input): int
    {
        $offset = $input['offset'] ?? 0;
        if (!is_int($offset) || $offset < 0 || $offset > 10000) throw new RuntimeException('Ungültige Ergebnisseite.');
        return $offset;
    }

    private function Group(array $target, array $targets, ?array $expected, ?array $sonosGroups = null): array
    {
        $leader = $target['id'];
        $members = [$leader];
        if ($target['provider'] === 'sonos') {
            $groups = $sonosGroups ?? (new MusicPlayers($this->Network()))->sonosGroups($target);
            $matching = array_filter($groups, static fn ($rooms) => isset($rooms[$target['uid']]));
            if ($matching === []) throw new RuntimeException('Die aktuelle Player-Gruppe konnte nicht bestätigt werden.');
            $leader = MusicPlayers::id('sonos', (string) array_key_first($matching));
            $members = array_map(static fn ($uid) => MusicPlayers::id('sonos', $uid), array_keys(reset($matching)));
        } elseif ($target['provider'] === 'lms') {
            $current = $this->ReadPlayer($target, $targets);
            if (!($current['status_known'] ?? false)) {
                throw new RuntimeException('«' . $target['name'] . '» ist über LMS gerade nicht erreichbar.');
            }
            $leader = $current['group_id'];
            $members = $current['members'];
        }
        if ($expected !== null && (array_diff($members, $expected) || array_diff($expected, $members))) {
            throw new RuntimeException('Die Gruppe hat sich geändert. Bitte die aktualisierte Auswahl verwenden.');
        }
        foreach ($members as $member) $this->Player($targets, $member);
        return [$this->Player($targets, $leader), $members];
    }

    private function PlaySelection(array $input, array $sources, array $targets, MusicCatalog $catalog, MusicPlayers $api): array
    {
        $source = $sources[self::Text($input['source_id'] ?? null)] ?? throw new RuntimeException('Musikquelle fehlt.');
        $kind = $input['kind'] ?? '';
        if (!in_array($kind, self::KINDS, true)) throw new RuntimeException('Ungültiger Typ der Musikauswahl.');
        $targetIds = self::Ids($input['target_ids'] ?? null, $targets);
        $outputs = array_map(fn ($id) => $this->Player($targets, $id), $targetIds);
        $master = $outputs[0];
        if (count($outputs) > 1 && (in_array($master['provider'], ['bose', 'airplay'], true) ||
            array_filter($outputs, static fn ($row) => $row['provider'] !== $master['provider'] ||
                ($row['provider'] === 'lms' && $row['url'] !== $master['url'])))) {
            throw new RuntimeException('Bitte Player desselben Systems oder ein einzelnes Bose- oder AirPlay-Gerät wählen.');
        }
        if ($source['provider'] === 'lms' && ($source['user'] ?? '') !== '' && $master['provider'] !== 'airplay' &&
            ($master['source_id'] ?? '') !== $source['id']) {
            throw new RuntimeException('Für geschützte LMS-Dateien bitte einen Player dieses LMS auswählen.');
        }
        $id = self::Text($input['id'] ?? null);
        $shuffle = ($input['shuffle'] ?? false) === true;
        $nativePlaylist = $kind === 'playlist' && !$shuffle && $source['provider'] === 'lms' &&
            $master['provider'] === 'lms' && ($master['source_id'] ?? '') === $source['id']
            ? MusicCatalog::catalogId($id) : '';
        $playlistLimited = false;
        $items = $nativePlaylist !== '' ? [] : $catalog->playbackItems($source, $kind, $id, $shuffle, $playlistLimited);
        if ($master['provider'] === 'bose' && array_filter($items, static fn ($i) => !str_starts_with($i['url'], 'http://'))) {
            throw new RuntimeException('Diese Bose-Schnittstelle benötigt eine direkte HTTP-Quelle.');
        }
        if ($master['provider'] === 'airplay') {
            $credentials = array_intersect_key($source, array_flip(['provider', 'url', 'user', 'password', 'token']));
            $this->AirPlayTarget($master, 'play', ['tracks' => $items, 'source' => $credentials, 'source_id' => $source['id']]);
        } else {
            $master = $this->PlayExistingOutputs($outputs, $targetIds, $targets, $source, $items, $api, $nativePlaylist);
        }
        if ($kind === 'station') $this->Store('LastRadio', ['id' => $id, 'kind' => $kind, 'source_id' => $source['id'], 'target_ids' => $targetIds]);
        if ($items !== []) $this->RememberRecent($items[0], $kind, $id);
        $selection = $this->Attribute('Selection');
        $selection['targets'] = $targetIds;
        $this->Store('Selection', $selection);
        $this->QueuePlaybackRefresh($master['id']);
        $result = ['target_id' => $master['id']];
        if ($playlistLimited) $result['message'] = 'Die ersten ' . MusicCatalog::QUEUE_LIMIT . ' Titel der Playlist werden abgespielt.';
        return $result;
    }

    private function AirPlayStatus(array $target): array
    {
        return $this->AirPlayTarget($target, 'status') + [
            'transport_commands' => ['start', 'pause', 'stop', 'previous', 'next'], 'playback_source' => 'airplay',
        ];
    }

    private function PlayExistingOutputs(array $outputs, array $targetIds, array $targets, array $source, array $items, MusicPlayers $api, string $lmsPlaylist = ''): array
    {
        $master = $outputs[0];
        $previous = [];
        $sonosGroups = $master['provider'] === 'sonos' ? $api->sonosGroups($master) : null;
        foreach ($outputs as $target) {
            $previous[$target['id']] = $this->Group($target, $targets, null, $sonosGroups);
        }
        $lms = $this->Server($master);
        if ($master['provider'] !== 'bose') {
            [$previousLeader, $previousMembers] = $previous[$master['id']];
            $requiresSplit = array_diff($previousMembers, $targetIds) !== [];
            $changed = $requiresSplit;
            if ($requiresSplit) {
                $api->grouping($master, $master, $lms, false);
            }
            foreach (array_slice($outputs, 1) as $target) {
                if ($requiresSplit || !in_array($target['id'], $previousMembers, true)) {
                    $api->grouping($master, $target, $lms, true);
                    $changed = true;
                }
            }
            if ($changed) {
                $this->SetBuffer('SonosGroups', '');
                for ($attempt = 0; ; $attempt++) {
                    try {
                        [$master] = $this->Group($master, $targets, $targetIds);
                        break;
                    } catch (RuntimeException $error) {
                        if ($attempt >= 2) throw $error;
                        usleep(180000);
                    }
                }
            } else {
                $master = $previousLeader;
            }
        }
        $api->play($master, $lms, $source, $items, $lmsPlaylist);
        if ($master['provider'] === 'sonos') {
            $this->RememberSonosPause($master['id'], false);
            $this->RememberSonosAirPlayStop($targetIds, false);
        }
        if ($master['provider'] === 'bose') {
            $queues = $this->BufferArray('QueueBose');
            $queues[$master['id']] = ['items' => $items, 'index' => 0, 'at_end' => false, 'started' => time()];
            $this->StoreBuffer('QueueBose', $queues);
        }
        return $master;
    }

    public function PlayRadio(): void
    {
        $this->MusicRequest(['action' => 'radio']);
    }

    public function ControlPlayback(string $command, string $targetId = ''): void
    {
        $request = ['action' => 'control', 'command' => $command];
        if ($targetId !== '') $request['target_id'] = $targetId;
        $this->MusicRequest($request);
    }

    public function VoiceMusic(string $json): string
    {
        $started = microtime(true);
        $request = strlen($json) <= 4096 ? json_decode($json, true, 12) : null;
        $result = ['handled' => true, 'ok' => false, 'error' => 'Ungültige Musikanfrage.'];
        if (is_array($request) && is_string($request['tool'] ?? null) && is_array($request['arguments'] ?? null)) {
            try {
                $result = ['handled' => true, 'ok' => true] + $this->VoiceMusicRequest($request['tool'], $request['arguments']);
            } catch (RuntimeException $error) {
                $result['error'] = $error->getMessage();
            }
        }
        // No utterances, media URLs, keys or raw tool arguments in the diagnostics.
        $tool = is_array($request) ? ($request['tool'] ?? null) : null;
        $label = is_string($tool) && preg_match('/^music_[a-z_]{1,24}$/D', $tool) ? $tool : 'music';
        $elapsed = (int) round((microtime(true) - $started) * 1000);
        $summary = $label . ' · ' . $elapsed . ' ms';
        if (isset($result['results'])) $summary .= ' · ' . count($result['results']) . ' Treffer';
        if (!empty($result['source_errors'])) $summary .= ' · Quellenfehler ' . count($result['source_errors']);
        if (!$result['ok']) {
            $summary .= ' · ' . preg_replace('~https?://\\S+~i', '[Adresse]', $result['error']);
            if (method_exists($this, 'LogMessage')) $this->LogMessage($summary, KL_WARNING);
        }
        if (method_exists($this, 'SendDebug')) $this->SendDebug('ESP-Musik', $summary, 0);
        return json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function VoiceMusicRequest(string $tool, array $args): array
    {
        $state = $this->MusicRequest(['action' => 'state']);
        $ids = $args['target_ids'] ?? [];
        $sources = $args['source_ids'] ?? [];
        if (!is_array($ids) || !is_array($sources)) throw new RuntimeException('Ungültige Musikquelle oder Playerauswahl.');
        switch ($tool) {
            case 'music_sources':
                if (($args['action'] ?? '') === 'default') {
                    $state = $this->MusicRequest(['action' => 'sources', 'source_ids' => $sources]);
                    $this->PublishMusicConfiguration();
                }
                return ['servers' => $state['sources'], 'default_sources' => $state['source_ids'], 'remember_last' => true];
            case 'music_targets':
                if (($args['action'] ?? '') === 'select') {
                    $state = $this->MusicRequest(['action' => 'targets', 'target_ids' => $ids]);
                    $this->PublishMusicConfiguration();
                }
                $targets = array_map(static fn ($row) => $row + ['allowed' => true], $state['targets']);
                return ['targets' => $targets, 'last_targets' => $state['target_ids'],
                    'outputs' => array_values(array_filter($state['outputs'], static fn ($row) =>
                        !$ids || in_array($row['target_id'], $ids, true)))];
            case 'music_status':
            case 'music_test':
                return ['outputs' => $state['outputs'], 'last_targets' => $state['target_ids'], 'search_sources' => $state['sources']];
            case 'music_search':
                if ($sources && ($args['remember_source'] ?? false)) {
                    $this->MusicRequest(['action' => 'sources', 'source_ids' => $sources]);
                    $this->PublishMusicConfiguration();
                }
                return $this->MusicRequest(['action' => 'search', 'source_ids' => $sources ?: $state['source_ids']] + $args);
            case 'music_browse':
                return $this->MusicRequest(['action' => 'browse'] + $args);
            case 'music_play':
                $selected = $ids ?: ($this->Attribute('Selection')['targets'] ?? []);
                $this->MusicRequest(['action' => 'play', 'target_ids' => $selected] + $args);
                $this->SetBuffer('VoicePausedGroup', '');
                $this->PublishMusicConfiguration();
                return ['target_name' => $this->TargetNames($state, $selected), 'state' => 'buffering'];
            case 'music_radio_resume':
            case 'music_control':
                return $this->VoiceTransport($tool, $args, $state);
            case 'music_group':
                $action = $args['action'] ?? '';
                if (!in_array($action, ['group_join', 'group_leave'], true)) throw new RuntimeException('Ungültige Gruppenaktion.');
                $tid = self::Text($args['target_id'] ?? null);
                $targets = $this->Players();
                $target = $this->Player($targets, $tid);
                [$leader, $members] = $this->Group($target, $targets, null);
                $this->MusicRequest(['action' => $action, 'target_id' => $leader['id'],
                    'member_id' => $args['member_id'] ?? '', 'expected_members' => $members]);
                $this->PublishMusicConfiguration();
                return ['target_name' => $leader['name']];
        }
        throw new RuntimeException('Unbekannter Musikbefehl.');
    }

    private function TargetNames(array $state, array $ids): string
    {
        $names = array_column($state['targets'], 'name', 'id');
        return implode(', ', array_intersect_key($names, array_fill_keys($ids, true)));
    }

    private function VoiceTransport(string $tool, array $args, array $state): array
    {
        $radio = $tool === 'music_radio_resume';
        $command = $radio ? 'resume' : ($args['action'] ?? '');
        if (!in_array($command, ['pause', 'resume', 'stop', 'next', 'previous'], true)) {
            throw new RuntimeException('Ungültiger Wiedergabebefehl.');
        }
        $ids = $args['target_ids'] ?? [];
        $paused = $this->GetBuffer('VoicePausedGroup');
        if ($radio && $paused === '' && $ids === []) {
            $last = $this->Attribute('LastRadio');
            if (!$last) throw new RuntimeException('Ein Radiosender muss zuerst ausgewählt werden.');
            $this->MusicRequest(['action' => 'radio']);
            $this->PublishMusicConfiguration();
            return ['target_name' => $this->TargetNames($state, $last['target_ids']), 'state' => 'buffering'];
        }
        if ($ids === [] && $paused !== '' && $command === 'resume') $ids = [$paused];
        if ($ids === [] && in_array($command, ['pause', 'stop'], true)) {
            $playing = array_filter($state['outputs'], static fn ($row) =>
                ($row['status_known'] ?? false) && !($row['stale'] ?? false) &&
                in_array($row['state'] ?? '', ['playing', 'buffering'], true));
            $ids = array_values(array_unique(array_map(static fn ($row) => $row['group_id'] ?? $row['target_id'], $playing)));
            if (count($ids) > 1) throw new RuntimeException('Mehrere Ausgaben spielen. Bitte einen Lautsprecher nennen.');
            if ($ids === []) throw new RuntimeException('Keine laufende Wiedergabe gefunden.');
        }
        if ($ids === [] || $ids === ['active'] || $ids === ['last']) {
            $ids = $this->Attribute('Selection')['targets'] ?? [];
        }
        if ($radio && ($paused === '' || ($args['target_ids'] ?? []) !== [])) {
            $last = $this->Attribute('LastRadio');
            if (!$last) throw new RuntimeException('Ein Radiosender muss zuerst ausgewählt werden.');
            $this->MusicRequest(['action' => 'play', 'target_ids' => $ids] + $last);
            $this->PublishMusicConfiguration();
            return ['target_name' => $this->TargetNames($state, $ids), 'state' => 'buffering'];
        }
        $selected = $ids[0] ?? throw new RuntimeException('Bitte einen Lautsprecher nennen.');
        $input = ['action' => 'transport', 'command' => $command, 'target_id' => $selected, 'grouped' => true];
        if (count($ids) > 1) $input['expected_members'] = $ids;
        $this->MusicRequest($input);
        if ($command === 'pause') $this->SetBuffer('VoicePausedGroup', $selected);
        elseif ($command === 'resume' || $command === 'stop') $this->SetBuffer('VoicePausedGroup', '');
        $this->PublishMusicConfiguration();
        return ['target_name' => $this->TargetNames($state, $ids), 'state' => match ($command) {
            'pause' => 'paused', 'stop' => 'stopped', default => 'changed',
        }];
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident !== 'Music' || !is_string($Value) || strlen($Value) > 8192) throw new RuntimeException('Ungültige Musikanfrage.');
        $request = json_decode($Value, true, 16);
        $id = $request['request_id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9-]{1,80}\z/', $id)) throw new RuntimeException('Ungültige Anfrage-ID.');
        $reply = ['request_id' => $id];
        try {
            $reply['result'] = $this->MusicRequest($request);
        } catch (RuntimeException $error) {
            $reply['error'] = $error->getMessage();
        }
        $this->UpdateVisualizationValue(json_encode($reply, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function PlaybackQueue(array $input, array $targets, MusicPlayers $api): array
    {
        $id = $this->Player($targets, self::Text($input['target_id'] ?? null))['id'];
        $snapshot = $this->Snapshot();
        $id = ($snapshot[$id]['group_id'] ?? '') ?: $id;
        $this->Player($targets, $id);
        $id = $this->SonosAirPlaySessions($targets, $snapshot)[$id] ?? $id;
        $target = $this->Player($targets, $id);
        $status = $snapshot[$id] ?? [];
        $offset = max(0, min(1000000, (int) ($input['offset'] ?? 0)));
        $limit = 20;
        if ($target['provider'] === 'bose') {
            $queue = $this->BufferArray('QueueBose')[$id] ?? [];
            $tracks = $queue['items'] ?? [];
            if (!$tracks || !$this->BoseOwns($tracks[$queue['index']], $status)) $tracks = [];
            $page = ['items' => array_slice($tracks, $offset, $limit), 'total' => count($tracks)];
        } elseif ($target['provider'] === 'airplay') {
            $reply = $this->AirPlayTarget($target, 'status', ['include_queue' => true, 'offset' => $offset]);
            $page = ['items' => $reply['items'] ?? [], 'total' => $reply['queue_count'] ?? 0];
        } else {
            $page = $api->queuePage($target, $this->Server($target), $offset, $limit);
        }
        // Only display fields cross the visualization boundary, never stream URLs or tokens.
        $items = [];
        foreach (array_slice($page['items'], 0, $limit) as $track) {
            $items[] = ['title' => (string) ($track['title'] ?? ''), 'artist' => (string) ($track['artist'] ?? ''),
                'duration' => max(0, (int) ($track['duration'] ?? 0))];
        }
        $total = max(0, (int) $page['total']);
        $revision = hash('sha256', json_encode([$id, $offset, $total, $items], JSON_INVALID_UTF8_SUBSTITUTE));
        return compact('offset', 'total', 'items', 'revision');
    }

    private static function SupportsJump(array $target, array $row): bool
    {
        if (!empty($row['station']) || empty($row['status_known']) || !empty($row['stale']) ||
            !in_array($row['state'], ['playing', 'paused'], true)) return false;
        if (($row['playback_source'] ?? '') === 'airplay') return !empty($row['jump_supported']);
        return match ($target['provider']) {
            'sonos' => !empty($row['queue_available']),
            'lms' => true,
            'bose' => !empty($row['queue_count']),
            default => false,
        };
    }

    private function JumpPlayback(array $input, array $targets, MusicPlayers $api): array
    {
        $track = $input['action'] === 'queue_play';
        $value = $input['value'] ?? null;
        if (!is_int($value) || $value < 0) throw new RuntimeException('Ungültige Position.');
        $requested = $this->Player($targets, self::Text($input['target_id'] ?? null));
        [$leader] = $this->Group($requested, $targets, self::Ids($input['expected_members'] ?? null, $targets));
        if ($requested['id'] !== $leader['id']) throw new RuntimeException('Die Gruppe hat sich geändert.');
        $status = $this->ReadPlayer($leader, $targets);
        $target = $leader;
        if ($leader['provider'] === 'sonos') {
            $sender = $this->SonosAirPlaySessions($targets, $this->Snapshot())[$leader['id']] ?? null;
            if ($sender !== null) {
                $target = $this->Player($targets, $sender);
                $status = $this->ReadPlayer($target, $targets);
            }
        }
        $id = $target['id'];
        if (!self::SupportsJump($target, $status) || ($input['expected_index'] ?? null) !== ($status['queue_index'] ?? 0) ||
            ($input['expected_title'] ?? '') !== ($status['title'] ?? '')) {
            throw new RuntimeException('Titel gewechselt oder Springen nicht verfügbar. Bitte die Wiedergabe prüfen.');
        }
        if ($track) {
            $page = $this->PlaybackQueue($input, $targets, $api);
            if (($input['revision'] ?? '') !== $page['revision'] || !isset($page['items'][$value - $page['offset']])) {
                throw new RuntimeException('Die Wiedergabeliste hat sich geändert. Bitte erneut öffnen.');
            }
        } elseif ($value >= ($status['duration'] ?? 0)) {
            throw new RuntimeException('Die Spielzeit liegt ausserhalb des Titels.');
        }
        if ($target['provider'] === 'airplay') {
            $this->AirPlayTarget($target, $input['action'], ['value' => $value, 'expected_index' => $status['queue_index']]);
        } elseif ($track && $target['provider'] === 'bose') {
            if (!$this->SkipBose($id, $value - $status['queue_index'])) throw new RuntimeException('Titel nicht verfügbar.');
        } else {
            $api->jump($target, $this->Server($target), $track, $value);
            if ($track && $target['provider'] === 'sonos') $this->RememberSonosPause($id, false);
        }
        $this->QueuePlaybackRefresh($id);
        return ['target_id' => $leader['id']];
    }

    protected function MusicRequest(array $input): array
    {
        $sources = $this->Sources();
        $targets = $this->Players();
        $catalog = new MusicCatalog($this->Network());
        $api = new MusicPlayers($this->Network());
        $action = $input['action'] ?? '';
        switch ($action) {
            case 'state':
                return $this->State($sources, $targets);
            case 'queue_play':
            case 'seek':
                return $this->JumpPlayback($input, $targets, $api);
            case 'queue':
                return $this->PlaybackQueue($input, $targets, $api);
            case 'playback':
                return ['outputs' => $this->Outputs($targets)];
            case 'cover':
                return ['image' => $this->Cover(self::Text($input['ref'] ?? null, 70), $targets, $sources)];
            case 'recent':
                $ids = self::Ids($input['source_ids'] ?? null, $sources, true);
                return ['results' => $this->RecentAlbums(array_intersect_key($sources, array_fill_keys($ids, true)), $catalog)];
            case 'favorite':
                return $this->SetFavorite($input, $sources, $catalog);
            case 'refresh':
                if (isset($input['target_id'])) {
                    $target = $this->Player($targets, self::Text($input['target_id']));
                    $pending = $this->BufferArray('PlaybackRefresh');
                    if (in_array($target['id'], $pending, true)) {
                        $this->StoreBuffer('PlaybackRefresh', array_values(array_diff($pending, [$target['id']])));
                    }
                    $this->ReadPlayer($target, $targets);
                    $sender = $this->SonosAirPlaySessions($targets, $this->Snapshot())[$target['id']] ?? null;
                    if ($sender !== null) $this->ReadPlayer($targets[$sender], $targets);
                }
                return ['outputs' => $this->Outputs($targets), 'complete' => true];
            case 'sources':
            case 'targets':
                $selection = $this->Attribute('Selection');
                $permitted = $action === 'sources' ? $sources : array_filter($targets, static fn ($t) => $t['allowed']);
                if ($action === 'sources' && isset($input['expected_sources'])) {
                    $expected = self::Ids($input['expected_sources'], $sources, true);
                    $current = $this->State($sources, $targets)['source_ids'];
                    if (array_diff($expected, $current) || array_diff($current, $expected)) {
                        throw new RuntimeException('Die Quellenwahl hat sich geändert. Bitte nochmals öffnen.');
                    }
                }
                $selection[$action] = self::Ids($input[$action === 'sources' ? 'source_ids' : 'target_ids'] ?? null, $permitted);
                $this->Store('Selection', $selection);
                return $this->State($sources, $targets);
            case 'search':
                $kind = $input['kind'] ?? '';
                if (!in_array($kind, ['all', ...self::KINDS], true)) throw new RuntimeException('Unbekannter Suchfilter.');
                $ids = self::Ids($input['source_ids'] ?? null, $sources);
                $query = $input['query'] ?? null;
                $page = $catalog->search(array_intersect_key($sources, array_fill_keys($ids, true)), $kind,
                    $kind === 'playlist' && $query === '' ? '' : self::Text($query, 160), self::Offset($input));
                $page['results'] = $this->CatalogArtwork($page['results'], $sources);
                return $page;
            case 'browse':
                $kind = $input['kind'] ?? '';
                if (!in_array($kind, ['artist', 'album', 'playlist'], true)) throw new RuntimeException('Dieser Treffer hat keine Titelliste.');
                $source = $sources[self::Text($input['source_id'] ?? null)] ?? throw new RuntimeException('Musikquelle fehlt.');
                $page = $catalog->browse($source, $kind, self::Text($input['id'] ?? null), self::Offset($input));
                $page['results'] = $this->CatalogArtwork($page['results'], $sources);
                return $page;
            case 'play':
                return $this->PlaySelection($input, $sources, $targets, $catalog, $api);
            case 'radio':
                return $this->PlaySelection($this->Attribute('LastRadio'), $sources, $targets, $catalog, $api);
            case 'volume':
                $target = $this->Player($targets, self::Text($input['target_id'] ?? null));
                $level = self::Level($input['volume'] ?? null);
                if ($target['provider'] === 'airplay') $this->AirPlayTarget($target, 'volume', ['volume' => $level]);
                else $api->volume($target, $this->Server($target), $level);
                $this->RememberVolume($target['id'], $level);
                return ['volume' => $level, 'outputs' => $this->Outputs($targets)];
            case 'control':
            case 'transport':
                $command = $input['command'] ?? '';
                if ($command === 'resume') $command = 'start';
                if (!in_array($command, self::COMMANDS, true)) throw new RuntimeException('Ungültiger Wiedergabebefehl.');
                $id = $input['target_id'] ?? ($this->Attribute('Selection')['targets'][0] ?? null);
                $target = $this->Player($targets, self::Text($id));
                $expected = isset($input['expected_members']) ? self::Ids($input['expected_members'], $targets) : null;
                [$coordinator, $members] = $this->Group($target, $targets, $expected);
                if (count($members) > 1 && empty($input['grouped']) && $action === 'transport') {
                    throw new RuntimeException('Dieser Befehl betrifft die ganze Gruppe.');
                }
                $skip = in_array($command, ['next', 'previous'], true);
                $stoppedAirPlay = false;
                if ($target['provider'] === 'sonos') {
                    $snapshot = $this->Snapshot();
                    $native = $snapshot[$coordinator['id']] ?? [];
                    $stoppedAirPlay = $command === 'stop' && ($native['playback_source'] ?? '') === 'airplay';
                    $sender = $this->SonosAirPlaySessions($targets, $snapshot)[$coordinator['id']] ?? null;
                    if ($sender !== null) {
                        $this->AirPlayTarget($targets[$sender], $command);
                        if ($command === 'stop') {
                            $this->FinishManagedAirPlayStop($sender, $coordinator, $members, $targets, $api);
                            return ['target_id' => $coordinator['id'], 'outputs' => $this->Outputs($targets)];
                        }
                        $this->RememberSonosAirPlayStop($members, false);
                        if ($skip) {
                            $this->QueuePlaybackRefresh($sender);
                            return ['target_id' => $coordinator['id']];
                        }
                        $this->ReadPlayer($targets[$sender], $targets);
                        return ['target_id' => $coordinator['id'], 'outputs' => $this->Outputs($targets)];
                    }
                }
                if ($target['provider'] === 'airplay') {
                    $snapshot = $command === 'stop' ? $this->Snapshot() : [];
                    $this->AirPlayTarget($target, $command);
                    if ($command === 'stop') {
                        $sonosId = array_search($target['id'], $this->SonosAirPlaySessions($targets, $snapshot), true);
                        $sonos = $sonosId === false ? null : $targets[$sonosId];
                        $rooms = $sonos === null ? [] : ($snapshot[$sonosId]['members'] ?? [$sonosId]);
                        $this->FinishManagedAirPlayStop($target['id'], $sonos, $rooms, $targets, $api);
                        return ['target_id' => $target['id'], 'outputs' => $this->Outputs($targets)];
                    }
                } elseif ($target['provider'] !== 'bose' || !$skip ||
                    !$this->SkipBose($target['id'], $command === 'next' ? 1 : -1)) {
                    $api->transport($coordinator, $this->Server($coordinator), $command);
                }
                if ($target['provider'] === 'sonos' && !$skip) {
                    if ($command !== 'stop') $this->RememberSonosAirPlayStop($members, false);
                    $this->RememberSonosPause($coordinator['id'], $command === 'pause');
                }
                if ($target['provider'] === 'bose' && $command === 'stop') {
                    $queue = $this->BufferArray('QueueBose');
                    unset($queue[$target['id']]);
                    $this->StoreBuffer('QueueBose', $queue);
                }
                if ($skip) {
                    $this->QueuePlaybackRefresh($coordinator['id']);
                    return ['target_id' => $coordinator['id']];
                }
                $this->RefreshTransport($coordinator, $members, $targets, $api, $stoppedAirPlay);
                return ['target_id' => $coordinator['id'], 'outputs' => $this->Outputs($targets)];
            case 'group_join':
            case 'group_leave':
            case 'group_volume':
            case 'group_sync_volume':
                $target = $this->Player($targets, self::Text($input['target_id'] ?? null));
                if (in_array($target['provider'], ['bose', 'airplay'], true)) {
                    throw new RuntimeException('Gruppierung steht für Sonos und LMS zur Verfügung.');
                }
                $topology = $target['provider'] === 'sonos' ? $api->sonosGroups($target) : null;
                [$master, $members] = $this->Group($target, $targets, self::Ids($input['expected_members'] ?? null, $targets), $topology);
                if ($action === 'group_join' || $action === 'group_leave') {
                    $member = $this->Player($targets, self::Text($input['member_id'] ?? null));
                    $join = $action === 'group_join';
                    if ($master['provider'] !== $member['provider'] ||
                        ($master['provider'] === 'lms' && $master['url'] !== $member['url']) ||
                        $join === in_array($member['id'], $members, true)) throw new RuntimeException('Ungültige Gruppenänderung.');
                    $successor = null;
                    $affected = [...$members, $member['id']];
                    if ($join && $topology !== null) {
                        [$previousLeader, $previousMembers] = $this->Group($member, $targets, null, $topology);
                        $affected = array_values(array_unique([...$affected, ...$previousMembers]));
                        $remaining = array_values(array_diff($previousMembers, [$member['id']]));
                        if ($previousLeader['id'] === $member['id'] && $remaining !== []) {
                            $successor = $targets[$remaining[0]];
                            $api->handOverSonosGroup($member, $successor);
                            $this->RememberSonosPause($successor['id'], isset($this->BufferArray('SonosPaused')[$member['id']]));
                        }
                    }
                    if ($master['id'] === $member['id']) {
                        $remaining = array_values(array_diff($members, [$master['id']]));
                        if ($master['provider'] !== 'sonos' || $remaining === []) {
                            throw new RuntimeException('Dieser Player kann seine Gruppe erst abgeben, wenn ein anderer Player sie führt.');
                        }
                        $successor = $targets[$remaining[0]];
                        $api->handOverSonosGroup($master, $successor);
                        $wasPaused = isset($this->BufferArray('SonosPaused')[$master['id']]);
                        $this->RememberSonosPause($successor['id'], $wasPaused);
                        $this->RememberSonosPause($master['id'], false);
                    } else {
                        $api->grouping($master, $member, $this->Server($master), $join);
                        if ($join && $master['provider'] === 'sonos') $this->RememberSonosPause($member['id'], false);
                    }
                    $this->SetBuffer('SonosGroups', '');
                    $updated = $this->ReadPlayer($member, $targets);
                    if ($master['provider'] === 'sonos') {
                        if ($successor !== null && !($this->Snapshot()[$successor['id']]['status_known'] ?? false)) {
                            $this->ReadPlayer($successor, $targets);
                        }
                        $this->RefreshSonosGroupSnapshots($targets, $affected);
                        $observedGroup = $updated['group_id'] ?? '';
                        if ($observedGroup !== ($join ? $master['id'] : $member['id'])) {
                            $this->SetBuffer('SonosGroups', '');
                        }
                    }
                    return ['outputs' => $this->Outputs($targets)];
                } else {
                    $levels = [];
                    foreach ($members as $member) {
                        $levels[$member] = self::Level($api->readVolume($targets[$member], $this->Server($targets[$member])));
                    }
                    $average = (int) round(array_sum($levels) / count($levels));
                    $delta = $action === 'group_volume' ? self::Level($input['volume'] ?? null) - $average : 0;
                    foreach ($levels as $member => $level) {
                        $requested = $action === 'group_volume' ? max(0, min(100, $level + $delta)) : min($levels);
                        $api->volume($targets[$member], $this->Server($targets[$member]), $requested);
                        $this->RememberVolume($member, $requested);
                    }
                }
                return ['outputs' => $this->Outputs($targets)];
        }
        throw new RuntimeException('Unbekannte Musikanfrage.');
    }
}
