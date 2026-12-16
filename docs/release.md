# Build und Veröffentlichung

Für den Build werden PHP, Python 3, ZIP und eine Shell benötigt. `sh scripts/build.sh dist` baut das Installationspaket und die Prüfsumme. Darauf basierend erzeugt das Skript `update.json`. Derselbe Commit muss unter denselben Build-Werkzeugen dieselben Dateien erzeugen.

Der Build übernimmt die fünf neuesten Abschnitte aus der im ZIP enthaltenen `CHANGELOG.md` in `update.json`. Beginne mit der Paketversion als `## X.Y.Z` und verwende pro Änderung eine Zeile mit `- `. Die gesamte Update-Datei darf höchstens 16 KiB groß sein.

1. Version in Quellcode, Plugin-Header und Changelog abgleichen.
2. Übertrage die geprüften Änderungen auf `main`. Setze nach erfolgreicher Pflicht-CI auf `main` den annotierten Tag `vX.Y.Z` auf genau den geprüften Commit und verwende die Änderungen dieser Version als Tag-Nachricht.
3. Starte **Connector CI** mit dem Tag als Ref und `prepare_release=true`. Übergebe den direkten Actions-Link aus `html_url` der [Dispatch-Antwort](https://docs.github.com/en/rest/actions/workflows#create-a-workflow-dispatch-event) (API-Version `2026-03-10`).

Der Workflow verlangt die erfolgreiche Pflicht-CI für genau diesen Commit auf `main`. Läuft sie noch, wartet GitHub Actions bis zu 15 Minuten darauf. Jeder Integrationsjob prüft die Reproduzierbarkeit und übergibt eine SHA-256-Prüfsumme über die Dateinamen und Einzelprüfsummen. Der Entwurfsjob baut das Paket erneut und verlangt Übereinstimmung mit allen Integrationsjobs. Er lädt die Dateien direkt in den Entwurf, lädt sie zur Kontrolle wieder herunter und vergleicht sie bytegenau.

Die WordPress-Browsertests speichern vorhandene Screenshots nur bei Fehlern für zwei Tage als Actions-Artefakt.

## Manuelle Freigabe

Öffne den Lauf und prüfe Tag, Commit und Entwurf. Gib die Umgebung `connector-release` über **Review deployments** frei. Erst danach prüft der Workflow erneut Tag, Entwurfs-ID, Dateibestand, Prüfsummen und Update-Metadaten. Bei Abweichungen bricht er ab. Prüfe einen verbliebenen Entwurf vor einem neuen Versuch.

Nach der Veröffentlichung als neuester unveränderlicher Release prüft der Workflow den öffentlichen Latest-Feed und die versionierte ZIP. Prüfe bei einem nachträglichen Fehler den Update-Kanal und veröffentliche gegebenenfalls eine korrigierte Version über den regulären Prozess.

## Einmalige GitHub-Einstellungen

- Unveränderliche Releases aktivieren.
- `main` gegen Force-Push und Löschen schützen und die Integrationsjobs als Pflichtprüfungen hinterlegen. Ein Pull Request kann ohne Zweitreview auskommen.
- Erstellung von `v*`-Tags auf Repository-Administratoren beschränken. Änderungen und Löschung dieser Tags mit einer separaten Regel ohne Ausnahmen sperren.
- GitHub-Umgebung `connector-release` auf Versionstags beschränken und den Betreiber als erforderlichen Reviewer hinterlegen. Selbstfreigabe zulassen, damit der alleinige Betreiber veröffentlichen kann. Erst bei wirksamem Umgebungsschutz die Umgebungsvariable `CONNECTOR_RELEASE_READY` auf `true` setzen. Diese Variable gehört ausschließlich in die Umgebung.
- Der Betreiber veröffentlicht über den Workflow. GitHub-Benutzer mit ausreichenden Repository-Rechten können Releases außerhalb des Workflows verwalten. Diese Rechte entsprechend klein halten.

Originalpakete historischer Releases werden unverändert bereitgestellt. Die ursprüngliche Fassung des Quellcodes ist jeweils über den Connector-Tag zugänglich.
