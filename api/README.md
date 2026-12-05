# Connector-API v1

Der Status-Endpunkt verwendet GET über HTTPS und erwartet den Header `Authorization: Bearer <token>`. Der Connector zeigt die URL im CMS an. Die Antwort enthält CMS-, PHP- und Erweiterungsdaten und ist über `Cache-Control: no-store, private` vor gemeinsam genutzten Caches geschützt.

Das [Status-Schema](status-v1.schema.json) entspricht API v1. `api_version` und `connector_version` werden unabhängig verwaltet. `null` bei `update_available` bedeutet, dass für den betreffenden Eintrag keine belastbare Auskunft vorliegt.
