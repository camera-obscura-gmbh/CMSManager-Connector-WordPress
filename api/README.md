# Connector-API v1

Der Status-Endpunkt verwendet GET über HTTPS und erwartet den Header `Authorization: Bearer <token>`. Der Connector zeigt die URL im CMS an. Die Antwort enthält CMS-, PHP- und Erweiterungsdaten und ist über `Cache-Control: no-store, private` vor gemeinsam genutzten Caches geschützt.

Das [Status-Schema](status-v1.schema.json) entspricht API v1. `api_version` und `connector_version` werden unabhängig verwaltet. `null` bei `update_available` bedeutet, dass für den betreffenden Eintrag keine belastbare Auskunft vorliegt.

Bei aktivem Connector haben authentifizierte Abfragen ein eigenes Limit von 30 Anfragen pro Minute und Website. Bis zu vier Statusabfragen werden gleichzeitig verarbeitet. Ungültige Anfragen verwenden separate, anhand der vom Server gemeldeten IP-Adresse zugeordnete Kontingente. Bei ausgeschöpftem Limit liefert der Endpunkt `429` und `Retry-After: 60`. Zähler und Sperren verwenden das lokale temporäre Verzeichnis des PHP-Prozesses.
