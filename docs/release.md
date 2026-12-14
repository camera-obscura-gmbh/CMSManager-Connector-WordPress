# Build und Veröffentlichung

Für den Build werden PHP, Python 3, ZIP und eine Shell benötigt. `sh scripts/build.sh dist` baut das Installationspaket und die Prüfsumme. Darauf basierend erzeugt das Skript `update.json`. Derselbe Commit muss unter denselben Build-Werkzeugen dieselben Dateien erzeugen.

Der Build übernimmt die fünf neuesten Abschnitte aus der im ZIP enthaltenen `CHANGELOG.md` in `update.json`. Beginne mit der Paketversion als `## X.Y.Z` und verwende pro Änderung eine Zeile mit `- `. Die gesamte Update-Datei darf höchstens 16 KiB groß sein.

1. Version in Quellcode, Plugin-Header und Changelog abgleichen.
2. Nach erfolgreicher Pflicht-CI für den zusammengeführten Commit auf `main` einen Tag `vX.Y.Z` genau auf diesen Commit setzen. Den Workflow **Connector CI** für diesen Tag mit **Prepare a checked release and wait for publication approval** starten.
3. Der Workflow prüft den Tag, testet und baut das Paket reproduzierbar und erstellt daraus den Release-Entwurf.
4. Die Veröffentlichung im Workflow über **Review deployments** für die Umgebung `connector-release` freigeben. Der Job lädt den Entwurf erneut herunter, vergleicht seine Assets bytegenau mit den getesteten Dateien und veröffentlicht ihn als neuesten unveränderlichen Release.
5. Der Workflow prüft anschließend den öffentlichen Latest-Feed und die versionierte ZIP. Ein Fehler nach Veröffentlichung ist im Actions-Lauf sichtbar. In diesem Fall den Update-Kanal prüfen und einen korrigierten Stand über den regulären Release-Prozess veröffentlichen.

## Einmalige GitHub-Einstellungen

- Unveränderliche Releases aktivieren.
- `main` gegen Force-Push und Löschen schützen und die Integrationsjobs als Pflichtprüfungen hinterlegen. Ein Pull Request kann ohne Zweitreview auskommen.
- Erstellung von `v*`-Tags auf Repository-Administratoren beschränken. Änderungen und Löschung dieser Tags mit einer separaten Regel ohne Ausnahmen sperren.
- GitHub-Umgebung `connector-release` auf Versionstags beschränken und den Betreiber als erforderlichen Reviewer hinterlegen. Selbstfreigabe zulassen, damit der alleinige Betreiber veröffentlichen kann. Erst bei wirksamem Umgebungsschutz die Umgebungsvariable `CONNECTOR_RELEASE_READY` auf `true` setzen. Diese Variable gehört ausschließlich in die Umgebung.
- Der Betreiber veröffentlicht über den Workflow. GitHub-Benutzer mit ausreichenden Repository-Rechten können Releases außerhalb des Workflows verwalten. Diese Rechte entsprechend klein halten.

Originalpakete historischer Releases werden unverändert bereitgestellt. Die ursprüngliche Fassung des Quellcodes ist jeweils über den Connector-Tag zugänglich.
