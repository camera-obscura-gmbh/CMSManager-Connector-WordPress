# CMSManager-Connector für WordPress

## Verbindliche Architekturentscheidungen

- Behalte die nativen Update-Funktionen von WordPress bei. Ändere den CMS-Core nicht und betreibe keinen eigenen Update-Server.
- Setze keine zusätzlichen Plugins oder Must-Use-Plugins ein. Hardware-Sicherheitsschlüssel und regelmäßige manuelle Signaturbestätigungen sind ausgeschlossen.
- Wähle verhältnismäßige Sicherheitsmaßnahmen. Wäge den konkreten Schutzgewinn gegen Betriebsaufwand und Auswirkungen auf native Updates ab.

## Sicherheitsgrenzen

- Halte den Status-Endpunkt lesend und API-v1-kompatibel. Er setzt HTTPS und ein eigenes Bearer-Token voraus. Speichere nur den Token-Hash, vergleiche ihn zeitkonstant und behalte getrennte Anfragelimits, die Parallelitätsgrenze und den Cache-Schutz bei. [API-Vertrag](api/README.md)
- Beschränke Aktivieren, Deaktivieren sowie Erzeugen, Ersetzen und Widerrufen von Tokens auf berechtigte CMS-Administratoren. Verwende die nativen WordPress-Funktionen für REST, Berechtigungen und Updates. Einstellungen und Token gelten pro Site. Die Update-Suche verwendet die WordPress-eigenen Quellen und Caches.
- Halte native Update-Abfragen und Status-Abfragen getrennt. Verwende für Connector-Updates ausschließlich die öffentlichen HTTPS-Release-Dateien und prüfe die Paket-Prüfsumme im vorgesehenen Update-Verfahren. Halte Website-URLs, Tokens, Cookies und Nutzerdaten aus dem öffentlichen Update-Kanal.
- Ausgeschlossen sind CMS-Schreibzugriffe über die Statusroute, unverschlüsselter Statuszugriff, Klartextspeicherung oder Protokollierung von Tokens sowie die Weitergabe von Anmeldedaten über den Update-Kanal.
- Halte vertrauliche Sicherheitsberichte und akzeptierte Restrisiken dauerhaft in der geschützten internen Ablage des Betreibers. Öffentliche Issues, Pull Requests und Release-Notizen bleiben frei von vertraulichen Angaben. [Sicherheitsrichtlinie](SECURITY.md)

## Entwicklung und Veröffentlichung

- Verwende synthetische CMS-Installationen und Testdaten. Installiere oder aktualisiere Kunden- und Musterwebsites nur mit ausdrücklicher Zustimmung.
- Prüfe Änderungen an Paket oder Verhalten mit `sh scripts/build.sh <ausgabe>` und der Connector-CI. Achte auf den Statusvertrag, native Installation und Updates sowie den Erhalt der Konfiguration bei einem regulären Update.
- Versioniere Pakete unabhängig von API v1. Gleiche die Paketversion mit Manifest beziehungsweise Plugin-Header und Changelog ab. Versionstags zeigen auf den geprüften Commit auf `main`. Veröffentliche ausschließlich nach ausdrücklicher Betreiberfreigabe über die geschützte Release-Umgebung. [Build und Veröffentlichung](docs/release.md)

## Codex bei ausdrücklichem Release-Auftrag

1. Version, Changelog und Release-Angaben prüfen und bei Bedarf aktualisieren.
2. Geprüfte Änderungen zu GitHub übertragen. Den annotierten Tag `vX.Y.Z` nur für einen Commit mit erfolgreicher Pflicht-CI auf `main` setzen.
3. `ci.yml` per Workflow Dispatch auf dem Versionstag mit `prepare_release=true` starten.
4. Die `html_url` der Dispatch-Antwort (API-Version `2026-03-10`) als direkten Actions-Link übergeben und den Auftrag beenden.

GitHub Actions prüft den Entwurf. Der Betreiber gibt die Veröffentlichung im Lauf über `Review deployments` manuell frei. Keine Wartezeit, Statusabfragen oder automatische Überwachung durch Codex. Fehleranalyse, weitere Überwachung und lokale Ersatzbuilds nur auf ausdrücklichen Wunsch.
