# Musikzentrale

Mit der Musikzentrale für IP-Symcon spielst du **lokale Musik aus Lyrion Music Server (LMS) und Plex** sowie **Webradio über Radio Browser**. Suche, Albumcover, Favoriten, zuletzt gehörte Musik und die Auswahl der Lautsprecher stehen direkt in der Kachel zur Verfügung. Die Kachel funktioniert ohne ESP und ohne OpenAI-Konto.

Für die **optionale Sprachsteuerung** kannst du den [ESP-Sprachassistenten](https://github.com/mb-stern/ESP-Sprachassistent/tree/development) anbinden. So kannst du zum Beispiel sagen «Hey Symcon, spiele Radio SRF 1 auf Sonos Büro».

Die Kachel passt die Cover an Breite und Höhe an. Die Reihen lassen sich per Wischen oder mit den Pfeilen durchblättern. Bei Webradio verwendet sie das Senderbild aus Radio Browser und ersatzweise ein verfügbares App- oder Website-Symbol der Senderhomepage.

## Unterstützte Geräte

| Ausgabe | Geräte und Funktionen |
| --- | --- |
| Sonos | Netzwerklautsprecher und Soundbars, einzeln oder als Sonos-Gruppe |
| LMS | Squeezebox, SoftSqueeze und andere mit LMS verbundene Player, auch in LMS-Gruppen |
| Bose SoundTouch | Einzelne SoundTouch-Geräte wie die SoundTouch 300 mit erreichbarer HTTP-Audioquelle |
| AirPlay | Kompatible Audioempfänger wie Sonos One, jeweils ein Empfänger |

## Installation

In **Kern-Instanzen → Modules** die Adresse https://github.com/mb-stern/Musikzentrale.git hinzufügen und den Zweig **development** wählen.

## Wechsel von Musik und Sprache

Vor dem Wechsel ein Symcon-Backup erstellen und die Instanz-IDs notieren. Zuerst die bestehende Bibliothek über ESP-Sprachassistent auf development aktualisieren. Anschliessend Musikzentrale auf development hinzufügen. Die alte und die neue Musikzentrale dürfen wegen der identischen Modul-GUID nicht gleichzeitig geladen werden. Während des Wechsels kann die bisherige Musikinstanz vorübergehend als unbekannt erscheinen. Die Instanz und ihre Kachel behalten, keine zweite Instanz erstellen. Nach dem Laden beider Bibliotheken dieselbe Instanz-ID, Player, Favoriten und ESP-Verknüpfungen prüfen.

## Einrichten

1. Im Objektbaum einmal die Instanz **Musikzentrale** anlegen.
2. **Musikserver suchen** unter **Musikserver** wählen. Danach unter **Wiedergabegeräte** auf **Wiedergabegeräte suchen** klicken. Erreichbare Plex- und LMS-Server ohne zusätzliche Zugangsdaten sowie erkannte Sonos-, LMS- und Bose-SoundTouch-Player werden automatisch aktiviert. In den Listen **Musikserver** und **Wiedergabegeräte** übernimmst du Änderungen an **Aktiv** mit der Symcon-Bestätigung. Die offene Kachel wird direkt aktualisiert.
3. Mit dem Stift in der Zeile den jeweiligen Server oder Player bearbeiten. Beim Speichern eines Servers wird die Verbindung geprüft. Gespeicherte Serverzugänge lassen sich in ihrer Zeile löschen. Über **+** einen Server oder einen Sonos- oder Bose-Player von Hand hinzufügen. Radio Browser ist bereits als Quelle verfügbar.
4. In der Visualisierung die **Musikzentrale** öffnen und gewünschte Quellen und Ausgaben wählen. Bei Symcon-Kacheln, die du früher manuell platziert hast, kannst du die neue Instanz als Kachel auswählen.

Alben und Titel zeigen in der Suche ihre Cover aus LMS oder Plex. Radiosender zeigen das Logo aus Radio Browser, sofern verfügbar. Bei leerem Suchfeld zeigt **Zuletzt gehört** die jüngsten Starts aus der Musikzentrale und verfügbare zuletzt gehörte Alben der ausgewählten Musikserver. Ein Tipp aufs Album öffnet dessen Titel. **▶** startet die Wiedergabe auf der gewählten Ausgabe.

Die Anzeige hält geladene Bilder bis zu 24 Stunden im Browser vor. Symcon hält kleine Vorschaubilder zusätzlich im Arbeitsspeicher bereit, wenn der Browser das Speichern einschränkt.

Mit **☆** kannst du Sender, Alben und Playlists unten bei **Favoriten** speichern. **★** entfernt einen Eintrag. Im Suchfilter **Playlist** kannst du auch mit leerem Suchfeld die Musik-Playlists aus LMS und Plex auflisten. Der Play-Knopf verwendet die gewählte Ausgabe.

LMS lädt eine eigene Playlist auf einem zugehörigen LMS-Player komplett. Bei Wiedergabe über die Modul-Warteschlange gelten die ersten 50 Titel. Die Kachel zeigt diesen Hinweis bei längeren Playlists an.

Die Musikzentrale sucht und steuert direkt vom Symcon-Server aus. Für diese Funktionen kann der ESP ausgeschaltet bleiben. Der ausgewählte Player muss den Audiostream im Netzwerk erreichen können. Bei geschütztem LMS dient ein Player desselben Servers als Ausgabe. Bose SoundTouch verwendet eine direkte HTTP-Quelle und wird einzeln angesteuert. Sonos und LMS unterstützen ihre jeweiligen Gruppen. Bei Plex enthalten direkte Dateilinks zum ausgewählten Player den Plex-Token. Die Kachel selbst erhält weder Dateilinks noch Zugangsdaten.

## AirPlay

**Wiedergabegeräte suchen** erkennt AirPlay-Audioempfänger per Bonjour. Gefundene Geräte werden in der Geräteliste aktiviert und erscheinen in der Musikkachel unter **Ausgabe → AirPlay**. Bereits gespeicherte Namen und Freigaben werden beim erneuten Suchen übernommen. Die Audio-URLs kommen aus den bereits eingerichteten Musikquellen.

Die Musikzentrale liefert AirPlay für Windows x64 sowie Linux x64 und ARM64 (glibc ab 2.28) in `libs/airplay` mit. Beim ersten Gebrauch entpackt Symcon das passende Paket ins eigene Datenverzeichnis. Dafür sind keine Internetverbindung, keine Python-Installation und kein separater Dienst nötig.

Pro Wiedergabe lässt sich ein AirPlay-Empfänger wählen. Die Kachel bietet Start, Stopp, Titelwechsel und Lautstärke für die von der Musikzentrale gestartete Wiedergabe. Der erste Live-Test verwendete einen LMS-MP3-Titel auf Sonos Büro.

Bei Musik aus LMS und Plex sendet die Musikzentrale das Albumcover aus der Musikkachel als JPEG an AirPlay-Empfänger, die Cover-Metadaten unterstützen. Fehlt das Bild oder antwortet der Musikserver beim Bildabruf zu spät, läuft der Titel ohne Cover.

## Bedienung

- Eine oder mehrere Suchquellen speichern und die Suche bei Bedarf auf Interpret, Album, Titel oder Radiosender eingrenzen. Interpret und Album öffnen die nächste Ebene. Alben und Interpreten lassen sich auch zufällig abspielen.
- Freigegebene Ausgaben eines Systems auswählen. Die Musikzentrale prüft die Gruppierung und steuert die Wiedergabe.
- **Aktuelle Wiedergabe** steht oben. Die Musikzentrale fragt aktive Player regelmässig ab, auch wenn die Wiedergabe in einer anderen App gestartet wurde. Sonos- und LMS-Gruppen erscheinen gemeinsam. «Lautsprecher und Lautstärken» öffnet die Raumwahl und die Einzelregler. In der Trefferliste kann die Wiedergabe direkt beim Treffer gestartet werden.
- Verfügbare Albumcover erscheinen unter **Aktuelle Wiedergabe**. Bei Sonos und LMS betrifft der Transport die angezeigte Gruppe, wenn alle zugehörigen Geräte freigegeben sind. Die Gruppenlautstärke kann auf den leisesten Player angeglichen werden.
- **Wiedergabeliste** zeigt den aktuellen Titel hervorgehoben und bis zu 20 Titel pro Seite. Bei Sonos und LMS wird die Liste vom Gerät bzw. Server abgerufen. Bei Bose und AirPlay sind die über die Musikzentrale gestarteten Listen verfügbar. Bei steuerbaren Listen startet ein Klick auf eine Zeile den gewählten Titel in derselben Liste. Bei Gruppen gilt die Auswahl für die ganze Gruppe. Ein bereits laufender älterer AirPlay-Sender unterstützt die neuen Funktionen erst nach seinem Neustart.
- **Fortschritt** zeigt die verstrichene Zeit und die Titeldauer, wenn der Player diese meldet. Für Live-Radio entfällt der Balken. Ein Klick oder Ziehen auf dem Regler springt im laufenden Titel. Bei einer pausierten AirPlay-Wiedergabe bleibt die neue Position bis zum Fortsetzen gespeichert. Je nach Gerät und Dateiformat kann das Springen eingeschränkt sein.
- Die Musikzentrale aktualisiert pro Sekunde bis zu drei freigegebene Geräte. Geänderte und spielende Geräte haben Vorrang. Bei mehreren aktiven Gruppen oder langen Antwortzeiten kann die Aktualisierung länger dauern.
- Ein Klick aufs Cover öffnet die Detailansicht für diesen Lautsprecher über die ganze Kachel. Das Schliesskreuz oder Escape führt zurück zur Übersicht.
- **Alles** zeigt die Treffer nach Alben, Interpreten, Titeln und Radiosendern. **Mehr anzeigen** öffnet die gewählte Rubrik und lädt dort weitere Treffer nach.

Für Symcon-Skripte stehen `MUSIKZENTRALE_PlayRadio($InstanzID)` und `MUSIKZENTRALE_ControlPlayback($InstanzID, 'stop')` zur Verfügung. Weitere Steuerbefehle sind `pause`, `resume`, `previous` und `next`.

## Optionale Sprachsteuerung mit dem ESP-Sprachassistenten

1. Richte die Musikquellen und Wiedergabegeräte in der Musikzentrale ein. Prüfe in der Kachel, ob die Wiedergabe auf dem gewünschten Lautsprecher funktioniert.
2. Installiere den [ESP-Sprachassistenten](https://github.com/mb-stern/ESP-Sprachassistent/blob/development/README.md) als separates Symcon-Modul. Kopple den ESP mit Symcon und hinterlege den OpenAI-API-Schlüssel für die Sprachgespräche in der ESP-Instanz.
3. Öffne in der ESP-Instanz **Musikzentrale (optional)**. Wähle **Automatisch** oder die angezeigte Musikzentrale und übernimm die Änderung. Wiederhole diesen Schritt für jeden ESP, der Musik steuern soll.

Mehrere ESPs können dieselbe Musikzentrale und ihre freigegebenen Lautsprecher nutzen. Im Sprachbefehl kannst du das Wiedergabegerät beim Namen nennen. Wo der Assistent selbst antwortet, legst du für jeden ESP getrennt unter **Sprachantwort ausgeben auf** fest.

Mit **Keine** trennst du den jeweiligen ESP von der Musikzentrale. Die Musikkachel bleibt unabhängig davon bedienbar.

### Diagnose der Sprachsteuerung

Im Debug-Fenster der Musikzentrale zeigt «ESP-Musik» den aufgerufenen Musikbefehl, seine Laufzeit und bei der Suche die Trefferzahl. Fehlgeschlagene Anfragen werden als Warnung in Symcon protokolliert.

## Unterstützung

[Weiterentwicklung über PayPal unterstützen](https://paypal.me/mbstern)
