# WordPress-Connector

Ziel sind gepflegte WordPress-7.1-Installationen mit PHP 8.3 bis 8.5. Verwende die von CI gepackte Datei `cmsmanager-wordpress-1.0.0.zip`.

1. Öffne **Plugins → Neues Plugin hinzufügen → Plugin hochladen**, installiere das ZIP und aktiviere es.
2. Öffne **Einstellungen → CMSManager Connector**. Erzeuge ein Token, kopiere es einmalig und aktiviere den Connector.
3. Trage den angezeigten HTTPS-Endpunkt in CMSManager bei der Website ein und speichere die Website. Öffne sie erneut, speichere das Token unter **CMS-Connector** und klicke **Jetzt abfragen**.

WordPress muss die Verbindung als HTTPS erkennen. Der Webserver muss den `Authorization`-Header an PHP weitergeben. Bei Setups mit mehreren WordPress-Websites im Netzwerk sind Einstellungen und Token pro Site zu pflegen. Die Abfrage liest den WordPress-Cache für Core, Plugins und Themes. Sie startet keine Aktualisierung des Caches. Privilegierte CMS-Benutzer können das Token ersetzen, widerrufen oder den Connector deaktivieren.

Wenn Angebote nur im WordPress-Adminbereich sichtbar sind, öffne dort **Dashboard → Aktualisierungen** oder **Plugins**. Der Connector übernimmt in diesen Ansichten die bereits sichtbaren Daten. Unter **Einstellungen → CMSManager Connector → Update-Daten übernehmen** kannst du außerdem sehen, wie viele Angebote in dieser Ansicht vorliegen. Die Kopie gilt für bis zu 24 Stunden und nur für die jeweils installierte Version. Anschließend wählst du in CMSManager **Jetzt abfragen**.
