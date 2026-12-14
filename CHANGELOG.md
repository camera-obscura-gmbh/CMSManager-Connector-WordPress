# Änderungsprotokoll

## 1.2.2

- Nach einer Neuinstallation oder einem Versionswechsel von Plugins oder Themes prüft der Connector die betroffene Kategorie beim nächsten Abruf erneut, sobald die fünfminütige Wartezeit abgelaufen ist.

## 1.2.1

- Das Änderungsprotokoll zeigt die letzten fünf Versionen einschließlich verfügbarer Updates. Ohne aktuelle Update-Informationen erscheint die lokal installierte Versionshistorie.

## 1.2.0

- Aktive Update-Prüfungen für WordPress, Plugins und Themes über HTTPS. Bei einem fehlgeschlagenen Abruf bleiben bekannte Angebote und Prüfzeitpunkte erhalten.
- Zuverlässige Token-Verwaltung bei gleichzeitigen Änderungen im WordPress-Adminbereich.
- Getrennte Kontingente für gültige und ungültige Anfragen sowie begrenzte parallele Statusabfragen.
- Bereinigung der Connector-Daten beim Löschen über WordPress, einschließlich Multisite im aktuellen Netzwerk.
- Veröffentlichung reproduzierbarer, geprüfter Pakete über den abgesicherten Release-Workflow. Die native Update-Funktion und API v1 bleiben kompatibel.

## 1.1.0

- Die Pluginübersicht verlinkt auf die Einstellungen und zeigt ein deutsches WordPress-Detailfenster mit Installationsanleitung und Versionshistorie.

- Eigenständige Entwicklung, Tests und Veröffentlichungen für den WordPress-Connector.
- Native WordPress-Updates über versionierte GitHub-Release-Pakete und automatisch erzeugte Update-Metadaten.
- Die Status-API v1, die Connector-Kennungen und die gespeicherten Einstellungen bleiben kompatibel.

## 1.0.2 – 2026-12-05

- Unvollständige Update-Prüfstände erneut prüfen und Erweiterungen ohne Update-Auskunft in der Diagnose ausweisen.
- camera obscura als verlinkten Autor eintragen.

## 1.0.1 – 2026-12-05

- Eine erneute Update-Suche bei unvollständiger Hintergrundprüfung versuchen. Die Cache-Diagnose zählt die an CMSManager gemeldeten Ergebnisse.

## 1.0.0 – 2026-12-03

- Erste Veröffentlichung der lesenden Status-API v1 mit Update-Inventar und WordPress-Cache-Diagnose.
