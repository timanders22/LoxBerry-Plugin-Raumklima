# LoxBerry-Plugin Raumklima

Taupunkt, absolute Feuchte, Schimmelrisiko und eine Lüftungsempfehlung **mit
Uhrzeit** — für beliebig viele Räume und beliebige Sensor-Hardware.

Version 0.11.50 · benötigt LoxBerry ab 3.0.0 · reines PHP (7.4 und 8.x)

---

## Neu in 0.11.50

- **Ansagen und SignalBot:** Steht dieselbe Meldung mehrfach in der Warteliste, geht sie nur einmal hinaus. Was während einer laufenden Ansage dazukommt, geht gleich danach hinaus und bleibt nicht liegen. Tritt dieselbe Störung nach einer Entwarnung bald wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Wer die Ansage ausschaltet, während eine Meldung noch auf das Ende der Sperre wartet, bekommt sie über SignalBot, sofern das eingeschaltet ist. Ist der MQTT-Broker gerade nicht erreichbar, geht die Meldung an SignalBot hinaus, sobald er wieder da ist; bisher ging sie verloren.
- **Behoben – Speicherkarte voll:** Lässt sich im Datenordner nichts speichern, kommen die Ansagen und Meldungen „Lüften empfohlen“ und „Schimmelgefahr“ trotzdem, jede genau einmal. Bisher blieben sie dann ganz aus.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **Raum auf einem anderen Platz:** Rückt ein Raum in der Liste auf oder tauscht er den Platz, geht seine Meldung mit und kommt nicht noch einmal. Steht auf einem Platz ein anderer Raum mit eigenem Fühler, wird auch dessen Schimmelgefahr gemeldet; bisher blieb sie aus, wenn der frühere Raum schon gemeldet war.

## Neu in 0.11.49

- **Neu – Zustand im Healthcheck des LoxBerry:** Das Plugin meldet dem LoxBerry selbst, ob es arbeitet. Geprüft wird: ob der Lauf im Hintergrund arbeitet, wie alt die letzten Werte sind, welche Räume keine Werte mehr liefern, ob Außenwerte da sind und ob in den Einstellungen etwas fehlt. Zu sehen ist das in LoxBerry unter *Healthcheck*.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Sind die gespeicherten Einstellungen beschädigt, holt das Plugin sie jetzt aus der Zweitschrift zurück; bisher galten bis zum Eingreifen die Vorgabewerte. Dasselbe gilt für die Zugangsdaten der Sensorquelle, wenn sie nach einem misslungenen Update fehlen.
- Werden die Zugangsdaten gelöscht, verschwindet auch eine Zweitschrift, die ein misslungenes Update hinterlassen hat.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 0.11.48

- **Berichtigt – ungültige Angaben zur Sprachausgabe:** Steht in der Konfigurationsdatei ein ungültiger Wert (etwa der Port 0 nach einer Bearbeitung von Hand), gilt die Ansage als ausgeschaltet. Bisher arbeitete das Plugin mit dem ungültigen Wert weiter. Der gelbe Kasten über den Reitern nennt das Feld und den Stand, der wirklich gilt.
- **Berichtigt – Entfernen eines anderen Plugins:** LoxBerry ruft beim Entfernen eines Plugins auch die Entfernungsskripte der Plugins auf, deren Name gleich beginnt. Dieses Plugin prüft jetzt, ob es selbst gemeint ist, und tut sonst nichts.
- Das Entfernungsskript erkennt das LoxBerry-Verzeichnis nur noch an, wenn darin `config/system/general.json` liegt.
- **Zertifikat des Miniservers:** Bei einer verschlüsselten Verbindung prüft das Plugin das Zertifikat des Miniservers weiterhin immer, jetzt mit demselben Modul wie die übrigen Plugins. Der Reiter *Test* zeigt das Ergebnis und bis wann das Zertifikat gilt. Antwortet der Miniserver gar nicht, steht das jetzt so da; bisher hieß es auch dann, der Name des Zertifikats lasse sich nicht bestimmen.
- Eingaben, die nur aus Ziffern bestehen dürfen, werden ohne die PHP-Erweiterung `ctype` geprüft.
- **Neu – Reiter „Schaubild“:** Er zeigt die wichtigsten Werte als Bild, hell und dunkel und auch auf dem Telefon. Lässt sich dort etwas schalten, ist das ab Werk aus; bis dahin zeigt ein Probelauf, was gesendet würde. Darunter stehen die letzten 20 Befehle mit Quelle und Ergebnis.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.
- **Berichtigt:** Im Reiter *Test* war die Zeile zum Schutzmerkmal der Formulare rot, obwohl jedes Formular eines trägt. Gezählt wird jetzt je Formular statt über die ganze Seite.

## Neu in 0.11.47

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.
- In der Oberfläche fehlte an einzelnen Stellen das Leerzeichen zwischen zwei Angaben, weil PHP den Zeilenumbruch hinter `?>` verschluckt (etwa „Zustandaus“ statt „Zustand aus“); berichtigt.

## Neu in 0.11.45

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Gespeicherte Einstellungen, die beim Laden nicht gelten (Entscheidung des Hausherrn 23./24.11.2026, Regeln/05 „Lade-Beanstandungen“):** Trägt die Konfigurationsdatei einen ungültigen Wert, arbeitet das Plugin weiter mit einem gültigen, sagt es aber jetzt. Ein gelber Kasten über den Reitern nennt jetzt jedes Feld mit gespeichertem und verwendetem Wert, die Selbstprüfung im Reiter *Test* zeigt die Zeile „Gelten die gespeicherten Einstellungen beim Laden so, wie sie gespeichert sind?“ rot, und das Protokoll nennt die Namen einmal je Änderung. Bis 0.11.44 geschah das still und wurde beim Vervollständigen in die Datei geschrieben – etwa ein Takt unter der Untergrenze oder ein MQTT-Thema mit unzulässigen Zeichen –, und ein Aktionstoken falscher Form wurde geleert. Ein vorhandenes Aktionstoken bleibt jetzt, wie es ist (gemeldet, wenn seine Form nicht stimmt). Das Vervollständigen trägt nur noch fehlende Einstellungen nach und lässt die gespeicherten Werte stehen. Speichern behält bei einem genannten Feld, das Sie nicht ändern, den gespeicherten Wert, und die angezeigten Werte übernimmt nur der Knopf „Angezeigte Werte übernehmen“ mit gesetztem Haken. Token und Zugangsdaten erscheinen in keiner Meldung mit ihrem Wert, das Protokoll nennt keinen Wert. Gemeinsames Sicherungsmodul 1.3.0.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.

## Neu in 0.11.44

- **Berichtigt – reservierter Name `datum_text`:** Als Name eines Außenfühlers unter `haus/wetter/` wird `datum_text` jetzt wie `datum` oder `heute` abgewiesen (Formular beanstandet). Weatherdata sendet seit 0.9.13 das Thema `haus/wetter/datum_text`; der Name fehlte in der Liste der reservierten Namen (Regeln/07).

- **Berichtigt – ungültige gespeicherte Namen unter `haus/` werden nicht mehr still geleert:** Erfüllte ein gespeicherter Name unter `haus/klima` (je Raum), der Raum der Fensterbilanz oder der Name unter `haus/wetter` die Namensregel nicht – etwa `datum_text` nach dem Update auf diese Fassung –, leerte das Plugin ihn bisher beim Laden ohne Meldung, und das nächste Speichern schrieb das Leere in die Konfiguration. Jetzt bleibt er gespeichert, unter ihm wird nichts gelesen, das Feld im Reiter *Einstellungen* ist rot umrandet und über der Tabelle mit Raum, Feld und Wert genannt, und die neue Zeile „Erfüllen die gespeicherten Namen unter haus/ die Namensregel?“ im Reiter *Test* meldet ihn rot. Speichern weist ihn wie bisher ab, bis er berichtigt oder geleert ist. Eine Sicherung aus diesem Zustand trägt den Vermerk `_warnung` und würde beim Zurückspielen abgewiesen, wie bei jedem anderen ungültigen Wert.

## Neu in 0.11.43

- **Neu – Gültigkeitsfrist des Anbieters (`haus/klima/<name>/frist`):** Ein Raum mit der Quelle `haus/klima` übernimmt einen Wert bisher nur, solange `zeit` jünger als eine Stunde ist. Nennt der Anbieter unter `haus/klima/<name>/frist` eine eigene Frist in Sekunden, gilt jetzt diese – aber nur eine ganze Zahl von 3600 bis 43200; fehlt sie, ist sie leer oder liegt sie außerhalb, bleibt es bei einer Stunde. Anlass: Die Shelly H&T Gen3 melden alle zwei Stunden (gemessen 22.11.2026, größter Abstand 241 Minuten); die Shelly-Weiche nennt deshalb 16200 Sekunden (4 h 30 min). Ohne einen Anbieter, der `frist` sendet, ändert sich nichts. Die Frist wird in derselben Sitzung gelesen; ist die Grenze von 50 Themen erreicht, fällt sie vor den Sonnenwerten und CO₂ weg, und es gilt wieder eine Stunde.

## Neu in 0.11.42

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).

## Neu in 0.11.41

- **Geändert – Raumnamen unter `haus/raumklima/raum/` nach der gemeinsamen Namensregel (Entscheidung des Hausherrn 22.11.2026):** Der Name entsteht jetzt wie in allen Plugins: klein, Umlaute ausgeschrieben, jede Folge anderer Zeichen außer a–z, 0–9, `_` und `-` wird ein einziges `_`, ein `_` am Anfang und am Ende fällt weg, höchstens 40 Zeichen. Bisher wurde jedes Zeichen einzeln ersetzt. **Ein Raumname mit mehreren Leer- oder Sonderzeichen hintereinander oder mit solchen Zeichen am Anfang oder Ende ändert sich deshalb** (Beispiel: „Küche  2“ war `kueche__2`, ist jetzt `kueche_2`); zwei Räume, die jetzt denselben Namen ergeben, gehen wie bisher beide nicht hinaus und werden gemeldet. Nach dem Update leert das Plugin einmal die zurückbehaltenen Raumthemen unter dem alten Namen. Wer den Namen in einem anderen Plugin oder in Loxone eingetragen hat, trägt den neuen ein. Gemessen auf dem Arbeitsrechner (PHP 7.4 und 8.4); am Gerät nicht gemessen.

## Neu in 0.11.40

- **Geändert – die Ansage nennt den Raum:** „Raumklima: im Raum … wird Lüften empfohlen.“ bzw. „… besteht Schimmelgefahr an der kältesten Stelle.“, bei mehreren Räumen „in den Räumen A, B und C …“. Bis 0.11.39 nannte der Satz den Raum nur, wenn mehr als ein Raum eingerichtet war; mit einem einzigen Raum klang „Raumklima: Lüften wird empfohlen.“ aus jedem Lautsprecher, und wer gerade in einem anderen Raum stand, bezog es auf diesen. Gemessen auf dem Arbeitsrechner (PHP 7.4 und 8.4); am Gerät nicht gesprochen.
- **Neu – Hinweis bei einem Raum, der unbeheizt wirkt:** Liegt die letzte Messung eines eingerichteten Raums unter 15 °C (etwa ein Fühler draußen, im Keller oder in einer Wetterstation), sagen der Reiter *Einstellungen* unter „Wann ansagen“ und die Prüfzeile der Sprachausgabe im Reiter *Test*, dass die Ansagen an allen Ausgabezielen klingen, nicht in diesem Raum. Es wird nur gemeldet; an den Ansagen ändert sich nichts.
- **Behoben – Einrichtungs-Assistent:** Der Knopf „Übernehmen“ und die Übernahme hingen an der ersten Probe überhaupt. Scheiterte die Probe der ersten Bausteinart, ließ sich auch ein Raum einer zweiten, funktionierenden Bausteinart nicht übernehmen. Jetzt genügt ein Raum, dessen beide Proben gelungen sind; eingetragen werden wie bisher nur solche Räume.
- **Behoben – Reiter Test, „Sicherung prüfen“:** Der Test endete seit 0.11.36 mit einem Fehler der Seite, weil er Funktionen rief, die das gemeinsame Sicherungsmodul abgelöst hat. Er prüft jetzt über dasselbe Modul wie die beiden Knöpfe und misst am Ende, dass die Konfiguration unverändert ist.
- **Behoben – Prüfzeile der Sprachausgabe:** Sie nennt die Nachtruhe aus „Wann gesprochen wird“, nach der wirklich gesprochen wird, statt der alten Felder der Ruhezeit aus 0.11.22.
- **Berichtigt – „ab Werk an“:** Die Sprachausgabe ist seit 0.11.23 ab Werk an (Loxone Music Server, solange die Ausgabeart nie gespeichert wurde). Die Hilfe unter „Wann ansagen“ und der Hinweis im Reiter *Einbindung in Loxone* sagten noch „ab Werk aus“.
- **Geändert – Protokoll leeren:** wie in den anderen Plugins nur mit dem Haken „Ja, das Protokoll leeren“.
- **Geändert – Projektdatei auswerten:** Vor dem Lesen wird geprüft, ob der Arbeitsspeicher reicht (belegter Speicher plus das Doppelte der Datei, dieselbe Rechnung wie in Fensterbilanz) – jetzt auch beim Hochladen, wo bisher gar nicht geprüft wurde. Reicht er nicht, wird die Datei nicht gelesen, und die Meldung nennt den Bedarf.
- **Geändert – gleichzeitiges Speichern:** Speichern, neues Wortzeichen, Übernahme aus dem Assistenten und aus der Projektdatei, Zurückspielen einer Sicherung, das Ergänzen fehlender Einstellungen und die Übernahme des Sprechtokens lesen und schreiben die Konfiguration jetzt unter einer gemeinsamen Sperre. Zwei gleichzeitige Vorgänge können sich damit keine Änderung mehr gegenseitig überschreiben.
- **Geändert – Installation und Deinstallation:** `postinstall.sh`, `postupgrade.sh` und `uninstall` lehnen einen unbrauchbaren Ordnernamen (leer, `.`, `..`, mit `/`, bei der Deinstallation auch `system`) ab, bevor sie etwas anlegen oder löschen – wie `preupgrade.sh` schon bisher.
- **Geändert – Sprachdateien:** Der Ordner der Sprachdateien kommt aus derselben Stelle wie alle übrigen Pfade des Plugins.
- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.
- **Neu – Ansage je Raum:** In der neuen Tabelle *Haus-Themen und Ansage je Raum* (Reiter *Einstellungen*) trägt jeder Raum den Haken „Ansage für diesen Raum“. Ohne ihn nennt keine Ansage den Raum, etwa einen Fühler draußen oder in einer Wetterstation. Ab Werk an – bestehende Räume sagen weiter an wie bisher. Eine ältere Sicherung ohne das Feld spielt den Haken als „an“ zurück.
- **Neu – Raumwerte aus `haus/klima`:** Je Raum lässt sich als Quelle statt einer Adresse `haus/klima/<name>/` wählen, das ein anderes Plugin liefert (heute Zigbee2MqttNG ab 4.2.5). Gelesen werden `temperatur`, `feuchte`, bei eingetragener CO₂-Grenze `co2`, dazu `zeit` und `anbieter`; der Abruf alle fünf Minuten liest sie vor dem Rechnen in einer kurzen Sitzung am Broker (genaue Themen, höchstens 50, bis zu 65 s, bis der Zähler `haus/klima/zaehler/<anbieter>` jedes Anbieters einmal live kam). Ein Wert zählt nur, wenn sich dieser Zähler binnen 120 s geändert hat und `zeit` jünger als eine Stunde ist; sonst steht der Raum ohne Werte da, nie mit alten. Ab Werk liest jeder Raum wie bisher über seine Adresse.
- **Neu – Außenwerte aus `haus/wetter`:** Quelle der Außenluft „haus/wetter“ mit einem Namen: Temperatur und Feuchte kommen aus `haus/wetter/<name>/temperatur` und `feuchte`, Regen, Wind und Vorhersage weiter von Open-Meteo. Schweigt die Quelle, gilt der Augenblickswert von Open-Meteo, und die Meldung sagt es. Ab Werk unverändert Open-Meteo.
- **Neu – `haus/raumklima` für andere Plugins** (Reiter *MQTT*, ab Werk aus, wirkt nur mit MQTT): je Raum `haus/raumklima/raum/<name>/lueften`, `schimmel`, `ampel` (-1 ohne Aussage), `taupunkt` (°C, -999 ohne Aussage), `absolut` (g/m³, -1 ohne Aussage), `grund` (Kennung, `-` ohne); dazu `haus/raumklima/raeume`, `lueften_anzahl`, `schimmel_anzahl`, `kuehlfrei` (1/0/-1), `takt`, `anbieter`, `zeit` – alle retained – und `haus/raumklima/zaehler` (0…999, je Abruf, nie retained). `<name>` ist der Raumname nach der Namensregel der Haus-Themen; zwei Räume mit demselben Namen gehen beide nicht hinaus. Gesendet wird über eine kurze Sitzung direkt am Broker, nicht über das Gateway; Ausschalten, ein entfernter oder umbenannter Raum und die Deinstallation räumen die Themen mit Rücklesen ab. Ein Abnehmer verwendet die Werte nur, solange sich `zaehler` binnen zwei Takten plus einer Minute ändert.
- **Neu – Sonnenlast der Fensterbilanz** (ab Werk aus): Je Raum lässt sich der Raum der Fensterbilanz eintragen; mit dem Haken „Sonnenlast der Fensterbilanz je Raum anzeigen“ steht neben der Empfehlung, mit wie viel Watt die Sonne den Raum gerade heizt und was in 30 Minuten zu erwarten ist (`haus/sonne/raum/<raum>/watt_rein`, `watt30`, `wh_heute` aus Beschattung/Fensterbilanz ab 0.12.37, gültig solange `haus/sonne/ts` jünger als 15 Minuten ist). Ein Hinweis – Lüften und Kühlen werden nicht anders gerechnet.
- Der Reiter *Test* trägt je eine Zeile für `haus/klima`, `haus/wetter`, `haus/raumklima` (am Broker nachgelesen) und die Sonnenlast; die Zeile der Sprachausgabe nennt die Räume ohne Ansage.

## Neu in 0.11.39

- **Geändert – Takt ruht während des Updates schon in der Schale:** Der Takt alle fünf Minuten endet bei laufender Aktualisierung jetzt, bevor ein Programm startet. Bis 0.11.38 hielt erst das aufgerufene Skript an; Daten gingen dabei nicht verloren. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 0.11.38

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 0.11.37

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 0.11.36 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 0.11.36 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 0.11.36

- **Verhalten geändert – Einstellungen zurückspielen:** Die Knöpfe „Einstellungen sichern“ und „Einstellungen zurückspielen“ arbeiten jetzt mit demselben Sicherungsmodul wie die übrigen Plugins dieser Reihe.
  - Das Kennzeichen `_plugin` = `raumklima`, das seit 0.11.0 im Kopf jeder Sicherung steht, wird jetzt gelesen: Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden als Ganzes abgewiesen. Bis 0.11.35 wurde eine solche Datei gelesen wie eine eigene. Jede Sicherung aus 0.11.0 bis 0.11.35 trägt das Kennzeichen und wird weiter angenommen.
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei, in einem Raum, in der Sprachausgabe und in den Zugangsdaten. Die übrigen Einstellungen werden zurückgespielt. Bisher wies ein unbekannter Name die ganze Datei ab.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Das gilt auch für den Standort (Breite, Länge), die gemeinsame Adresse, die Felder der Sprachausgabe und die Zugangsdaten der Sensorquelle. Bisher löschte etwa ein leerer Standort in der Sicherung den eingetragenen. Die Felder eines Raums sind davon ausgenommen und werden übernommen, wie sie in der Datei stehen.
  - Fehlt einer Sicherung eine Einstellung, die ihre Fassung noch nicht kannte, behält diese ihren geltenden Wert, und die Meldung nennt sie. Neu gilt das auch für die Regeln „Wann gesprochen wird“ (in Sicherungen bis 0.11.28 nicht enthalten); bis 0.11.35 galten sie danach ab Werk. Die Sprachausgabe behielt ihren geltenden Stand schon bisher, jetzt nennt die Meldung die einzelnen Felder. Eine Sicherung aus 0.11.0 (ohne die Wahl des Miniservers für den Einrichtungs-Assistenten) wird jetzt angenommen; bis 0.11.35 wurde sie wegen dieser fehlenden Einstellung abgewiesen.
  - Ein leeres Aktionstoken in der Sicherung lässt das geltende stehen wie bisher; die Meldung nennt es jetzt im allgemeinen Satz „In der Sicherung leer, der bisherige Wert bleibt“.
  - Die gelbe Warnung am Knopf „Einstellungen sichern“ nennt nur noch die Namen der Einstellungen, die das Zurückspielen abwiese, ohne Grund.
- Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, alle Beanstandungen werden genannt. Das Aktionstoken steht immer in der Datei, die Zugangsdaten der Sensorquelle nur mit dem Haken beim Sichern, die Sprechtoken nie. Die Zugangsdaten gehen beim Zurückspielen nach `geheim.json`, nicht in die Konfiguration. Die Zweitschrift zieht mit, und danach werden die Werte sofort neu geholt; die Meldung sagt, wie der Abruf ausging.
- **Verhalten geändert – Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem gemeinsamen Sicherungsmodul und sind in allen Plugins dieser Reihe gleich.
- Am Gerät nicht gemessen; geprüft mit einem Prüfstand unter PHP 7.4 und 8.4 auf dem Arbeitsrechner, der über einen Webserver die echten Knöpfe drückt.

## Neu in 0.11.35

- **Fühler aus der Projektdatei (Issue #1):** Im Reiter *Einstellungen* steht unter dem Assistenten ein zweiter Weg, „Fühler aus der Projektdatei (Intelligente Raumregelung)“. Das Plugin liest die Loxone-Projektdatei (`.Loxone`) und löst je Intelligenter Raumregelung auf, welcher Baustein an den Eingängen für Raumtemperatur und Luftfeuchtigkeit hängt (in der Datei `Temp` und `InHumid`), auch über einen Verweis hinweg. Ist es ein virtueller Eingang, schlägt es dessen **Namen** als Lesequelle vor (`jdev/sps/io/<Name>/all`, Pfad `LL.value`) und den Raum der Raumregelung als Raum — gleich, ob der Eingang selbst einem Raum zugeordnet oder in der Visualisierung verwendet ist. Damit lassen sich etwa Homematic-Fühler übernehmen, die über ccu-jack und das MQTT-Gateway nur an der Raumregelung hängen und deshalb in der Strukturdatei des Miniservers fehlen.
- Jeder vorgeschlagene Name wird vorher am Miniserver abgelesen und beim Übernehmen noch einmal. Das Auswerten schreibt keine Einstellung; übernommen wird erst mit dem zweiten Knopf, nur in freie Zeilen und nur für Räume, die noch nicht in der Tabelle stehen. Nicht vorgeschlagen werden: ein Eingang ohne Namen, ein Name, den ein anderer Baustein auch trägt (Verweise zählen nicht mit, sie tragen den Namen ihres Ziels), mehrere Quellen an einem Eingang, ein Raum mit mehreren Raumregelungen und eine Raumregelung ohne Raum. Ein 1-Wire- oder anderer Fühler, der kein virtueller Eingang ist, wird genannt, aber nicht vorgeschlagen; er steht in der Regel in der Strukturdatei, und die bisherige Suche findet ihn.
- Darunter steht die Liste aller virtuellen Eingänge der Datei mit dem Weg, einen davon von Hand einzutragen.
- **Woher die Datei kommt:** Das Plugin holt die Projektdatei nicht vom Miniserver. Sie wird auf den LoxBerry gelegt (Windows-Freigabe, WinSCP oder scp; die Seite nennt den Ordner und listet, was sie findet) oder hochgeladen. Das Hochladen scheitert bei einer großen Datei an den Grenzen von PHP (auf einem LoxBerry gemessen: 2 MB je Datei, 8 MB je Absendung); die Seite nennt die geltenden Grenzen vor dem Formular.
- Für bestehende Anlagen ändert sich nichts: keine neue Einstellung, kein neuer Vorgabewert; der Weg wird nur benutzt, wenn man ihn aufruft.

## Neu in 0.11.34

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 0.11.33

- **HTTPS zum Miniserver:** Ist in den LoxBerry-Einstellungen „HTTPS bevorzugen“ eingeschaltet, scheiterte bisher jede Verbindung zum Miniserver – etwa „Räume vom Miniserver holen“ –, weil das Zertifikat des Miniservers nicht auf seine IP-Adresse lautet, sondern auf `*.<Seriennummer>.dyndns.loxonecloud.com` (gemessen: curl-Fehler 60). Das Plugin liest diesen Namen jetzt aus dem Zertifikat (ohne Zugangsdaten), legt ihn fest auf die IP-Adresse aus den LoxBerry-Einstellungen und prüft das Zertifikat vollständig gegen ihn – ohne Abfrage im Internet. Lässt sich der Name nicht bestimmen, verbindet das Plugin nicht ungeprüft, sondern meldet es. Alle anderen Quellen (Shelly, Ecowitt …) werden wie bisher gegen ihren eigenen Namen geprüft.

## Neu in 0.11.32

- Intelligente Raumregelung (Issue #1): Die Suche „Räume vom Miniserver holen“ schlägt eine Intelligente Raumregelung nicht mehr als Temperaturquelle vor, auch wenn ihr Name „Temperatur“ enthält. Der Miniserver liefert für sie über HTTP nicht die Raumtemperatur, sondern den Wert ihres Ausgangs H (gemessen: 0.000 bei 18 von 18 Raumregelungen); eingetragen worden wäre also 0 °C. Ist-Temperatur und Ist-Feuchte einer Raumregelung gibt der Miniserver über HTTP gar nicht heraus — gemessen am 10.11.2026: die Zustände `tempActual` und `humidityActual` antworten mit Code 404, und die Ausgänge der Raumregelung führen sie nicht.
- Stehen Raumregelungen in Räumen ohne vollständigen Vorschlag, nennt die Suche ihre Zahl und den Weg, den Fühler von Hand einzutragen. Ein virtueller Eingang lässt sich über seinen Namen lesen, auch wenn er nicht in der Visualisierung steht: unter „eigene Adresse“ `http://<Miniserver>/jdev/sps/io/<Name des Eingangs>/all`, unter „Pfad zur Temperatur“ `LL.value`; für die Feuchte ebenso unter „Adresse Feuchte“ und „Pfad zur Feuchte“. Bei Homematic über ccu-jack und das MQTT-Gateway heißen die Eingänge etwa `ccu_device_status_<Gerät>_1_ACTUAL_TEMPERATURE_v` und `ccu_device_status_<Gerät>_1_HUMIDITY_v`.
- Bestehende Zuordnungen, Schlüssel und MQTT-Themen bleiben unverändert; die Suche schreibt weiterhin erst auf „Vorschlag übernehmen“.

## Neu in 0.11.31

- Miniserver-Passwort mit Sonderzeichen: Das Plugin meldet sich jetzt mit dem Klartext aus `Admin_raw`/`Pass_raw` der LoxBerry-Einstellungen an. Bisher nahm es die für Adressen kodierte Form (aus `!` wurde `%21`), und der Miniserver antwortete mit HTTP 401. Fehlen die Klartextfelder, wird die kodierte Form zurückgewandelt.

## Neu in 0.11.30

- Sprachausgabe: Wer den Haken „Nachtruhe einhalten“ abhakt und dabei eine Beanstandung auslöst, sieht ihn danach abgehakt. Bisher erschien er wieder angehakt. Gespeichert wurde in beiden Fällen nichts.

## Neu in 0.11.29

- „Einstellungen sichern“ nimmt jetzt auch die Regeln der Sprachausgabe „Wann gesprochen wird“ mit. Bis 0.11.28 fehlten sie in der Sicherung; nach dem Zurückspielen galten sie ab Werk. Eine Sicherung aus einer früheren Fassung wird weiter angenommen.
- Beim Zurückspielen einer Sicherung bleiben übernommene Sprechtoken übernommen.
- Eine Sicherung mit ungültigen Regeln der Sprachausgabe wird abgewiesen und gemeldet. Bis 0.11.28 wurde sie angenommen, und die ungültigen Regeln fielen still weg.

## Neu in 0.11.28

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 0.11.27

- Außenwerte von Open-Meteo: Unter dem Feld „Breitengrad“ steht ein Link zu einer Karte (mapatlas.eu). Dort die Adresse eingeben und die Zahlen unter „Dezimalgrad“ kopieren. Beide Zahlen dürfen auch zusammen ins Feld „Breitengrad“ kopiert werden („50.123, 8.456“, getrennt durch Komma, Semikolon, Schrägstrich oder Leerzeichen, Dezimalpunkt); das Plugin teilt sie beim Speichern auf, wenn das Feld Längengrad leer ist oder schon die zweite Zahl trägt. Eine einzelne Zahl mit Komma („51,3“) wird nicht aufgeteilt.

## Neu in 0.11.26

- **Kältegrenzen auch für Kühlen und Dusche.** Kühlen empfiehlt das Plugin nicht mehr unter „Nicht lüften unter“ (ab Werk −5 °C) und nicht im Heizfall (Außenmittel der letzten Tage unter der Heizgrenze, nur mit eingeschaltetem Verlauf bekannt); das gilt auch für die beste Kühlstunde. Ein Feuchtestoß löst unter der CO₂-Grenze (ab Werk −15 °C) kein Lüften mehr aus, der Merker `dusche` meldet ihn weiter. Die Zwangslüftung bleibt ohne Kältegrenze.
- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Formular:** Tafel- und HomePod-Felder gehören jetzt zu den Feldern, die eine Beanstandung im Formular mitführt und markiert. Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.
- **Reiter Test:** Ein Klick auf den Reiter lädt die Seite und zeigt die Prüfzeilen. Bisher stand dort nur der Hinweissatz.
- **Baustein-Liste:** Die Meldung „Fühler steht“ geht erst nach 24 Stunden an die Störung (neuer Baustein Einschaltverzögerung). Wer die Liste schon gebaut hat, setzt ihn zwischen den Eingang `raumklima_raum1_steht` und das letzte ODER der Störungskette.
- **Dusch-Erkennung:** Die Empfehlung endet, wenn die Feuchte wieder auf dem Wert vor dem Sprung ist, nicht schon nach 30 Minuten; höchstens drei Stunden nach dem Sprung.

## Neu in 0.11.25

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 0.11.24

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Berichtigt:** Auf einem englischen LoxBerry steht in den Testzeilen nicht mehr das deutsche „keine Antwort“.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 0.11.23

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Lüften empfohlen und Schimmelgefahr, je Raum beim Eintritt, jeder Anlass mit eigenem Haken. Ihre bisherige Ruhezeit gilt weiter.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage im Reiter *Test* spricht immer.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.
* **Berichtigt:** Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist.


## Neu in 0.11.22

Pflegefassung der Nachtwelle (29.10.2026) ohne Änderung an Rechnung, Werten oder Themen; neu sind mehrere Lautsprecher
gleichzeitig für die Ansagen:

* **Gemeinsame Sprachausgabe 1.2.1** (bisher 1.1.2), dazu die Ausgabearten **Sonos4Lox** und **SonoX** (ab Werk nicht
  gewählt, ungemessen – kein Sonos im Haus). Das Formular zeigt Zone bzw. Raum, Lautstärke und (SonoX) Sprache; der
  Reiter Test prüft Installation und Zone bzw. Raum. **SonoX schickt den Ansagetext an Google** und antwortet erst nach
  der Wiedergabe (bis 30 s).
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 10 s, mit Sonos 30 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  0.11.21. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 0.11.21 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
* **Reiter Test:** *Testansage* spricht wie bisher an alle Ziele; die Knöpfe *Testansage an Ziel n* darunter sprechen
  den Testsatz nur an diesem Ziel.
* **Reiter Test, neue Zeile „Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?“** Unter MQTT-Gateway V2
  liest das Plugin `config/system/subscriptions.json` und nennt jeden Datenpunkt der Hakenliste (Reiter *Einbindung in
  Loxone*), der dort nicht angehakt ist, und jeden, bei dem „Noncached“ nicht stimmt. Unter Gateway V1 und bei
  ausgeschalteter MQTT-Veröffentlichung heißt die Zeile „trifft nicht zu“.
* **Noncached:** Die Hakenliste hat eine Spalte *Noncached*. Nötig ist es nur für `status/ok` (Gateway V2 unterdrückt
  einen gleichen Wert; ohne den Haken fehlte es nach einem Neustart des Miniservers). Bis 0.11.21 stand dort „kein
  Thema braucht Noncached“.

## Neu in 0.11.21

Einbindung in Loxone über MQTT (Gruppe 3 der MQTT-Umstellung). MQTT ist jetzt der Weg des Musterprojekts;
der Virtuelle HTTP-Eingang bleibt für bestehende Anlagen.

* **Lebenszeichen in Hausform:** `status/ok`, `status/ts` und `status/zaehler` gehen in jedem Lauf hinaus, nie
  retained. Die alten Themen `ok`, `ts`, `lauf_ts` und `zaehler` bleiben unverändert.
* **Fehlende Werte:** Was das Plugin nicht rechnen kann, kommt über MQTT und in der HTTP-Antwortzeile nicht mehr
  als „nichts“ bzw. „-“, sondern als **-1** (Größen ohne Vorzeichen: rF, absolute Feuchte, Wandfeuchte, CO₂,
  erwarteter CO₂-Anstieg, Luftwechsel, Rückwärmzahl, Wäsche-Restzeit, Außenfeuchte, absolute Außenfeuchte) bzw.
  **-999** (Temperaturen, Taupunkte, Abstände und Trends: T, Taupunkt, Wandtemperatur, Abstand zum Taupunkt,
  Kühlvorlauf, Enthalpie, Feuchtegewinn, Kühlgewinn, Feuchtetrend, Wasseraustrag, Zuluft, Fortluft,
  CO₂-Anstieg, Außentemperatur, Taupunkt außen, Außenmittel). Bisher behielt der Eingang in Loxone den letzten
  Wert. Die Untergrenzen der HTTP-Vorlage sind dafür auf -1 bzw. -999 gesetzt – **wer den HTTP-Weg nutzt, liest
  die Vorlage neu ein.**
* **Reiter „Einbindung in Loxone“:** Schritt 1 MQTT einschalten, Schritt 2 das MQTT-Gateway (V1: Abo, V2:
  Hakenliste mit 24 + 52 Datenpunkten je Raum), Schritt 3 Virtuelle Eingänge mit einer **Namenstabelle**
  (Name wie das Gateway ihn vergibt, Kopierknopf, Bedeutung, Einheit/Bereich, Platzhalter) – keine
  Importvorlage für Werte –, Schritt 4 Ausfallerkennung an `raumklima_status_zaehler` (Tmc 1500 s), Schritt 5
  die drei Seiten, Schritt 6 Gegenprobe. Der HTTP-Weg mit Adressen, Vorlage und Wortzeichen steht zugeklappt
  unter „Bestehende Anlagen“.
* **Baustein-Listen** wortgleich mit dem Musterprojekt: die Eingänge heißen wie die Virtuellen Eingänge des
  Gateways (`raumklima_raum1_t` …), „Abruf steht“ heißt „Lebenszeichen fehlt (Raumklima)“ und wartet 1500 s,
  neue Statuszeilen für -1 und -999.
* **Textberichtigungen:** Die Reiter MQTT und „Einbindung in Loxone“ sagten, die Werte würden „über den
  MQTT-Eingang“ verwendet bzw. das Gateway lege die Eingänge selbst an – man legt Virtuelle Eingänge an. Zwei
  Code-Kommentare empfahlen, das Alter in Loxone aus `ts` zu rechnen; Loxone rechnet in Ortszeit – das Alter
  rechnet das Plugin selbst.
* Selbstprüfung (Reiter Test) neu: „Ist jeder Name der Namenstabelle ein gesendetes Thema?“
* Die vier Bilder der drei Seiten zeigen die Seiten mit den Virtuellen Eingängen.
* Wasseraustrag und CO₂-Anstieg werden auf -998 begrenzt, damit ein echter Wert nie wie der Fehlwert -999
  aussieht.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.11.20

Einbindung in Loxone in Vollausstattung: drei Seiten aus dem LoxBerry-Plugins Musterprojekt mit drei
Bildern und je einer Schritt-für-Schritt-Anleitung („So übernehmen Sie diese Seite“). Seite 1 liegt im
Musterprojekt auf den zwei Config-Seiten „Raumklima“ und „Raumklima 2“; der Reiter zeigt dazu ein
viertes Bild.

* **Seite „Raumklima“** (39 Zeilen): die Lücken #3, #4, #7, #11, #12, #14, #15 und #17 tragen jetzt die
  Felder, die der Reiter dort schon führte (NOHNE, NSTEHT, SPREAD, BESTIN, BESTSTD, NAMPELLOS, AMPEL, RUHE).
  **Berichtigt:** die Analogwertvalidierung „Abruf steht“ (#31) hatte keinen Abnehmer – ein stehender
  LoxBerry meldete nie etwas. Jetzt hängt sie über das ODER #33 und die Einschaltverzögerung #34 (300 s)
  an der Benachrichtigung #26; die Verzögerung schluckt auch den kurzen Impuls, den die
  Schwellwertschalter #18/#19 bei jeder Abfrage geben. „Schimmelgefahr hält an“ (#21) hängt am neuen
  Schwellwertschalter #38 (nur SCHIMMEL = 1 zählt, -1 „keine Aussage“ nicht), der Begrenzer #28 bekommt
  Max 25 °C und den Eingang #39 „Kühlvorlauf-Sollwert (eigene Quelle)“. Neu drei Status: Zustand mit
  Klartext, Schimmelampel, Lüftungsgelegenheit mit Uhrzeit.
* **Seite „Raumklima Werte“** (39 Zeilen): Raumluft, kälteste Fläche, Feuchtebilanz, Außenluft und
  Haus-Übersicht als Status, Meldung „Feuchte seit 2 Stunden außerhalb des Korridors“.
* **Seite „Raumklima Lüften und Kühlen“** (34 Zeilen): Lüftungsempfehlung, CO₂, Kühlen, Lüftungsanlage
  und Wäsche als Status, Meldungen „Fenster schließen“ und „Vereisung“, ein Freigabe-Ausgang für die
  Flächenkühlung.
* **Textberichtigungen:** Meldungstext an #26, Ausgang zum Fensterantrieb an #30; die Feldzeilen heißen wie
  die übrigen Eingänge „Virtueller HTTP-Eingang (Vorlage „Raumklima“)“. Der Hinweis zum UND #30
  sagte, die Empfehlung allein genüge nicht – das Plugin sperrt bei Regen, Sturm und drohendem Tauwasser
  aber schon selbst (LUEFTEN = 0); das UND ist die zweite Sicherung.
* **In Loxone:** wer die Seite nach der Liste bis 0.11.19 gebaut hat, entfernt die Leitungen #6 → #21 und
  #25 → #26, stellt „Max“ an #28 auf 25 und ergänzt die Zeilen ab #33. Vorlage und Antwortzeile sind
  unverändert – kein neuer Import nötig.
* Englische Oberfläche: die Bausteinnamen stehen deutsch wie im Musterprojekt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.11.19

Einbindung in Loxone: Eingang En der Analogwertvalidierung nicht negieren (Hinweis und Bild);
ohne diese Korrektur löste die Ausfallmeldung nie aus. Wer die Seite schon gebaut hat: Haken bei
‚En‘ entfernen.

## Neu in 0.11.18

Reiter „Einbindung in Loxone“ zeigt ein Bild der Bausteine aus dem gemeinsamen Musterprojekt und
verlinkt die Projektdatei; die Baustein-Liste folgt dem dort in Loxone Config gebauten Stand.

* Unter der Baustein-Liste steht das Bild der Seite „Raumklima“ aus dem
  [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt); das Bild liegt im Plugin,
  nachgeladen wird nichts. Config kürzt lange Bausteinnamen, die vollen Namen stehen in der Tabelle.
* **Baustein-Liste:**
  * #18 und #19 heißen wie in Config „Schwellwertschalter“ (bisher „Analoger Schwellwertschalter“).
  * #28 ist der „Analog MinMax-Begrenzer“. VLMIN kommt an seinen Eingang **Min** (untere Grenze),
    der eigene Vorlauf-Sollwert an den Werteingang. Bisher ging VLMIN laut Liste an den
    Werteingang.
  * #31 „Abruf steht“ ist eine **Analogwertvalidierung** (Tmc 900 s = dreifacher Abruftakt, Min 0,
    Max 999) mit `V = Ausgang von RK_ZAEHLER (#13), En = #32`; bisher ein Schwellwertschalter.
  * Neu #32: Konstante 1 an En von #31 – die Analogwertvalidierung prüft nur damit.
  * **In Loxone:** wer #28 oder #31 nach der alten Liste gebaut hat, baut sie so um.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.11.17

Baustein-Liste in der Schreibweise des Leitungswerkzeugs, gemeinsame Sprachausgabe 1.1.2.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Spalte „Eingänge verbinden mit“ nennt die
  Quellen in fester Form: `Ausgang von RK_ALTER (#2)` statt „#2 RK_ALTER“, `I1 = #18, I2 = #19` statt
  „Eingang 1: #18, Eingang 2: #19“, an der Benachrichtigung `Ausgang von #25` (dass nur dieser eine
  Ausgang daran kommt, sagt der Hinweis darunter). Gleiche Bausteine, gleiche Verbindungen.
* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Die Sätze zu einem
  unbekannten Eintrag im Block der Sprachausgabe und zu einem Block, der kein Feld von Einstellungen
  ist, bringt jetzt das Modul mit; die beiden eigenen Umlenkungen sind gestrichen (gleicher Wortlaut).
  Dazu aus dem Modul: Zeichenzahl bei kaputtem UTF-8 in Zeichen, die Meldung „Port abgewiesen“ nennt
  das Feld nicht mehr doppelt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.11.16

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Die Statuskacheln über den Reitern (Räume, Lüften, Schimmel, letzter Abruf, MQTT) bleiben,
  wie sie sind.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.11.15

Eigene Sprachausgabe bei „Lüften empfohlen“ und „Schimmelgefahr“, ab Werk aus (Entscheidung 36/40).
Gemessen unter
PHP 7.4 und 8.5 gegen Attrappen (Fühlerquelle, Music Server, Alexa-NG, Chromecast 4 Lox NG); nicht am Gerät, nicht an einem echten Lautsprecher.

* **Neu: Raumklima sagt selbst an (ab Werk aus).** Reiter Einstellungen, Abschnitt „Sprachausgabe“: Loxone Music
  Server, MusicServer4Home, eine eigene Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG).
* Zwei Anlässe, je Raum und je mit eigenem Haken: **Lüften empfohlen** und **Schimmelgefahr**. Gesprochen wird
  einmal beim Eintritt, nicht in jedem Abruf; erst wenn der Zustand endet und wieder eintritt, kommt die nächste
  Ansage. Ein kurz stummer Fühler löst keine zweite Ansage aus. Treten mehrere Räume im selben Abruf ein, kommt ein
  Satz mit allen Raumnamen; bei nur einem eingerichteten Raum nennt der Satz keinen Namen.
* Wer die Ausgabe einschaltet, während ein Zustand schon anhält, hört ihn beim nächsten Abruf einmal.
* Adresse des Music Servers und Adressvorlage müssen im Heimnetz liegen – eine andere Adresse wird beim Speichern
  abgewiesen (sie trüge den Ansagetext hinaus).
* Testansage per Knopf im Reiter Test; die Zeile „Ist die Sprachausgabe eingerichtet?“ zeigt Ausgabeart, gewählte
  Anlässe und wie die letzte Ansage ausging (Alexa-NG/Chromecast werden dabei gefragt, ohne dass dort etwas
  gesprochen wird).
* Die Sprechtoken für Alexa-NG und Chromecast 4 Lox NG stehen nie in der Seite, im Protokoll oder in einer
  Sicherung; eine Sicherungsdatei, die eines trägt, wird abgewiesen, das gespeicherte bleibt. Eine Sicherung aus
  0.11.14 oder früher wird weiter angenommen; die Sprachausgabe bleibt dabei, wie sie ist. Eine Sicherung aus
  0.11.15 nimmt 0.11.14 nicht zurück (unbekannte Einstellung `tts`).
* Eigene **Ruhezeit der Ansagen** (z. B. 22:00 bis 07:00, ab Werk leer): ein Zustand, der in ihr beginnt, wird
  weder angesagt noch morgens nachgeholt.
* Mit dem gemeinsamen Sprachmodul 1.1.1 sind Zonen mit leerem Eintrag oder Lautstärke 0 (`1,2,`, `2~0`) und eine
  Alexa-/Google-Lautstärke 0 nicht mehr zulässig – sie ergäben eine stumme Ansage.
* Einbindung in Loxone: kein neuer Baustein nötig (Satz in der Baustein-Liste).

**In Loxone:** nichts zu tun; wer die Ansagen will, schaltet sie im Reiter Einstellungen ein.

## Neu in 0.11.14

Baustein-Liste nach A4 (Nachzug B).
Gemessen an der gerenderten Oberfläche
(PHP 8.4, Netzsperre) und mit `php -l` unter 7.4/8.4/8.5; nicht am Gerät.

* **Baustein-Liste im Reiter „Einbindung in Loxone“:** Die fünf Störungsquellen liefen bisher über ein ODER mit
  fünf Eingängen (#22). Jetzt führt eine Kette aus vier ODER mit je zwei Eingängen sie zusammen (#22 bis #25,
  „Störung Raumklima, Teil 1–3“ und „Störung Raumklima“); jede Zeile verweist nur auf kleinere Nummern. Die
  folgenden Bausteine rücken um drei (Benachrichtigung jetzt #26, Freigabe-UND #30, Zählerwächter #31).
  **In Loxone:** nichts zu tun – ein schon gebautes ODER mit fünf Eingängen wirkt gleich.

## Neu in 0.11.13

Durchgang mit vier Prüfern (Befunde: `Pruefung-Durchgang-2026-09-29/Raumklima_BEFUNDE_UND_VERBESSERUNGEN.md`, Entscheidungen 1, 4, 8, 16, 19 und 26).
Gemessen mit Attrappen für Fühler, Open-Meteo und Broker unter PHP 7.4, 8.3, 8.4 und 8.5; nicht am Gerät.

* **Fühler am Anschlag:** Eine Feuchte unter 1 % rF gilt als Fühlerausfall. Bisher
  ergab z. B. 20 °C/0,1 % einen Taupunkt von −58 °C und eine Mindest-Vorlauftemperatur,
  die Loxone als „jede Vorlauftemperatur erlaubt“ las.
* **`OK` im Endpunkt** fällt auf 0, sobald die Werte älter als das Dreifache des
  Takts sind; `ALTER` und `RALTER` gelten zur Abfragezeit.
* **Vorlage:** Die Grenzen von 16 Feldern sind geweitet (Dachboden, Bad, Frost) –
  bitte die Loxone-Vorlage neu importieren.
* Ein Open-Meteo-Aussetzer wird mit der gespeicherten Vorhersage überbrückt.
* **Speichern:** Bei einer Beanstandung wird nichts gespeichert, die Eingaben kommen
  markiert zurück, nichts wird mehr still verbogen. „Einstellungen sichern“ warnt;
  beim Zurückspielen werden die Raumfelder geprüft, ein leeres Token behält das
  geltende.
* **Neuinstallation:** Alte Einstellungen, Zugangsdaten und Verlauf einer früheren
  Installation werden nach `.alt` gelegt statt eingespielt (`preinstall.sh`).
* **MQTT:** Bei Fühlerausfall bleiben die Zustände stehen (die gesperrte
  Kühlfreigabe bleibt retained), ein ausgetragener Raum wird mit `-` geräumt,
  Präfixwechsel und „MQTT aus“ räumen ab, die Abodatei wird mitgeliefert; gesendet
  werden nur Änderungen, der volle Satz alle 30 Minuten. Gateway V1 einmal neu
  starten, damit es die Abodatei liest.
* PHP 8.5: keine Verfallsmeldung mehr (`$http_response_header` ersetzt).
* Der Endpunkt protokolliert Aufrufe (gebremst, ohne Token).

## Neu in 0.11.12

Sammelnachzug vom 30.09.2026, sonst keine Änderung: `curl_close()` wird nur
noch unter PHP 7 aufgerufen. Ab PHP 8.0 wirkt der Aufruf nicht mehr, und
PHP 8.5 meldet ihn zur Laufzeit als veraltet. Bei eingeschalteter
Fehleranzeige konnte diese Meldung vor einer Antwort an Loxone landen. Am
LoxBerry mit PHP 7.4 ändert sich nichts.

## Neu in 0.11.11

- **Die Kachel „MQTT" zeigt jetzt, ob dieses Plugin veröffentlicht.** Bis 0.11.10
  stand dort als großer Wert der Autostart des MQTT-Gateways von LoxBerry, und
  „MQTT ein" las sich, als sende das Plugin — auch wenn es im Reiter MQTT
  ausgeschaltet war. Der Autostart des Gateways steht jetzt klein darunter;
  fehlt der MQTT-Abschnitt in der LoxBerry-Konfiguration, heißt er dort
  „nicht feststellbar" statt „aus".
- **Was der Abruf über sich selbst sagt, geht nicht mehr retained hinaus.**
  `ok`, `raumN/ok`, `ohne` und `ampellos` sagen, ob der Abruf selbst Werte
  bekommen hat; `steht`, `raumN/steht`, `raumN/ruhe`, `zwang` und
  `raumN/zwang` werden allein durch die Uhr falsch. Zurückbehalten stünden sie
  nach dem Ende des Abrufs für immer als „in Ordnung" im Broker. Sie gehen
  jetzt ohne Retain hinaus; Themen und Werte sind unverändert, in Loxone ist
  nichts umzustellen. Nach einem Neustart von Broker oder Gateway fehlen sie
  bis zum nächsten Lauf (höchstens fünf Minuten). Ebenso geht bei
  `raumN/ampel` und `raumN/schimmel` der Wert −1 („keine Aussage", etwa bei
  einem stummen Fühler) ohne Retain hinaus: Loxone sieht −1 wie bisher, und im
  Broker bleibt der letzte echte Wert stehen, statt überschrieben zu werden.
- **Die alten zurückbehaltenen Werte räumt das Plugin selbst ab.** Es fragt
  den Broker (Adresse und Zugangsdaten aus der LoxBerry-Konfiguration), welche
  davon noch stehen, schickt für jedes unmittelbar vor dem gültigen Wert eine
  leere retained Nachricht und merkt sich „erledigt" erst, wenn der Broker
  bestätigt, dass nichts mehr dasteht. **Grenze:** lässt sich der Broker nicht
  befragen (kein Broker-Eintrag, Anmeldung abgewiesen), geht die leere
  Nachricht in jedem Lauf vor dem gültigen Wert hinaus; Loxone sieht dann
  jedes Mal für einen Augenblick einen leeren Wert.
- **Die Deinstallation leert die zurückbehaltenen Themen** der Linie
  (`raumklima_abruf.php --mqtt-leeren`, mit Rückfrage beim Broker). Themen
  unter einem früher eingestellten Präfix erreicht sie nicht.
- **Ein Abruf mitten im Update kostete den Verlauf.** Zwischen dem Kopieren
  der neuen Dateien und dem Abschluss eines Updates liegt fast eine Minute.
  Lief der Fünf-Minuten-Takt in dieser Lücke, legte er einen neuen Verlauf an,
  und das Update verwarf daraufhin die Rettung — Nassstunden,
  Lüftungserfolg und Feuchteeintrag waren weg. Eine Marke hält jetzt jeden
  Abruf an, bis das Update fertig ist, und die Rettung wird erst gelöscht,
  wenn sie byteweise am Ziel steht.
- **Ein ausgepacktes Archiv fasst die Anlage nicht mehr an.** Ohne
  LoxBerry-Wurzel (erkannt an `config/system/general.json`) oder aus einem
  Archiv heraus holt der Abruf nichts, sendet nichts und schreibt nichts; die
  Hakenskripte warnen, statt zu handeln. Kein fester Systempfad mehr und
  keine Datei mehr, die ab der Laufwerkswurzel gesucht wird.
- **Nach einem Update rät das Installationsprotokoll nicht mehr zur
  Ersteinrichtung**, wenn die Räume übernommen wurden.

## Neu in 0.11.10

Die Sicherungen beim Update entscheiden jetzt nach dem **Inhalt** einer
Datei, nicht mehr nach ihrer Größe. Wer nichts davon merkt, hat nichts
verloren; die Änderungen greifen nur, wenn eine Datei beschädigt ist.

- **Die Zugangsdaten gingen bei einer beschädigten `geheim.json` endgültig
  verloren.** Eine abgeschnittene Datei ist nicht leer. Bis 0.11.9 galt sie
  deshalb als „wieder da“, und `postupgrade.sh` löschte die heile Zweitschrift
  — das Protokoll meldete dabei `<OK> Zwischengelegte Zugangsdaten wieder
  entfernt.` Jetzt wird die Zweitschrift nur gelöscht, wenn in `geheim.json`
  wirklich ein Benutzername oder Kennwort steht, und die Meldung sagt, ob die
  Datei danach tatsächlich weg ist.
- **Dieselbe Lücke an acht weiteren Stellen**, je vier in `preupgrade.sh`
  und `postinstall.sh`: eine abgeschnittene Konfiguration, `geheim.json` oder
  `verlauf.json` verdrängte die heile Sicherung, wurde nicht zurückgespielt,
  oder die Rettung wurde gelöscht, ohne dass ihr Inhalt irgendwo angekommen
  war. Überall entscheidet jetzt der Inhalt; kann `php` den Inhalt nicht
  prüfen, wird nichts überschrieben und nichts gelöscht.
- **Die Zweitschrift der Einstellungen wird unteilbar geschrieben.** Bis
  0.11.9 kopierte das Speichern sie mit `copy()`; das leert die alte Datei,
  bevor die neue steht. Brach der Vorgang dazwischen ab (volle Karte), gab es
  keine Zweitschrift mehr.
- **Eine aus der Zweitschrift wiederhergestellte `raumklima.json` bekommt
  wieder die Rechte 0600.** Bis 0.11.9 stand sie danach auf 0644.
- **Die Oberfläche lädt ihre Bibliothek zuerst aus `$LBHOMEDIR`.** Liegt eine
  zweite Kopie des Plugins in einem anderen Baum, wird nicht mehr deren
  Bibliothek geladen.

## Neu in 0.11.8

**Nach dem Update die Loxone-Vorlage neu erzeugen und importieren** — fünf
Grenzen und 34 Einheiten der Vorlage haben sich geändert (unten). Loxone
Config legt beim Import neu an und überschreibt nichts; eine alte Vorlage
also vorher entfernen.

- **Kurze Kachelnamen.** Der Kommentar jedes Vorlagenbefehls wird in Loxone
  Config zum Namen der Kachel. Bis 0.11.7 stand dort der ganze Erklärtext —
  51 von 75 Namen waren länger als 40 Zeichen, der längste 127. Jetzt heißen
  sie „Raumname Temperatur“, „Raumname Schimmelgefahr“ oder „Raumklima
  Außentemperatur“; der ausführliche Text steht weiter in den Tabellen der
  Oberfläche. Wer die alte Vorlage schon importiert hat, benennt entweder von
  Hand um oder importiert neu.
- **Nach jedem Knopfdruck lädt die Seite neu, statt das Formular zu
  wiederholen.** Bis 0.11.7 wurde nach einem POST sofort gerendert; ein
  Neuladen im Browser wiederholte den Vorgang (Abruf, neues Wortzeichen,
  Protokoll leeren). Jetzt antwortet jeder Knopf mit einer Umleitung, und
  Meldung, Fehler oder Testausgabe erscheinen danach genau einmal.
  Die Downloads (Vorlage, Sicherung) sind davon ausgenommen.
- **Die Raumtabelle zeigt wieder °C und g/m³.** Bis 0.11.7 stand dort
  wörtlich `22,5 &deg;C` und `8,37 g/m&sup3;` — die Einheit wurde als
  HTML-Entität übergeben und dann noch einmal maskiert.
- **Kein Cron-Lauf fällt mehr aus.** Die Taktschranke lag genau auf dem
  Takt; am Gerät hielt der Abstand sie um null Sekunden ein, und zweimal in
  einer Stunde entfiel ein Lauf samt Lebenszeichen. Sie liegt jetzt eine
  halbe Minute darunter.
- **`?selftest=1&token=…` am Endpunkt** beantwortet, ob ein Wortzeichen
  gilt, ohne etwas auszulösen: `SELFTEST;OK=1;TOKEN=OK`, bei falschem
  Wortzeichen HTTP 403 `SELFTEST;OK=0;ERR=TOKEN`, ohne eingerichtetes
  HTTP 403 `SELFTEST;OK=0;ERR=KEIN_TOKEN_EINGERICHTET`.
- **`?aktion=abrufen` ist gebremst.** Liegt der letzte Lauf weniger als
  60 Sekunden zurück, kommt der letzte Stand zurück (dieselbe Antwortzeile),
  der Grund steht in der Kopfzeile `X-Raumklima-Abruf` und einmal je Stunde
  im Protokoll. Vorher löste jeder Aufruf einen vollen Lauf aus.
- **Zwischen zwei MQTT-Datagrammen liegen 5 ms.** Der UDP-Eingang des
  Gateways verwirft unter Last stumm; bei einem Raum dauert ein Versand
  damit rund 0,35 Sekunden.
- **Die Prüfzeile „Steht der Cron-Eintrag?" misst jetzt auf der Anlage.**
  Sie suchte den Eintrag nur im Plugin-Ordner, den es installiert nicht gibt,
  und zeigte immer einen Strich.
- **Fehlende Einstellungen werden beim Cron-Lauf ergänzt**, einmal und mit
  einer Protokollzeile, die die Schlüssel nennt. Vorher geschah das nur beim
  Speichern und ohne Hinweis.
- **Die Adresse in Vorlage und Adresstabelle** trägt nie mehr `127.0.0.1`
  oder `localhost`, wenn die Oberfläche über eine Rückschleife geöffnet
  wurde; dann gilt der Rechnername. Der Reiter *Einbindung in Loxone* sagt
  jetzt, dass der Rechnername zu prüfen ist.

**Vorlage:** jeder Befehl trägt eine Einheit (einheitenlose Werte `<v.0>`,
wie in den Ausfuhren von Loxone Config), und fünf Grenzen sind geweitet,
weil `MaxVal` in Config eine Validierung ist und ein Wert darüber zu 0 wird:
`RALTER` 86 400 → 8 640 000 s (ein Tag Funkstille stand sonst als „eben
gemessen" da), `TROCKENREST` 240 → 99 999 h, `KOSTEN` 5 000 → 99 999 Wh,
`EINTRAG` 2 000 → 99 999 g/h, `TROCKNEN` ±5 000 → ±99 999 g/h.

## Neu in 0.11.5

- **Zustände gehen jetzt mit Retain hinaus.** Bis 0.11.4 schickte das Plugin
  ausnahmslos `publish`; am laufenden Broker gemessen waren **0 von 26** Themen
  retained — während diese README und die Hilfe das Gegenteil sagten. Jetzt
  gehen die **36 Zustandsthemen** (`ok`, `schimmel`, `lueften`, `raumN/ampel`,
  …) retained hinaus, damit der Miniserver nach einem Neustart sofort wieder
  den Stand hat. **Messwerte mit Zeitbezug** (Temperatur, `alter`, Zeitstempel)
  und das **Lebenszeichen** bleiben ohne Retain — sonst stünde nach einem
  Ausfall ein alter Wert da und sähe aus wie ein aktueller. Welches Thema was
  ist, steht jetzt als eigene Spalte in der Themenübersicht im Reiter *MQTT*;
  die Spalte wird gerechnet, nicht getippt.
- **„Letzter Abruf“ zeigt wieder eine Zeitspanne.** Solange keine Messung
  gelungen war, stand dort der Unix-Zeitstempel als Sekundenzahl — eine
  zehnstellige Zahl, die aussah wie ein Alter (`isset()` statt einer Prüfung
  auf einen Wert größer null; `stand.json` führt dann `ts: 0`). Die Kachel
  schreibt die Spanne jetzt aus („gerade eben“, „vor 75 Minuten“, „vor 2
  Tagen“, „noch nie“) und nennt die genaue Sekundenzahl darunter. In der
  Antwortzeile und über MQTT bleibt `ALTER` unverändert eine Zahl — dort
  rechnet Loxone damit.
- **Die Raumnummer bleibt beim Rollen stehen.** Die vier breiten Tabellen
  rollen waagerecht; die erste Spalte lief bis 0.11.4 mit hinaus, und dann
  standen Eingabefelder da, ohne dass man den Raum dazu sah.

## Neu in 0.11.4

- **Das Auswahlfeld zeichnet seinen Pfeil selbst.** Bis 0.11.3 kam er von der
  Oberfläche des LoxBerry. Am 05.09.2026 am Gerät gemessen (LoxBerry 4.0.0.15,
  `system/css/components.css`): deren Regel `.lb-content select`
  gibt es erst seit der neuen Oberfläche, und jede eigene Feldregel mit der
  Kurzform `background:` löscht sie wieder. Darauf soll sich eine
  Plugin-Oberfläche nicht verlassen (`Regeln/04`). Sonst ist an dieser
  Fassung nichts geändert.

## Was es macht

Für jeden eingerichteten Raum:

| Wert | Bedeutung |
|---|---|
| Taupunkt | ab wann Wasser ausfällt |
| absolute Feuchte | Gramm Wasser je Kubikmeter — die Größe, auf die es beim Lüften ankommt |
| kälteste Fläche | geschätzte Oberflächentemperatur und die Feuchte dort |
| Schimmelrisiko | 1 ab 80 % relativer Feuchte an dieser Fläche |
| Taupunktabstand | wie viele Kelvin dieser Fläche bis zum Tauwasser fehlen |
| Vorlaufgrenze | kleinste Kühl-Vorlauftemperatur ohne Kondensat |
| Schimmelampel | −1 keine Aussage · 0 unbedenklich · 1 beobachten · 2 Gefahr · 3 Tauwasser |
| Nassstunden | wie lange die Fläche in 24 h und 7 Tagen über 80 % lag |
| Lüften jetzt | 0/1 plus der Gewinn in g/m³ und der Grund |
| Lüftungsdauer | Minuten bis zu einem Luftwechsel, und was er an Wärme kostet |
| Kühlen | 0/1 plus der Temperaturgewinn in Kelvin |
| bester Zeitpunkt | Minuten und Stunde — aus der Wettervorhersage |
| Ausfall | Sekunden seit dem letzten Wert, und ob der Fühler steht |
| Erfolg | Anteil der Empfehlungen, nach denen die Feuchte wirklich fiel |
| Feuchteeintrag | geschätzte Gramm je Stunde, die im Raum dazukommen |

Dazu die Sammelwerte: wie viele Räume gerade gelüftet werden sollten, wie
viele gefährdet sind, wie viele außerhalb ihres Feuchtekorridors liegen.

- **Ansagen (seit 0.11.15, ab Werk an seit 0.11.23):** Das Plugin sagt selbst an, wenn in einem Raum
  Lüften empfohlen wird oder Schimmelgefahr eintritt – einmal beim Eintritt, nicht in jedem Abruf;
  jeder Anlass ist einzeln abwählbar, der Satz nennt den Raum (seit 0.11.40 auch bei nur einem). Ausgabe über die
  gemeinsame Sprachausgabe der Plugins dieses Hauses: Loxone Music Server, MusicServer4Home, eine eigene
  Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG). Adresse und Vorlage müssen im
  Heimnetz liegen; die Sprechtoken stehen in keiner Sicherung. Die Nachtruhe der Ansagen (ab Werk
  22:00 bis 07:00) hält die Nacht frei; was in sie fällt, wird nicht nachgeholt. Testansage und Prüfzeile im Reiter Test.

## Warum absolute Feuchte

Draußen 5 °C bei 90 % rF enthalten **6,1 g/m³**. Drinnen 20 °C bei 50 % sind
**8,6 g/m³**. Die kalte, „nasse“ Außenluft ist also trockener — im Zimmer
werden aus ihren 90 % rund 34 %.

Wer nach relativer Feuchte lüftet, macht es im Winter genau falsch herum.
Das Plugin vergleicht deshalb durchgehend g/m³.

Formeln: Magnus-Gleichung in der Fassung von Sonntag (1990), wie sie die WMO
führt. Der Selbsttest rechnet gegen Lehrbuchwerte nach — und gegen jeden
Grenzfall, an dem das Plugin schon einmal gestanden hat. Die Fallzahl nennt
er beim Laufen; eine Zahl an dieser Stelle wäre nur die nächste, die
veraltet.

## Sensoren: keine Marke, ein Format

Das Plugin nimmt **jede Adresse, die JSON liefert**, und einen **Pfad** darin
(`ch_aisle.0.temp`). Damit funktionieren Ecowitt, Shelly, Zigbee-Gateways,
Endpunkte anderer LoxBerry-Plugins und selbst erzeugte Dateien gleichermaßen.

Werte mit Einheit im Text (`"52%"`, `"24.6 C"`, `"22.5°"`) und deutsches
Dezimalkomma werden gelesen; je Raum lässt sich **°C oder °F** und **% oder
0–1** einstellen. Ein Wert außerhalb von −60 bis 80 °C oder eine Feuchte von
genau 0 % gilt als Ausfall, nicht als Messung.

Liefert eine Antwort alle Räume — der Normalfall bei Gateways —, wird sie pro
Abruf **einmal** geholt, nicht einmal je Raum.

Im Reiter *Test* zeigt „Quellen und Pfade prüfen“, welche Schlüssel es an der
Stelle wirklich gibt, an der ein Pfad abbricht.

## Mehr als „ist es draußen trockener"

**Kühlen.** Ein Raum kann eine Zieltemperatur bekommen. Ist es draußen kühler
und nicht deutlich feuchter, wird Lüften auch dann empfohlen, wenn die Feuchte
allein nicht dafür spräche — der Fall der Sommernacht, in dem 25 °C innen und
17 °C außen bisher „lohnt nicht" ergaben. Seit 0.11.26 nicht unter der Grenze
„Nicht lüften unter“ und nicht im Heizfall: an einem warmen Frühlingstag mit
kühlem Außenmittel kommt die Empfehlung deshalb erst, wenn das Mittel die
Heizgrenze erreicht.

**Wie lange, und was es kostet.** Aus Raumvolumen, Fensterart (gekippt, ganz
offen, Durchzug), Temperaturunterschied und Wind schätzt das Plugin die
Minuten bis zu einem Luftwechsel und die Wärme, die dabei hinausgeht. Beides
ist eine **Schätzung** und als solche gekennzeichnet; die Spannen in der
Literatur sind weit.

**CO₂.** Ein dritter, freiwilliger Pfad je Raum. Über der eingestellten Grenze
wird gelüftet, auch wenn die Feuchte dagegen spricht.

**Fensterkontakt.** Ein vierter Pfad — etwa aus dem Miniserver selbst. Damit
sagt das Plugin auch, wann das Fenster wieder **zu** gehört.

**Regen und Wind** kommen aus derselben Open-Meteo-Anfrage wie Temperatur und
Feuchte und kosten nichts extra. Bei Starkregen wird nicht zum Lüften geraten.

**Hysterese und Nachlauf.** Eingeschaltet wird beim Mindestunterschied,
ausgeschaltet erst deutlich darunter, und eine Empfehlung bleibt eine
einstellbare Zeit stehen. Ohne das kippte sie an 0,4 Prozentpunkten
Messrauschen — bei einem Abruf alle fünf Minuten.

## Der Verlauf

Zwölf Stunden im Fünfminutentakt und dreißig Tage als Stundenmittel, unter
`data/plugins/raumklima/verlauf.json` (rund 30 kB je Raum, davon 25 kB die
Stundenreihe; bis 0.11.2 stand hier „rund 6 kB“, das war nur die
Fünfminutenreihe). Erst damit lassen
sich drei Fragen beantworten, die wichtiger sind als jede Momentaufnahme:

* Wie lange steht die kalte Fläche schon über 80 %? Schimmel wächst aus
  Stunden, nicht aus Minuten — deshalb die Ampel und die Nassstunden statt
  eines Bits, das bei genau 80 % umspringt.
* Hat eine Empfehlung **gewirkt**? Eine halbe Stunde nach jedem Umschalten
  wird nachgesehen, ob die absolute Feuchte wirklich gefallen ist.
* Wie viel Wasser kommt je Stunde dazu? Aus dem Anstieg zwischen zwei
  Lüftungen und dem Raumvolumen — „hier kommen 120 g/h dazu" ist eine andere
  Aussage als „es ist feucht".

## Aussenluft

**Open-Meteo**, kostenlos und ohne Konto, stündlich für die nächsten Tage.
Die Vorhersage ist der eigentliche Zweck: nicht nur *ob* Lüften jetzt lohnt,
sondern *ob es sich lohnt zu warten*.

Alternativ die eigene Wetterstation — dann allerdings ohne Vorhersage, und
damit ohne die einzige Aussage, die eine Formel in Loxone nicht auch schon
liefern kann. Das Plugin sagt das in dem Fall ausdrücklich.

## Schimmel: eine Schätzung, die als solche gekennzeichnet ist

    T_Oberfläche = T_außen + fRsi × (T_innen − T_außen)

`fRsi` ist eine **Einstellung je Raum**, keine Messung. DIN 4108-2 verlangt im
Neubau an Wärmebrücken mindestens 0,70; ungedämmte Altbau-Ecken liegen
darunter. Wer es genau wissen will, klebt einen Fühler in die kalte Ecke und
trägt ihn als eigenen „Raum“ ein.

Diese Formel gilt aber **nur für eine Außenwand im Heizfall**. Deshalb hat
jeder Raum eine **Art**:

* **Außenwand** — wie oben. Ist es draußen wärmer als drinnen, gibt es keine
  kalte Ecke aus der Außenluft; dann gilt die Raumtemperatur.
* **Keller / Erdreich** — die Wand folgt dem Erdreich, nicht der Außenluft.
  Genau dort entsteht Sommerschimmel: 18 °C und 70 % im Keller sind an einer
  13 °C kalten Wand rund 96 % relative Feuchte. Mit dem Außenwandmodell las
  sich derselbe Fall als unauffällige 56 %.
* **Innenraum** — keine Schimmelaussage statt einer erfundenen.

**„Keine Aussage" ist ein eigener Wert, nicht die Null.** `AMPEL` und
`SCHIMMEL` tragen **−1**, wo sich nichts sagen lässt: bei einem stummen
Fühler und bei der Raumart *Innenraum*. Bis 0.11.1 stand dort eine 0 — von
„gemessen und unbedenklich" nicht zu unterscheiden. Wer einen Wächter auf
`AMPEL = 0` legt, verließe sich sonst auf einen Fühler, der seit Tagen
schweigt. `NAMPELLOS` zählt diese Räume; wie viele **keine** Werte tragen, sagt
`NOHNE` daneben (`OK` ist nur ein 0/1-Merkmal).

Dasselbe gilt für `NASS24` und `NASS7T`: eine Stunde, in der über die kalte
Fläche **nichts** bekannt war, zählt nicht als trockene Stunde mit, sondern
gar nicht. Sonst erschiene ein tagelanger Ausfall der Außenquelle als
lückenlos trockene Wand — und das ist die gefährliche Richtung.

> **Nach dem Update die Loxone-Vorlage neu importieren.**
> `SCHIMMEL` reicht seit 0.11.2 von −1 bis 1 und `ALTER` seit 0.11.3
> ebenfalls; mit der alten Vorlage schneidet Loxone die −1 ab und zeigt
> wieder die 0, die hier vermieden werden soll. (Für `AMPEL` gilt das schon
> seit 0.11.0.) 0.11.3 vergibt außerdem **eindeutige Kurznamen**: zwei
> Räume, deren Namen in den ersten zwölf Buchstaben übereinstimmen
> („Kinderzimmer Nord“ und „Kinderzimmer Süd“), bekamen bis dahin
> dieselben Eingangsnamen.

## Nach Loxone

Zwei Wege, beide gleichzeitig nutzbar:

* **MQTT** über das MQTT Gateway von LoxBerry — ohne Broker-Zugangsdaten; der Weg des Musterprojekts. In
  Loxone je ein Virtueller Eingang mit dem Namen, den das Gateway vergibt (Namenstabelle im Reiter
  „Einbindung in Loxone“, Kopierknopf); eine Importvorlage gibt es für diese Werte nicht.
* **Virtueller HTTP-Eingang** — für bestehende Anlagen: der Reiter „Einbindung in Loxone“ erzeugt unter
  „Bestehende Anlagen“ eine fertige Vorlage zum Import, mit Adresse und Wortzeichen darin.

Die Bausteine der drei Baustein-Listen aus demselben Reiter stehen fertig verbunden auf den Seiten
„Raumklima“, „Raumklima Werte“ und „Raumklima Lüften und Kühlen“ im
[LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen. Jede Liste hat im Reiter eine
Schritt-für-Schritt-Anleitung und ein Bild der Seite.

Fehlende Werte kommen über beide Wege als **-1** (Größen ohne Vorzeichen) bzw. **-999** (Temperaturen,
Taupunkte, Abstände, Trends), in der Oberfläche als Strich. Eine 0 wäre bei einer Temperatur eine
Falschaussage; -1 wäre bei einer Temperatur ein gewöhnlicher Wert.

**Ausfälle sind sichtbar.** `OK` ist **1**, sobald mindestens *ein* Raum
Werte liefert und die letzte erfolgreiche Messung nicht älter ist als das
Dreifache des Abruftakts, sonst 0 — ein Merkmal, kein Zähler. `ALTER` und
`RALTER` rechnet der Endpunkt zur Abfragezeit. Wie viele Räume ohne
Werte dastehen, sagt `NOHNE`; je Raum sagen `RALTER` die Sekunden seit dem
letzten gültigen Wert und
`STEHT`, ob sich der Wert seit einer einstellbaren Zeit überhaupt nicht mehr
bewegt hat. Ein eingefrorener Fühler liefert sonst unauffällige Zahlen — nur
immer dieselben —, und in Loxone fällt das nie auf, weil virtuelle Eingänge
ohnehin ihren letzten Wert behalten.

## Wann NICHT gelüftet wird

Drei **harte Sperren** stehen über allen Gründen — auch über CO₂ und über der
Kühlung:

* **Starkregen** und **Sturm**, beides aus derselben Open-Meteo-Anfrage.
* **Drohendes Tauwasser an der kältesten Fläche.** Die Außenluft kann absolut
  trockener sein und ihr Taupunkt trotzdem über der kalten Wand liegen — dann
  fällt genau dort Wasser aus. Keller 20 °C/72 %, Wand 13 °C, draußen
  25 °C/51 %: die Außenluft ist um 0,70 g/m³ trockener, ihr Taupunkt liegt mit
  14,2 °C aber 1,2 K über der Wand, und an der Wand wären es danach 100 %.

Dazu eine **Ruhezeit** je Raum (verbrauchte Luft schlägt sie), eine
**Zwangslüftung** nach N Stunden ohne Gelegenheit (ohne Kältegrenze) und eine eigene,
mildere Frostgrenze für den CO₂-Grund und den Feuchtestoß.

## Lüftungsanlage, Wäsche, Behaglichkeit

Ein fünfter Pfad je Raum liest die **Zulufttemperatur**; daraus rechnet das
Plugin die Rückwärmzahl der Anlage aus drei Temperaturen. Mit der Rückwärmzahl
als Angabe kommt die **Fortlufttemperatur** dazu und die Warnung, wenn der
Wärmetauscher einzufrieren droht. Mit Raumvolumen sagt es, wie viel Wasser ein
Luftwechsel **austrägt**, und mit einer Wäschemenge, wie lange das dauert.
**Schwüle** misst es am Wassergehalt, nicht an der relativen Feuchte.

## Woran man merkt, dass der Abruf steht

Ein virtueller Eingang behält seinen letzten Wert. Bei den **Zuständen** hält
ihn der Broker seit 0.11.5 zusätzlich mit Retain über jeden Neustart hinweg;
Messwerte gehen bewusst ohne. Stirbt der Abruf, steht in Loxone weiter die
letzte Zahl —
das ist keine fehlende Auskunft, sondern eine Falschaussage. Dagegen gehen drei
Werte hinaus: `OK`, ein **Zeitstempel** der letzten *erfolgreichen* Messung und
ein **Zähler**, der 0 bis 999 umläuft (über MQTT seit 0.11.21 auch in Hausform als `status/ok`,
`status/ts` und `status/zaehler`; in Loxone hängt die Analogwertvalidierung an
`raumklima_status_zaehler`). Der Zähler beantwortet, was ein
Zeitstempel nicht kann: ein Raspberry ohne gepufferte Uhr springt beim ersten
Zeitabgleich.

`ALTER` misst seit 0.11.0 das Alter der **Werte**, nicht mehr den Zeitpunkt des
letzten Laufs. Bleibt eine Quelle stumm, wächst es — vorher stand dort
dauerhaft eine Null. Solange **nie** eine Messung gelang, steht `-1` da;
seit 0.11.3 trägt die Vorlage dafür `MinVal=-1` (vorher 0 — Loxone schnitt
die −1 ab und zeigte „gerade eben gemessen“), und die Obergrenze steht auf
100 Tagen statt auf 24 Stunden.

## CO₂ und die Personenzahl

Je Raum lässt sich eintragen, wie viele Menschen sich dort üblicherweise
aufhalten. Daraus und aus dem Raumvolumen rechnet das Plugin, **wie schnell
CO₂ ansteigt** und **welcher Luftwechsel nötig wäre**, um die eingestellte
Grenze zu halten:

> Eine Person in einem 30 m³ großen Schlafzimmer erzeugt rund **567 ppm je
> Stunde**. Um 1000 ppm gegen 420 ppm Außenluft zu halten, braucht es knapp
> **einen Luftwechsel je Stunde** — ein gekipptes Fenster leistet etwa das.
> Zu zweit reicht es nicht mehr.

Der **erwartete** Anstieg (aus Personenzahl und Volumen) und der **gemessene**
(aus dem Verlauf) stehen nebeneinander, und das ist Absicht: wer beide sieht,
erkennt ein gekipptes Fenster und einen driftenden Fühler. Die **Restzeit bis
zur Grenze** wird aus dem gemessenen Anstieg gerechnet — eine Zahl aus einer
Schätzung sähe aus wie eine aus einer Messung.

Wie viel CO₂ ein Mensch ausatmet, ist eine **Einstellung**, keine Messung:
schlafend rund 13 l/h, sitzend rund 17 (Vorgabe), bei leichter Arbeit rund 25.
Ohne Personenzahl bleiben die Felder leer statt geraten; ab Werk steht dort 0.

## Umzug auf einen zweiten LoxBerry

Zwei Knöpfe im Reiter Einstellungen: sichern und zurückspielen. Die Datei
enthält **das Aktionstoken dieser Anlage** — ohne es stünden nach dem
Zurückspielen alle Felder richtig, und der Miniserver käme trotzdem nicht
heran. Sie ist deshalb wie ein Passwort zu behandeln.

Benutzername und Passwort der Sensorquelle kommen **nur mit gesetztem Haken**
mit; dann steht das Passwort im Klartext in der Datei, und der Kopf der Datei
sagt das auch. Beim Zurückspielen landen sie in `geheim.json`, **nicht** in der
Konfigurationsdatei. Enthält eine Sicherung keine Zugangsdaten, werden
vorhandene auf dem Zielsystem **nicht** gelöscht — und die Oberfläche sagt, dass
sie fehlen.

## VOC

Nicht enthalten — anders als CO₂, das seit 0.10.0 als dritter Pfad je Raum
gelesen wird. Sobald jemand VOC-Werte liefert, ist die generische JSON-Quelle
der richtige Ort dafür; erfundene Felder ohne Fühler helfen niemandem.

## Installation

LoxBerry → Plugin-Verwaltung → Zip-Datei hochladen. Danach in der
Plugin-Oberfläche:

1. Breiten- und Längengrad eintragen.
2. Adresse der Sensorquelle und je Raum die beiden Pfade.
3. Speichern, dann „Jetzt abrufen“.

**Schritt 2 geht auch von selbst**, wenn die Fühler schon in Loxone stehen:
ganz oben im Reiter *Einstellungen* holt „Räume vom Miniserver holen“ die
Raumliste und schlägt je Raum Temperatur- und Feuchtebaustein vor.
Zugeordnet wird über den **Raum**, nicht über den Namen. Der erste Knopf
schreibt nichts.

Steht in einem Raum mehr als ein Baustein zur Wahl, wird er **übersprungen
und genannt** — welcher der richtige ist, kann das Plugin nicht wissen. In
solchen Fällen trägt man in *Nur aus dieser Kategorie* einen Teil des
Kategorienamens ein (an einer Shelly-Anlage etwa `Shelly`) und holt die
Liste erneut. Ebenso genannt wird, was **nicht mehr hineinpasst**: die
Tabelle führt zwölf Zeilen, und belegte bleiben belegt.

### Zugangsdaten

Der Assistent legt Benutzer und Passwort des Miniservers in `geheim.json`
ab. Sie gehen **nur an Wirte, die auch Fühler dieser Anlage tragen** — an
die Adressen der Raumquellen und an den Miniserver selbst. Eine frei
eingetragene Außenquelle auf einem fremden Rechner bekommt sie nicht; das
Protokoll sagt einmal je Stunde, dass sie zurückgehalten wurden.

Der Abruf läuft danach alle fünf Minuten über Cron; ein Dauerdienst ist nicht
nötig, Raumklima ändert sich langsam.

## Lizenz

Siehe `LICENSE`.
