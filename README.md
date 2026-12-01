# WordPress-Connector

Ziel sind gepflegte WordPress-7.1-Installationen mit PHP 8.3 bis 8.5. Verwende die von CI gepackte Datei `cmsmanager-wordpress-1.0.0.zip`.

1. Öffne **Plugins → Neues Plugin hinzufügen → Plugin hochladen**, installiere das ZIP und aktiviere es.
2. Öffne **Einstellungen → CMSManager Connector**. Erzeuge ein Token, kopiere es einmalig und aktiviere den Connector.
3. Trage den HTTPS-Endpunkt und das Token beim Anlegen oder unter **Einstellungen bearbeiten** in CMSManager ein. Speichere und klicke auf der Website-Detailseite **Jetzt abfragen**.

WordPress muss die Verbindung als HTTPS erkennen. Der Webserver muss den `Authorization`-Header an PHP weitergeben. Bei Setups mit mehreren WordPress-Websites im Netzwerk sind Einstellungen und Token pro Site zu pflegen. Die Abfrage liest den WordPress-Cache für Core, Plugins und Themes. Bei fehlenden oder mindestens zwölf Stunden alten Ergebnissen startet sie die WordPress-eigene Update-Suche für die betreffende Kategorie. Dabei kann WordPress seine Update-Quellen kontaktieren und den Cache auffrischen. Pro Kategorie versucht der Connector das höchstens einmal in fünf Minuten. Privilegierte CMS-Benutzer können das Token ersetzen, widerrufen oder den Connector deaktivieren.

Wenn Angebote nur im WordPress-Adminbereich sichtbar sind, öffne dort **Dashboard → Aktualisierungen** oder **Plugins**. Der Connector übernimmt in diesen Ansichten die bereits sichtbaren Daten. Unter **Einstellungen → CMSManager Connector → Update-Daten übernehmen** kannst du außerdem sehen, wie viele Angebote in dieser Ansicht vorliegen. Die Kopie gilt für bis zu 24 Stunden und nur für die jeweils installierte Version. Anschließend wählst du in CMSManager **Jetzt abfragen**.

Wenn WordPress bei einer Connector-Abfrage leere Update-Transients liefert, prüft der Connector den Objekt-Cache und die WordPress-Site-Optionen über die WordPress-API. Bei aktivem externem Objekt-Cache berücksichtigt er Site-Optionen nur, wenn der gespeicherte Prüfzeitpunkt höchstens 24 Stunden zurückliegt und mindestens so aktuell ist wie der sichtbare Cache-Stand. **Update-Quelle der letzten Abfrage** im Connector-Menü zeigt, ob dabei der gespeicherte WordPress-Cache oder die Admin-Kopie genutzt wurde.

Nach den regulären WordPress-Hintergrundprüfungen übernimmt ein aktiver Connector die sichtbaren Ergebnisse in eigene Optionen für Core, Plugins und Themes. Sind die WordPress-Cache-Daten bei der Abfrage leer, kann der Connector auf diese Ergebnisse bis zu 24 Stunden nach dem ursprünglichen Prüfzeitpunkt zurückgreifen. Die Quelle heißt dann **WordPress-Hintergrundprüfung**. Der Connector legt dafür keine eigenen Zeitpläne an.

Ergebnisse der Suche beim Abruf erscheinen als **Aktive WordPress-Update-Suche**. Der Connector speichert den Prüfzeitpunkt und die benötigten Versionsangaben, damit auch der nächste Abruf sie bei leerem WordPress-Cache verwenden kann.

## Daten auf der WordPress-Seite

Der Connector speichert den Token-Hash und den Aktivierungsstatus als WordPress-Option `cmsmanager_connector_settings`. `cmsmanager_connector_last_access` speichert den Zeitpunkt des letzten erfolgreichen Zugriffs. Der Connector mit Admin-Fallback hält zusätzlich eine Kopie der Update-Angebote in `cmsmanager_connector_admin_updates` für bis zu 24 Stunden vor. Diese Option enthält Versionsinformationen. WordPress verwaltet die regulären Update-Caches separat als Site-Transients `update_core`, `update_plugins` und `update_themes`.

Für einen Vergleich kannst du unter **Plugins → Plugin hochladen** die gewünschte ältere Connector-ZIP hochladen und **Aktuelle Version durch hochgeladene ersetzen** wählen. Das gespeicherte Token bleibt beim Austausch gültig. Der ursprüngliche Connector liest die regulären Update-Caches und ignoriert die Zusatzoption des späteren Admin-Fallbacks. Eine erneute erfolgreiche Abfrage in CMSManager ersetzt dort das letzte gespeicherte Ergebnis.
