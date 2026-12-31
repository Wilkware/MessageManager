# 📋 Meldungsmanager (Message Manager)

[![Home](https://img.shields.io/badge/Home-wilkware.de-0b1830.svg?style=flat-square)](https://wilkware.de/module/meldungsmanager/)
[![Version](https://img.shields.io/badge/Symcon-PHP--Modul-red.svg?style=flat-square)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Product](https://img.shields.io/badge/Symcon%20Version-9.1-blue.svg?style=flat-square)](https://www.symcon.de/produkt/)
[![Version](https://img.shields.io/badge/Modul%20Version-1.2-orange.svg?style=flat-square)](https://github.com/Wilkware/MessageManager)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg?style=flat-square)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Actions](https://img.shields.io/github/actions/workflow/status/wilkware/MessageManager/ci.yml?branch=main&label=CI&style=flat-square)](https://github.com/Wilkware/MessageManager/actions)

Sammelt Meldungen aus Skripten und Modulen und zeigt sie in einer Kachel der Visualisierung an.

![Meldungsmanager: Kachel dunkel und hell](imgs/message-manager.png)

## Inhaltsverzeichnis

1. [Funktionsumfang](#user-content-1-funktionsumfang)
2. [Voraussetzungen](#user-content-2-voraussetzungen)
3. [Installation](#user-content-3-installation)
4. [Einrichtung](#user-content-4-einrichtung)
5. [Statusvariablen](#user-content-5-statusvariablen)
6. [Darstellungen](#user-content-6-darstellungen)
7. [Visualisierung](#user-content-7-visualisierung)
8. [Befehlsreferenz](#user-content-8-befehlsreferenz)
9. [Versionshistorie](#user-content-9-versionshistorie)

### 1. Funktionsumfang

* Meldungen aus Skripten und Modulen in einer Liste sammeln, mit fünf festen Typen und Rangfolge: Fehler, Warnung, Ereignis, Aufgabe, Info
* Aktualisieren per Schlüssel statt doppelter Einträge, auf Wunsch mit Zähler (×5)
* Automatisches Löschen nach Ablaufzeit oder Höchstalter je Typ, gesteuert über einen einzigen Timer
* Eigene Kachel (HTML-SDK) mit Typ-Filter, Bestätigen samt „Rückgängig“ und kleiner Ansicht für 1×1-Kacheln
* „Neu seit dem letzten Blick“: Punkt an Meldungen, die auf diesem Gerät noch nicht angesehen wurden
* „Später“: Meldungen bis zu einer wählbaren Zeit zurückstellen, je Typ einstellbar
* Push-Nachricht an eine Kachel-Visualisierung, auf Wunsch wird sie zusammen mit der Meldung gelöscht
* Statusvariablen für Anzahl und wichtigsten Typ, z. B. als Auslöser für Leuchten oder Displays
* Meldungsnummern beginnen nie neu, gespeicherte Nummern treffen keine fremde Meldung
* Übernahme des bisherigen Meldungsskripts: Meldungen samt Nummern übernehmen, das Skript leitet danach als Brücke an das Modul weiter

### 2. Voraussetzungen

* Symcon ab Version 9.1
* Optional: Visu Toolkit (Visu Zentrale) zum Übernehmen der Farben

### 3. Installation

* Über den Modul Store das Modul _Meldungsmanager_ installieren.
* Alternativ über das Modul Control folgende URL hinzufügen.  
`https://github.com/Wilkware/MessageManager` oder `git://github.com/Wilkware/MessageManager.git`

### 4. Einrichtung

* Unter 'Instanz hinzufügen' ist das _Message Manager_-Modul unter dem Hersteller 'Wilkware' aufgeführt.
Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen)

__Konfigurationsseite__:

_Einstellungsbereich:_

> 📋 Meldungen ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Nach Wichtigkeit sortieren          | Reihenfolge Fehler, Warnung, Ereignis, Aufgabe, Info; innerhalb eines Typs gilt „Neueste zuerst“ (Standard: an)
Neueste zuerst                      | Neueste Meldung oben, sonst älteste oben (Standard: an)
Höchstalter je Typ                  | Tage seit der letzten Aktualisierung, nach denen eine Meldung automatisch gelöscht wird; 0 = nie (Standard: Info 7, Ereignis 3, sonst 0)
Maximale Anzahl Meldungen           | Ist die Liste voll, entfällt die älteste Meldung des unwichtigsten Typs – auch die neue selbst, wenn sie die unwichtigste ist (Standard: 200)

> 📢 Meldungsverwaltung ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Visualisierungs-Instanz             | Kachel-Visualisierung, an welche die Push-Nachrichten gesendet werden sollen; leer = keine Push-Nachrichten
Ton der Benachrichtigung            | Ton der Push-Nachricht (Standard: buzzer)
Benachrichtigung zusammen mit der Meldung löschen | Wird eine Meldung bestätigt, gelöscht, zurückgestellt oder läuft sie ab, verschwindet auch ihre Push-Nachricht (Standard: an)

> ✨ Visualisierung ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Visu Zentrale                       | Optional: Instanz der Visu Zentrale (Visu Toolkit); die Kachel übernimmt deren Farben für die Meldungstypen, „Alle“ und „Alles in Ordnung“ sowie die Kontrastschwelle, auch nach späteren Änderungen. Leer = eigene Standardfarben
Icons anzeigen                      | Icon je Meldung (Standard: an)
Typ-Filter anzeigen                 | Filter nach Typ in der Kopfzeile (Standard: an)
Neue Meldungen markieren            | Punkt an Meldungen, die auf diesem Gerät noch neu sind: Nein, bis zum Antippen (Meldung oder „neu“ in der Fußzeile) oder bis zum Verlassen der Kachel (Standard: bis zum Antippen)
„Später“ anbieten für               | Meldungen der angehakten Typen lassen sich zurückstellen (Standard: an, für Warnung und Aufgabe)
Uhr-Knopf                           | Je nach Breite (schmale Kachel: erst nach Antippen der Meldung), immer sichtbar oder erst nach Antippen der Meldung (Standard: je nach Breite)
Zeiten für „Später“                 | Höchstens 5 Zeilen, Reihenfolge = Reihenfolge der Knöpfe: Aktiv, Bezeichnung (höchstens 16 Zeichen), Wann (In … Minuten, Heute um, Morgen um, Montag um … Sonntag um), Minuten bzw. Uhrzeit

> ⚙️ Erweiterte Einstellungen ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Zählervariable je Typ anlegen       | Legt zusätzlich je Typ eine Variable mit der Anzahl an
Rückgängig anbieten                 | Nach dem Bestätigen „Rückgängig“ zeigen; die Meldung wird erst danach entfernt (Standard: aus)
Dauer                               | Wie lange „Rückgängig“ angeboten wird, 1 bis 5 Sekunden (Standard: 5)

_Aktionsbereich:_

> 🧪 Test ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Testmeldung senden                  | Legt eine Testmeldung des gewählten Typs an, auf Wunsch mit Push-Nachricht; erneutes Senden aktualisiert sie
Alle Meldungen löschen              | Löscht nach Rückfrage alle Meldungen (die Nummerierung läuft weiter)

> 🔁 Bisheriges Skript übernehmen ...

Name                                | Beschreibung
------------------------------------|--------------------------------------------
Skript                              | Das bisherige Meldungsskript (auch Kopien unter anderem Namen); erkannt wird es am Inhalt
Prüfen                              | Liest nur und zeigt das Ergebnis im Popup: Version, Anzahl Meldungen (ggf. wie viele davon schon abgelaufen sind), nächste Meldungsnummer, WebHook
Übernehmen                          | Nach Rückfrage: übernimmt die Meldungen samt Nummern und ersetzt den Skriptinhalt durch eine Brücke zu dieser Instanz
Aktualisieren                       | Erscheint statt „Übernehmen“, wenn das Skript eine ältere Brücke zu dieser Instanz enthält: ersetzt sie durch die aktuelle Fassung; Meldungen und Nummern bleiben unverändert
Testen                              | Legt über das Skript eine Testmeldung an und löscht sie wieder über ihre Nummer

Bei der Übernahme gilt:

* Alle Skripte und Module, die das bisherige Skript aufrufen (z. B. über die Eigenschaft „Meldungsskript“), laufen unverändert weiter. Die Skript-ID bleibt gleich, die Meldungsnummern zählen weiter.
* Abgelaufene Meldungen werden nicht übernommen. Vorhandene Meldungen der Instanz bleiben erhalten, bei gleicher Nummer gewinnt die vorhandene.
* Eigene Anpassungen am Skript gehen verloren; das Skript bei Bedarf vorher sichern. Einen Rückweg gibt es im Modul nicht.
* Alte Variablen, die Ereignisse „Remove Message #…“ und der WebHook bleiben unangetastet. Das Modul listet sie nach der Übernahme auf; nach einer Testphase lassen sie sich von Hand entfernen.
* Ein Skript gehört immer nur zu einer Instanz. Wer Skript und WebHook für verschiedene Zwecke kopiert hat, legt je Kopie eine eigene Instanz an.

### 5. Statusvariablen

Ident                | Name                 | Typ       | Beschreibung
-------------------- | -------------------- | --------- | ------------
Count                | Anzahl Meldungen     | Integer   | Anzahl der sichtbaren Meldungen (ohne zurückgestellte)
Status               | Wichtigster Typ      | Integer   | Typ der wichtigsten sichtbaren Meldung, -1 = keine
CountError           | Fehler               | Integer   | Anzahl Fehler (nur mit „Zählervariable je Typ anlegen“)
CountWarning         | Warnungen            | Integer   | Anzahl Warnungen (dto.)
CountEvent           | Ereignisse           | Integer   | Anzahl Ereignisse (dto.)
CountTask            | Aufgaben             | Integer   | Anzahl Aufgaben (dto.)
CountInfo            | Infos                | Integer   | Anzahl Infos (dto.)

### 6. Darstellungen

Variable             | Darstellung          | Werte
-------------------- | -------------------- | ------------
Anzahl Meldungen     | Wertanzeige          | 0 … n
Wichtigster Typ      | Wertanzeige          | -1 = Keine, 0 = Info, 1 = Fehler, 2 = Warnung, 3 = Aufgabe, 4 = Ereignis
Zähler je Typ        | Wertanzeige          | 0 … n

### 7. Visualisierung

Man kann sowohl das gesamte Modul (HTML-SDK Support) als auch nur die Statusvariablen direkt in der Visualisierung verlinken.  
Die Kachel zeigt die aktuellen Meldungen, sortiert nach den Einstellungen unter „Meldungen“:

* **Liste:** je Meldung Symbol, Text, Typ, Alter und ggf. Anzahl (×n), Ablaufzeit oder „auto“ für nicht quittierbare Meldungen.
* **Filterleiste:** Typen mit Anzahl; der gewählte Filter wird pro Gerät gemerkt.
* **Bestätigen (✓):** entfernt eine quittierbare Meldung; einige Sekunden lang lässt sich das rückgängig machen.
* **Doppelter Haken:** zur Meldung gehört eine Push-Nachricht, die beim Bestätigen mit gelöscht wird.
* **Neu (Punkt):** Meldungen, die seit dem letzten Blick dazugekommen sind; gemerkt wird das pro Gerät, nicht pro Person. Antippen einer Meldung entfernt ihren Punkt, „2 neu“ in der Fußzeile alle; die Meldungen bleiben. Je nach Einstellung verschwinden sie auch beim Verlassen der Kachel. Eine Aktualisierung per Schlüssel zählt nicht als neu.
* **Später (🕒):** für die unter „Visualisierung“ gewählten Typen – stellt die Meldung bis zur gewählten Zeit zurück. Ob der Uhr-Knopf immer, je nach Breite oder erst nach Antippen der Meldung erscheint, ist dort ebenfalls einstellbar.
* **Zurückgestellt:** die Fußzeile zeigt die Anzahl; dort lassen sich die Meldungen ansehen und vorzeitig zurückholen.
* **Symbol antippen:** öffnet das hinterlegte Ziel bzw. die auslösende Instanz; der Tooltip nennt die auslösende Instanz („Von: …“, nur mit Option `source`).
* **Kleine Kachel (1×1):** wichtigste Meldung, Anzahl (mit Punkt, wenn etwas neu ist; Antippen entfernt ihn) und Kurzübersicht je Typ; ohne Meldungen „Alles in Ordnung“.

Texte werden immer als reiner Text angezeigt; HTML-Auszeichnungen aus älteren Skripten werden entfernt.  
Die Farben der Typen sind fest (Fehler Rot, Warnung Gelb, Ereignis Orange, Aufgabe Blau, Info Grün). Mit einer gewählten Visu Zentrale gelten deren Rollenfarben; ist sie gelöscht, inaktiv oder liefert sie keine Farben, gelten wieder die Standardfarben. Das Visu Toolkit ist dafür keine Voraussetzung.

### 8. Befehlsreferenz

```php
int WWXMM_AddMessage(int $InstanzID, string $text, string $type, string $options);
```

Legt eine Meldung an oder aktualisiert die Meldung mit gleichem Schlüssel und liefert ihre Nummer, 0 bei Fehler (leerer Text, ungültige Optionen, Liste voll).  
`$type`: `error`, `warn`, `event`, `task` oder `info` (die Zahlen 0–4 gehen weiterhin), unbekannt = `info`.  
`$options`: JSON-Objekt, leer = Standardwerte:

Option      | Bedeutung
----------- | ---------
`key`       | Schlüssel; gibt es ihn schon, wird die Meldung aktualisiert (Nummer bleibt, keine zweite Push-Nachricht)
`expires`   | Unix-Zeit, zu der die Meldung automatisch gelöscht wird
`removable` | `true` = in der Kachel bestätigbar (✓)
`image`     | Icon (Font-Awesome-Name), Standard `message`
`open`      | Objekt, das ein Klick auf das Icon in der Visualisierung öffnet
`push`      | `true` = zusätzlich Push-Nachricht an die Kachel-Visualisierung
`source`    | Instanz-ID des Absenders; Meldungen gelöschter Instanzen werden entfernt
`count`     | `true` = bei Wiederholung hochzählen (nur mit `key`)
`notification` | ID einer selbst gesendeten Push-Nachricht (Rückgabewert von `VISU_PostNotificationEx`), die zusammen mit der Meldung gelöscht werden soll; `push` sendet dann beim Anlegen keine zweite. Gesendet an die im Modul gewählte Visualisierung

__Beispiel__:

```php
WWXMM_AddMessage(12345, '3 Batterien schwach', 'warn', json_encode([
    'key' => 'battery', 'image' => 'battery-low', 'removable' => true, 'open' => 37909, 'push' => true,
]));
```

__Beispiel__ mit eigener Push-Nachricht (Titel und Ton frei wählbar):

```php
$push = VISU_PostNotificationEx(23456, 'Postbote', '... war da!', 'envelopes-bulk', 'bell', 0);
WWXMM_AddMessage(12345, 'Der Postbote war da!', 'event', json_encode(['removable' => true, 'notification' => $push]));
```

```php
int WWXMM_RemoveMessages(int $InstanzID, string $filter);
int WWXMM_CountMessages(int $InstanzID, string $filter);
string WWXMM_ListMessages(int $InstanzID, string $filter);
```

Löschen, Zählen und Lesen mit einem gemeinsamen Filter (JSON-Objekt, alle Angaben müssen zutreffen):

Feld     | Wert                                  | Beispiel
-------- | ------------------------------------- | --------
`number` | Nummer oder Liste                     | `{"number":[123,124]}`
`key`    | Schlüssel (Text oder Zahl) oder Liste | `{"key":"battery"}`, `{"key":12345}`
`type`   | Typ oder Liste                        | `{"type":["info","event"]}`
`source` | Instanz-ID des Absenders              | `{"source":12345}`
`before` | Unix-Zeit, älter als                  | `{"type":"event","before":1797900000}`
`all`    | `true`, nur allein                    | `{"all":true}`

* `RemoveMessages` liefert die Anzahl gelöschter Meldungen; ein leerer Filter löscht nichts (dafür `all`).
* `CountMessages` und `ListMessages` zählen bzw. liefern bei leerem Filter alle Meldungen, auch zurückgestellte. `ListMessages` gibt ein JSON-Objekt Nummer → Meldung zurück.
* Ungültiges JSON oder ein unbekanntes Feld trifft keine Meldung und erzeugt einen Log-Eintrag.

__Beispiel__: `$vorhanden = WWXMM_CountMessages(12345, '{"key":"battery"}');`

__Bisherige Aufrufe über die Brücke__:

Nach der Übernahme versteht das Skript weiterhin die bisherigen Aufrufe, z. B.:

```php
$nummer = IPS_RunScriptWaitEx(ObjektID, ['action' => 'add', 'text' => 'Test', 'type' => 'task', 'removable' => true]);
IPS_RunScriptWaitEx(ObjektID, ['action' => 'remove', 'number' => $nummer]);
```

Aktionen: `add`, `remove` (`number`, `key` oder `type`), `clear`, `count` (optional `key` oder `type`), `status`, `render` sowie `removeType` und `removeAll` aus Skript-Versionen bis 7. Die Typ-Zahlen 0–4 gehen weiterhin.  
Die Option `notification` reicht die Brücke ab Version 9.1 weiter (Version steht im Kopf des Skripts); eine ältere Brücke lässt sich im Aktionsbereich unter „Bisheriges Skript übernehmen“ aktualisieren.

### 9. Versionshistorie

v1.2.20261231

* _NEU_: Push-Nachricht wird zusammen mit der Meldung gelöscht (abschaltbar), die Kachel zeigt dafür einen doppelten Haken
* _NEU_: Option `notification` für selbst gesendete Push-Nachrichten
* _NEU_: Ältere Brücken lassen sich im Aktionsbereich aktualisieren (Brücke jetzt Version 9.1)

v1.1.20261229

* _NEU_: Neue Meldungen werden pro Gerät mit einem Punkt markiert (einstellbar: Nein, bis zum Antippen, bis zum Verlassen der Kachel)
* _NEU_: Dauer für „Rückgängig“ ab 1 Sekunde einstellbar (bisher ab 2 Sekunden)
* _FIX_: Löschen, Zählen und Lesen akzeptieren den Schlüssel auch als Zahl

v1.0.20261222

* _NEU_: Initialversion

## Entwickler

Seit nunmehr über 10 Jahren fasziniert mich das Thema Haussteuerung. In den letzten Jahren betätige ich mich auch intensiv in der Symcon Community und steuere dort verschiedenste Skript und Module bei. Ihr findet mich dort unter dem Namen @pitti ;-)

[![GitHub](https://img.shields.io/badge/GitHub-@wilkware-181717.svg?style=for-the-badge&logo=github)](https://wilkware.github.io/)

## Spenden

Die Software ist für die nicht kommerzielle Nutzung kostenlos, über eine Spende bei Gefallen des Moduls würde ich mich freuen.

[![PayPal](https://img.shields.io/badge/PayPal-spenden-00457C.svg?style=for-the-badge&logo=paypal)](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=8816166)

## Lizenz

Namensnennung - Nicht-kommerziell - Weitergabe unter gleichen Bedingungen 4.0 International

[![Licence](https://img.shields.io/badge/License-CC_BY--NC--SA_4.0-EF9421.svg?style=for-the-badge&logo=creativecommons)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
