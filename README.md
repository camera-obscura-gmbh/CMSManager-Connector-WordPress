# WordPress-Connector

Der Connector unterstützt WordPress ab 7.1 und PHP ab 8.3. Lade die ZIP-Datei aus den [Connector-Releases](https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress/releases).

1. Öffne **Plugins → Neues Plugin hinzufügen → Plugin hochladen**, installiere das ZIP und aktiviere es.
2. Öffne **Einstellungen → CMSManager Connector**. Erzeuge ein Token, kopiere es einmalig und aktiviere den Connector.
3. Trage den HTTPS-Endpunkt und das Token beim Anlegen oder unter **Einstellungen bearbeiten** in CMSManager ein. Speichere und klicke auf der Website-Detailseite **Jetzt abfragen**.

WordPress muss die Verbindung als HTTPS erkennen. Der Webserver muss den `Authorization`-Header an PHP weitergeben. Bei Setups mit mehreren WordPress-Websites im Netzwerk sind Einstellungen und Token pro Site zu pflegen. Die Abfrage liest den WordPress-Cache für Core, Plugins und Themes. Bei fehlenden oder mindestens zwölf Stunden alten Ergebnissen startet sie die WordPress-eigene Update-Suche für die betreffende Kategorie. Dabei kann WordPress seine Update-Quellen kontaktieren und den Cache auffrischen. Pro Kategorie versucht der Connector das höchstens einmal in fünf Minuten. Privilegierte CMS-Benutzer können das Token ersetzen, widerrufen oder den Connector deaktivieren.

Wenn Angebote nur im WordPress-Adminbereich sichtbar sind, öffne dort **Dashboard → Aktualisierungen**, **Plugins** oder **Themes**. Der aktive Connector übernimmt die sichtbaren Angebote beim Öffnen dieser Ansichten. **Einstellungen → CMSManager Connector → Update-Daten übernehmen** löst die Kopie manuell aus und zeigt die Anzahl der übernommenen Angebote. CMSManager verwendet die Kopie für bis zu 24 Stunden und für die jeweils installierte Version. Wähle anschließend in CMSManager **Jetzt abfragen**.

Wenn WordPress bei einer Connector-Abfrage leere Update-Transients liefert, prüft der Connector den Objekt-Cache und die WordPress-Site-Optionen über die WordPress-API. Bei aktivem externem Objekt-Cache berücksichtigt er Site-Optionen nur, wenn der gespeicherte Prüfzeitpunkt höchstens 24 Stunden zurückliegt und mindestens so aktuell ist wie der sichtbare Cache-Stand. **Update-Quelle der letzten Abfrage** nennt die verwendeten Quellen. **Cache-Diagnose der letzten Abfrage** zeigt die geprüften Quellen je Kategorie und die aus der Admin-Kopie ergänzten Angebote.

Nach den regulären WordPress-Hintergrundprüfungen übernimmt ein aktiver Connector die sichtbaren Ergebnisse in eigene Optionen für Core, Plugins und Themes. Sind die WordPress-Cache-Daten bei der Abfrage leer, kann der Connector auf diese Ergebnisse bis zu 24 Stunden nach dem ursprünglichen Prüfzeitpunkt zurückgreifen. Die Quelle heißt dann **WordPress-Hintergrundprüfung**. Bleibt in einer Kategorie mit übernommener Prüfung der Status für installierte Versionen unbekannt und liegt kein passendes Update-Angebot vor, startet der Connector auch bei einer jüngeren Hintergrundprüfung oder einer mindestens eine Stunde alten übernommenen aktiven Suche einen neuen Versuch. Der Connector legt dafür keine eigenen Zeitpläne an.

Bei jedem Abruf vergleicht der Connector die installierten Plugins und Themes mit der Versionsliste der verwendeten WordPress-Prüfung. Bei einer neuen Erweiterung oder geänderten Version fordert er für die betroffene Kategorie eine neue Prüfung an, auch wenn andere Updates noch offen sind. Das gilt auch für gespeicherte Prüfstände bei leerem Objekt-Cache. Die fünf Minuten Abstand zum letzten Suchversuch bleiben bestehen. Ohne Versionsliste gelten die bisherigen Zeitgrenzen. Ein unverändertes eigenes Theme ohne Update-Auskunft bleibt unbekannt und gilt nicht als Neuinstallation.

Bei einer aktiven Plugin- oder Theme-Suche berücksichtigt WordPress den Cache-Zeitstempel für diesen Versuch als abgelaufen. Der Connector ändert dafür weder die Einstellungen des Objekt-Caches noch löscht er dessen Daten. In der Cache-Diagnose zeigt **Aktive Suche** das Ergebnis oder den Grund für einen übersprungenen Versuch. **An CMSManager gemeldet** zählt die verfügbaren Updates, aktuellen Versionen und unbekannten Ergebnisse je Kategorie.

Ergebnisse der Suche beim Abruf erscheinen als **Aktive WordPress-Update-Suche**. Der Connector speichert den Prüfzeitpunkt und die benötigten Versionsangaben, damit auch der nächste Abruf sie bei leerem WordPress-Cache verwenden kann. Verfügbare Angebote bleiben bei einem fehlgeschlagenen Abruf erhalten. Zuvor als aktuell gemeldete Versionen erscheinen bis zur erneuten Bestätigung als unbekannt.

## Daten auf der WordPress-Seite

Der Connector speichert den Token-Hash und den Aktivierungsstatus als WordPress-Option `cmsmanager_connector_settings`. `cmsmanager_connector_last_access` speichert den Zeitpunkt des letzten erfolgreichen Zugriffs. Die Admin-Kopie liegt unter `cmsmanager_connector_admin_updates`. Übernommene Prüfstände, letzte Suchversuche sowie Quelle und Diagnose der letzten Abfrage liegen in separaten `cmsmanager_connector_…`-Optionen. WordPress verwaltet die regulären Update-Caches als Site-Transients `update_core`, `update_plugins` und `update_themes`.

Für einen gezielten Versionsvergleich kannst du unter **Plugins → Plugin hochladen** das passende Connector-ZIP aus dem gewünschten CI-Lauf hochladen und **Aktuelle Version durch hochgeladene ersetzen** wählen. Beim Austausch des Plugins bleibt das in den Einstellungen gespeicherte Token erhalten. Eine erneute erfolgreiche Abfrage in CMSManager aktualisiert dort den gespeicherten Stand.

Beim endgültigen Löschen über WordPress werden die Einstellungen, der Token-Hash und die eigenen Prüfdaten entfernt. In Multisite gilt das für die Sites des aktuellen Netzwerks. Bei gewöhnlicher Deaktivierung und bei Aktualisierungen bleibt die Konfiguration erhalten.

## Updates

Installiere Version 1.2.2 bei einer Erstinstallation über die reguläre ZIP-Installation von WordPress. Wenn Version 1.2.1 bereits installiert ist, kannst du über die WordPress-Pluginverwaltung auf 1.2.2 aktualisieren. Ab 1.2.1 zeigt das Änderungsprotokoll bis zu fünf Versionen einschließlich des angebotenen Updates an. Weitere Versionen erscheinen unter **Plugins**. Automatische Updates kannst du dort wie bei anderen Plugins aktivieren. Bei regulären Updates bleiben die gespeicherten Einstellungen und das Token erhalten.

Die Update-Dateien stammen aus dem öffentlichen GitHub-Repository dieses Connectors. Sie werden ohne CMSManager-Token abgerufen. Bei vorübergehenden Fehlern kannst du die Update-Prüfung später erneut starten.

[Build und Veröffentlichung](docs/release.md) · [Connector-API v1](api/README.md) · [Sicherheitsrichtlinie](SECURITY.md) · [Lizenz GPL-2.0-or-later](LICENSE)
