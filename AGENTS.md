# CMSManager-Connector

- Der REST-Endpunkt bleibt lesend und implementiert den Vertrag in `api/status-v1.schema.json`. Prüfe HTTPS, Berechtigungen und Cache-Schutz bei Änderungen am Endpunkt.
- Halte Update-Verkehr und Connector-Abfragen getrennt. Die Update-Quelle verwendet öffentliche HTTPS-Release-Dateien. Sie erhält keine Website-URL, CMSManager-Tokens, Cookies oder Nutzerdaten.
- Verwende synthetische CMS-Installationen. Installiere oder aktualisiere keine Kunden- oder Musterwebsite ohne ausdrückliche Zustimmung.
- Führe `sh scripts/build.sh <ausgabe>` und die Connector-CI aus. Der Workflow erstellt geprüfte ZIPs und Metadaten. Veröffentliche einen Release nach ausdrücklicher Freigabe.
- Vergib eine neue Version für geänderte Pakete. Die Connector-Version und API v1 werden unabhängig verwaltet.
