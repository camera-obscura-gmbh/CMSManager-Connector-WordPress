# Build und Veröffentlichung

Für den Build werden PHP, Python 3, ZIP und eine Shell benötigt. `sh scripts/build.sh dist` baut das Installationspaket und die Prüfsumme. Darauf basierend erzeugt das Skript `update.json`. Derselbe Commit muss unter denselben Build-Werkzeugen dieselben Dateien erzeugen.

1. Version in Quellcode, Plugin-Header und Changelog abgleichen.
2. Connector-CI auf dem Release-Commit prüfen. Nach Freigabe einen Tag `vX.Y.Z` anlegen und den Workflow **Connector CI** auf diesem Tag mit **Create a release draft** starten.
3. Der Workflow baut und prüft das Paket erneut. Er erstellt bei Erfolg einen Entwurf mit dem ZIP, den passenden Update-Metadaten und `SHA256SUMS`.
4. Erst den vollständigen Entwurf freigeben. Den neuen unterstützten Stand als neuesten Release markieren. Historische Releases dürfen den aktuellen Update-Kanal nicht ersetzen.
5. Metadaten über die stabile Adresse `https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress/releases/latest/download/update.json` und das ZIP über dessen versionierte Adresse prüfen.

Originalpakete historischer Releases werden unverändert bereitgestellt. Die ursprüngliche Fassung des Quellcodes ist jeweils über den Connector-Tag zugänglich.
