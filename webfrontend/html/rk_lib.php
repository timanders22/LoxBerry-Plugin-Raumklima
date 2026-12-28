<?php
/**
 * Raumklima - gemeinsame Bibliothek
 *
 * Liegt unter webfrontend/html/, weil der Miniserver-Endpunkt sie ebenso
 * braucht wie die Oberflaeche und der Abrufdienst.
 *
 * Die Rechnung selbst steht in rk_klima.php daneben - ohne Netz, ohne
 * Dateien und deshalb vollstaendig pruefbar. Hier steht nur, woher die
 * Zahlen kommen und wohin sie gehen.
 *
 * ------------------------------------------------------------------
 * Warum das Plugin keine eigene Sensorik kennt
 * ------------------------------------------------------------------
 *
 * Temperatur und Feuchte misst jeder anders: Ecowitt, Shelly, Zigbee ueber
 * einen Gateway, Loxone selbst, ein eigenes Skript. Ein Plugin, das sich
 * auf eine Marke festlegt, ist fuer alle anderen wertlos.
 *
 * Deshalb nimmt dieses Plugin die Werte auf dem kleinsten gemeinsamen
 * Nenner entgegen: **eine Adresse, die JSON liefert, und ein Pfad darin.**
 * Das kann eine Gateway-Adresse im Heimnetz sein, der Endpunkt eines
 * anderen LoxBerry-Plugins oder eine selbst gebaute Datei. Wer alle Raeume
 * in einer Antwort hat, traegt die Adresse einmal oben ein und je Raum nur
 * die beiden Pfade.
 *
 * Fuer Loxone-Nutzer gibt es zusaetzlich den Weg ueber den Miniserver:
 * dessen /jdev/sps/io/<Name>/all liefert JSON, und die Zugangsdaten stehen
 * in der Geheimnisdatei mit 0600.
 *
 * Praefix 'rk_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

/* Der HTML-Maskierer. Steht hier, damit ihn Oberflaeche und Endpunkt aus
 * derselben Quelle haben. */
if (!function_exists('rk_e')) {
    function rk_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

require_once __DIR__ . '/rk_klima.php';
/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php, Nr. 36 b; seit 0.11.22 Stamm 1.2.1
 * mit weiteren Ausgabezielen, rk_mit_zielen(), Welle Mehrfach-Ziele).
 * Liegt neben dieser Datei; sie schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.11.45)
/* Gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, seit 0.11.36): "Einstellungen
 * sichern" und "Einstellungen zurueckspielen" verhalten sich in allen Plugins des Hauses gleich. Liegt neben
 * dieser Datei und schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.11.45, Regeln/07)
require_once __DIR__ . '/ms_tls.php';
require_once __DIR__ . '/gesund.php';

/** Wie viele Raeume die Oberflaeche fuehrt. */
define('RK_RAEUME', 12);

/* Mindestabstand fuer ?aktion=abrufen am Endpunkt, in Sekunden. Ein
 * virtueller Ausgang hat keinen Takt; am Geraet gemessen (06.09.2026)
 * loesten drei Aufrufe in 0,6 s drei volle Laeufe aus, jeder mit 68
 * Datagrammen ans Gateway. Gebremst wird nur dieser Weg - der Cron und
 * die Knoepfe der Oberflaeche nicht. */
define('RK_ABRUF_MINDESTABSTAND', 60);

/* Pause zwischen zwei Datagrammen an den UDP-Eingang des Gateways, in
 * Mikrosekunden. Der Eingang verwirft unter Last stumm (Regeln/07,
 * gemessen 13.09.2026: ohne Pause 0-6 von 90 angekommen, mit 5 ms alle
 * 90). Bei 68 Themen sind das 0,34 s je Lauf. */
define('RK_UDP_PAUSE_US', 5000);

/* M7 (Durchgang 01.10.2026, Entscheidung Nr. 26): nur geaenderte Werte senden,
 * den vollen Satz alle 30 Minuten. Bei 12 Raeumen gingen bis 0.11.13 je Lauf
 * 625 Datagramme hinaus, 602 davon unveraendert (gemessen, Bericht mqtt M7) -
 * rund 99 s Arbeit fuer das Gateway V1 je fuenf Minuten. */
define('RK_MQTT_VOLLSATZ_S', 1800);

/* Gruppe 3 / MQTT (0.11.21): Platzhalter fuer einen FEHLENDEN Wert mit Vorzeichen (Temperaturen, Taupunkte,
 * Abstaende, Trends) - ueber MQTT und in der Antwortzeile; ohne Vorzeichen gilt -1. Siehe rk_feld_fehlt(). */
define('RK_FEHLT_VORZEICHEN', -999);

/* Groesste Antwort, die eine Quelle liefern darf. Ein Fuehler antwortet mit
 * einigen hundert Byte, der groesste bekannte Umschlag (Shelly.GetStatus)
 * mit knapp 8 kB. Zwei Megabyte sind das Hundertfache davon und bleiben
 * weit unter jedem memory_limit; was darueber kommt, ist kein Messwert
 * mehr. Siehe die Begruendung in rk_holen(). */
define('RK_ANTWORT_MAX', 2 * 1024 * 1024);

/**
 * Ein GESAMTBUDGET fuer einen Abruf, in Sekunden.
 *
 * Die Schranken in rk_holen() gelten je Abruf (12 s, davon 6 s fuer den
 * Verbindungsaufbau). Ein voll besetzter Aufbau macht zwoelf Raeume mal
 * zwei Adressen plus die Aussenquelle = 25 Abrufe nacheinander;
 * rechnerisch 300 s - und genau 300 s stehen als PollingTime in der
 * erzeugten Vorlage und als Untergrenze des Taktes. Der naechste Cron-Lauf
 * ueberholte den vorigen also im schlimmsten Fall.
 *
 * Deshalb fuehrt rk_abrufen() seit 0.11.3 eine Frist mit. Wer sie
 * ueberschreitet, fragt nicht weiter, sondern meldet ZEIT_ABGELAUFEN -
 * ein fehlender Wert ist eine Auskunft, ein haengender Lauf keine.
 */
function rk_frist($setzen = null)
{
    static $bis = 0;
    if ($setzen !== null) { $bis = (int) $setzen; }
    return $bis;
}

/** Wie viele Sekunden bleiben? 0 heisst: keine Frist gesetzt. */
function rk_frist_rest()
{
    $bis = rk_frist();
    if ($bis <= 0) { return 0; }
    return $bis - time();
}

/**
 * Die Zeitzone, in der dieses Plugin rechnet.
 *
 * Ohne `date.timezone` in der php.ini rechnet PHP in UTC, und die
 * Umgebungsvariable TZ liest es seit 5.4 nicht mehr. Bis 0.11.2 setzte
 * das Plugin nichts - damit standen alle Protokollzeitstempel gegen das
 * LoxBerry-Systemprotokoll verschoben, der Tageswechsel der .kaputt-Kopie
 * fiel auf 02:00 Ortszeit, und eine Ruhezeit 22:00-06:00 wirkte von 00:00
 * bis 08:00. Der Kommentar in rk_klima.php behauptete das Gegenteil.
 *
 * Reihenfolge: was das Betriebssystem sagt (auf Debian /etc/timezone,
 * und genau dort landet die Einstellung aus der LoxBerry-Oberflaeche).
 * Sonst die php.ini. PHP 8 fuehrt dort UTC als VORGABE, nicht als
 * Entscheidung - wer die ini zuerst fragte, laese auf einem LoxBerry 4
 * mit Debian 13 nie die Systemzone.
 * Sonst UTC - und dann steht es so im Reiter Test, statt geraten zu
 * werden. Ein ungueltiger Name wird abgewiesen, nicht gesetzt.
 */
function rk_zeitzone()
{
    static $z = null;
    if ($z !== null) { return $z; }
    $z = rk_zeitzone_system();
    if ($z === '') { $z = trim((string) ini_get('date.timezone')); }
    if ($z === '' || !in_array($z, timezone_identifiers_list(), true)) {
        $z = 'UTC';
    }
    return $z;
}

/** Die Zone des Betriebssystems, oder '' wenn keine lesbar ist. */
function rk_zeitzone_system()
{
    if (!@is_readable('/etc/timezone')) { return ''; }
    $t = trim((string) @file_get_contents('/etc/timezone'));
    if ($t === '' || !in_array($t, timezone_identifiers_list(), true)) { return ''; }
    return $t;
}

/** Woher die Zeitzone stammt - fuer den Reiter Test. */
function rk_zeitzone_quelle()
{
    if (rk_zeitzone_system() !== '') { return '/etc/timezone'; }
    $i = trim((string) ini_get('date.timezone'));
    if ($i !== '' && in_array($i, timezone_identifiers_list(), true)) { return 'php.ini'; }
    return 'Rueckfall UTC';
}

date_default_timezone_set(rk_zeitzone());


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json traegt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer abfangen muss).
 *
 * general.json ist die entscheidende Bedingung (Regeln/06; der Anlass war
 * diese Linie am 05.09.2026). Bis 0.11.10 genuegten hier config/plugins und
 * webfrontend - in einem fremden Baum ohne general.json wurde der Baum zur
 * Wurzel (in WSL gemessen, Pruefung-Raumklima-0.11.11, Faelle W7 und W9).
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und DANACH NICHTS MEHR.
 *
 * Bis 0.11.10 stand hier als dritte Stufe ein fest verdrahteter Systempfad
 * (das Heimatverzeichnis des Benutzers loxberry), an zwei Stellen: in
 * rk_paths() und in rk_t(). Er macht jede Suche wirkungslos: ein Archiv ohne
 * Wurzel nahm damit die Anlage unter diesem Pfad, und der Abruf schrieb dort
 * stand.json (in WSL gemessen, Pruefung-Raumklima-0.11.11, Fall T5). Bauart
 * tb_lbhome() aus Spotpreis-Tibber 0.9.19.
 *
 * Ein gesetztes LBHOMEDIR gilt mit config/plugins UND data/plugins darunter -
 * general.json wird hier nicht verlangt, damit Attrappen ohne sie
 * (Werkzeuge/lb) weiter tragen. Rueckgabe '' heisst "keine Wurzel"; jeder
 * Aufrufer muss das abfangen. */
function rk_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

function rk_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = rk_lbhome();
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und hat Vorrang.
     * Der feste Name greift nur, wo der ermittelte nachweislich kein
     * Plugin-Ordner sein kann - aus dem ausgepackten Archiv heraus heisst
     * er 'html'. Haengt LoxBerry bei einer Zweitinstallation einen Zaehler
     * an (raumklima_01), zeigten sonst beide auf dieselbe Konfiguration.
     * Von LBPPLUGINDIR zaehlt nur der letzte Pfadteil, und die Namen, die
     * nachweislich kein Pluginordner sind, gelten auch dort nicht (Bauart
     * tb_paths(), Spotpreis-Tibber 0.9.19). */
    $dir = basename(dirname(__FILE__));
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '/', 'html', 'bin', 'plugins'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif ($dir === '' || $dir === '.' || $dir === '/' || $dir === 'html' || $dir === 'plugins') {
        $dir = 'raumklima';
    }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek
     * dort installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>,
     * physisch verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich
     * nennt ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge
     * mit ihrer Attrappe, und so ruft die Deinstallation den Abruf). Sonst
     * ist das ein ausgepacktes Archiv oder ein Pruefordner: alles bleibt in
     * dessen eigenem Ordner, und bin/raumklima_abruf.php steigt aus
     * (rk_keine_wurzel_abbruch()).
     *
     * Bis 0.11.10 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel,
     * mit $LBHOMEDIR allein (am Geraet steht es in /etc/environment) ebenso:
     * der Abruf schrieb stand.json der Anlage, die Oberflaeche legte dort ein
     * Aktionstoken an, und der Endpunkt nahm das Token der Anlage an (in WSL
     * gemessen, Pruefung-Raumklima-0.11.11, Faelle A1, A3, A4, A5). */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home !== '') {
        $p = array(
            'home'      => $home,
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/raumklima.json',
            'geheim'    => $home . '/config/plugins/' . $dir . '/geheim.json',
            'sicherung_geheim' => $home . '/config/plugins/' . $dir . '.backup.geheim.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/raumklima.log',
            /* Die Marke "Aktualisierung laeuft" liegt NEBEN dem Datenordner:
             * purge_installation raeumt den Ordner beim Upgrade ab. */
            'marke'     => $home . '/data/plugins/' . $dir . '.upgrade_laeuft',
            'archiv'    => '',
        );
    } else {
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home' => '', 'plugin' => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/raumklima.json',
            'geheim'    => $basis . '/config/geheim.json',
            'sicherung_geheim' => $basis . '/config/raumklima.backup.geheim.json',
            'sicherung' => $basis . '/config/raumklima.backup.json',
            'datadir'   => $basis . '/data',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/raumklima.log',
            'marke'     => '',
            // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
            // liegt (Archivmodus) - fuer die Meldung; sonst leer.
            'archiv'    => $gefunden,
        );
    }
    return $p;
}

/* Fuer bin/raumklima_abruf.php: ohne Wurzel oder aus einem Archiv nichts
 * holen, nichts senden, nichts schreiben - eine Meldung auf stderr und
 * Rueckgabewert 1. Der Aufruf steht dort VOR allem, was schreibt; nur
 * --selbsttest (reine Rechnung, schreibt nichts) laeuft davor. Bauart
 * tb_keine_wurzel_abbruch() aus Spotpreis-Tibber 0.9.19. */
function rk_keine_wurzel_abbruch($programm)
{
    $p = rk_paths();
    if ($p['home'] !== '') { return; }
    if ($p['archiv'] !== '') {
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde nichts geholt, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das Programm aus ' . $p['archiv'] . '/bin/plugins/<ordner> aufrufen' . "\n"
            . 'oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . ' traegt kein' . "\n"
        . 'Verzeichnis config/plugins, data/plugins und config/system/general.json.' . "\n"
        . 'Es wurde nichts geholt, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

/**
 * Laeuft gerade eine Aktualisierung? Dann setzt jeder Abruf aus.
 *
 * Zwischen dem Kopieren der neuen Dateien und postinstall.sh liegt fast eine
 * Minute (Regeln/06, am Geraet gemessen), und der Takt laeuft in dieser Zeit.
 * purge_installation hat data/plugins/<ordner>/ dann schon geleert: ein
 * Abruf legte eine frische verlauf.json an, postinstall.sh sah "Verlauf hat
 * Inhalt" und loeschte die Rettung - Nassstunden, Lueftungserfolg und
 * Feuchteeintrag waren weg (in WSL gemessen, Pruefung-Raumklima-0.11.11,
 * Faelle Z1 und Z2). preupgrade.sh legt deshalb als Erstes die Marke
 * data/plugins/<ordner>.upgrade_laeuft mit der Unixzeit an; postinstall.sh
 * wertet sie aus und entfernt sie, uninstall/uninstall raeumt sie weg.
 *
 * Sie gilt, wenn ihr Inhalt eine Zahl ist und hoechstens 3600 s zurueck bzw.
 * 300 s voraus liegt (eine nachgestellte Uhr; Bauart Sprachsteuerung 0.11.9,
 * Govee 0.9.20). Aelter, weiter voraus oder keine Zahl: sie gilt nicht - eine
 * abgebrochene Installation darf das Plugin nicht fuer immer stilllegen. Der
 * Inhalt wird nur mit preg_match geprueft und nie ausgewertet. Ohne lesbare
 * Uhr gilt eine liegende Marke (der Schutz faellt geschlossen aus).
 */
function rk_upgrade_laeuft()
{
    $p = rk_paths();
    if ($p['marke'] === '' || !is_file($p['marke'])) { return false; }
    $jetzt = time();
    if (!is_int($jetzt) || $jetzt <= 0) { return true; }
    $seit = trim((string) @file_get_contents($p['marke']));
    if (!preg_match('/^[0-9]{1,12}$/', $seit)) { return false; }
    $alter = $jetzt - (int) $seit;
    return $alter >= -300 && $alter < 3600;
}

/* ==================================================================
 * Konfiguration
 * ================================================================== */

function rk_raum_vorgabe()
{
    return array(
        'name'     => '',
        'quelle'   => '',    // leer = die gemeinsame Adresse benutzen
        /* Eine ZWEITE Adresse, nur fuer die Feuchte.
         *
         * Bis 0.11.1 hatte ein Raum genau eine Adresse, und beide Pfade
         * gingen in dieselbe Antwort. Beim Miniserver geht das nicht: dort
         * ist jeder Baustein eine eigene Adresse
         * (jdev/sps/io/<uuid>/all), und Temperatur und Feuchte sind zwei
         * Bausteine. Leer heisst weiterhin "dieselbe wie fuer die
         * Temperatur" - fuer jede Quelle, die alles in einer Antwort
         * liefert, aendert sich damit nichts. */
        'quelle_rf' => '',
        'pfad_t'   => '',
        'pfad_rf'  => '',
        'frsi'     => 0.70,  // Temperaturfaktor der kaeltesten Stelle
        'soll_min' => 40,    // Zielkorridor der Raumfeuchte in Prozent
        'soll_max' => 60,
        'art'      => 'aussen',  // aussen | keller | innen
        'erd_t'    => 12.0,      // Erdreichtemperatur, nur bei art=keller
        'einheit_t'  => 'C',     // C | F
        'einheit_rf' => 'proz',  // proz (0-100) | anteil (0-1)
        'volumen'    => 0,       // m3, 0 = unbekannt (dann keine Kosten)
        'fenster'    => 'stoss', // kipp | stoss | quer
        't_soll'     => 0,       // Zieltemperatur zum Kuehlen, 0 = aus
        'pfad_co2'   => '',      // dritter, freiwilliger Pfad
        'co2_max'    => 1000,    // ppm, ab hier lueften; 0 = aus
        'pfad_fenster' => '',    // Fensterkontakt, z. B. aus dem Miniserver
        /* ---- Neu in 0.11.0, alle ab Werk AUS ----
         * Eine neue Funktion, die ab Werk anlaeuft, erreicht jede bestehende
         * Anlage beim naechsten Update - und schaltet dort ungefragt. */
        'pfad_zuluft' => '',     // fuenfter Pfad: Zuluft der Lueftungsanlage
        'wrg_eta'    => 0,       // Rueckwaermzahl der Anlage in %, 0 = aus
        'wasser_g'   => 0,       // Waeschemenge in Gramm Wasser, 0 = aus
        'ruhe_von'   => '',      // Ruhezeit "HH:MM", leer = keine
        'ruhe_bis'   => '',
        /* Wie viele Menschen halten sich ueblicherweise in diesem Raum auf?
         * 0 = keine Angabe. Ohne sie laesst sich der CO2-Verlauf nicht
         * rechnen, und eine geratene Zahl waere schlimmer als keine. */
        'personen'   => 0,
        /* ---- Neu in 0.11.40 (Haus-Themen, Entscheidungen des Hausherrn 21.11.2026) ----
         * ansage: nennt die Ansage diesen Raum? AB WERK AN - bestehende Raeume behalten ihr Verhalten.
         * quelle_art: 'adresse' (wie bisher: Adresse, Miniserver) | 'haus' (haus/klima/<haus_name>/..., ab Werk nicht).
         * sonne_raum: <raum> der Fensterbilanz unter haus/sonne/raum/ - nur ein Hinweis, '' = keiner. */
        'ansage'     => 1,
        'quelle_art' => 'adresse',
        'haus_name'  => '',
        'sonne_raum' => '',
    );
}

function rk_vorgaben()
{
    return array(
        'raeume'      => array(),
        'quelle'      => '',        // gemeinsame Adresse fuer alle Raeume
        'takt'        => 300,       // Sekunden zwischen zwei Abrufen (Cron laeuft alle 300)
        // Aussenwerte
        'aussen_art'  => 'meteo',   // meteo | eigen
        /* Kein Standort ab Werk (seit 0.11.7). Bis 0.11.6 stand hier eine
         * Stadtmitte als Vorgabe - ohne eingetragenen Standort holte das
         * Plugin damit still das Wetter einer fremden Stadt. Leer heisst jetzt:
         * kein Wetterabruf, und die Meldung KEIN_STANDORT sagt es. */
        'breite'      => '',
        'laenge'      => '',
        'aussen_quelle' => '',
        'aussen_t'    => '',
        'aussen_rf'   => '',
        // Bewertung
        'mindest'     => 0.5,       // g/m3 Unterschied, ab dem Lueften lohnt
        't_min'       => -5,        // Grad, unter denen nicht mehr empfohlen wird
        'af_unter'    => 0.0,       // g/m3, darunter ist es zu trocken; 0 = aus
        'vorschau'    => 12,        // Stunden, die in die Zukunft gesehen wird
        'steht_min'   => 60,        // Minuten ohne Wertaenderung = Fuehler steht; 0 = aus
        'aussen_einheit_t'  => 'C',
        'aussen_einheit_rf' => 'proz',
        'hyst'        => 0.5,       // Ausschaltschwelle als Anteil von mindest
        'dauer_min'   => 10,        // Minuten, die eine Empfehlung mindestens steht
        'regen_max'   => 0.5,       // mm je Stunde, darueber nicht lueften; 0 = aus
        'kuehl_spanne' => 1.0,      // Kelvin, ab denen Kuehlen zaehlt
        'verlauf_ein' => 1,         // Verlaufsspeicher fuehren
        /* ---- Neu in 0.11.0 ----
         * wind_max und zwang_std stehen ab Werk auf 0, sind also AUS: beide
         * schalten, und was schaltet, wird nicht ungefragt eingeschaltet.
         * Die uebrigen sind Grenzen fuer Auskuenfte, die es vorher gar nicht
         * gab - sie koennen nichts abschalten, was heute laeuft.
         *
         * Eine Ausnahme mit Ansage ist co2_t_min: sie NIMMT etwas weg (CO2
         * oeffnet unter -15 Grad nicht mehr). Gemessen am 28.08.2026 oeffnete
         * der CO2-Grund das Fenster bei -18 Grad, weil er an der
         * Kaeltepruefung vorbeilief. Wer das ausdruecklich will, setzt die
         * Grenze herunter; -30 schaltet sie ganz ab. */
        'wind_max'    => 0.0,       // km/h, darueber nicht lueften; 0 = aus
        'wand_abstand' => 1.0,      // K Sicherheitsabstand zum Wandtaupunkt
        'schwuel_x'   => 11.5,      // g/kg, ab hier gilt Luft als schwuel
        'co2_t_min'   => -15.0,     // Grad, darunter oeffnet CO2 nicht mehr
        'zwang_std'   => 0,         // Stunden ohne Empfehlung; 0 = aus
        'vl_zuschlag' => 1.0,       // K ueber dem Taupunkt fuer VLMIN
        'kuehlfrei_ein' => 3.0,     // K Taupunktabstand, ab dem freigegeben wird
        'kuehlfrei_aus' => 2.0,     // K, darunter wird wieder gesperrt
        'heizgrenze'  => 15.0,      // Grad gleitendes Aussenmittel
        'trend_min'   => 60,        // Minuten Fenster fuer den Feuchtetrend
        /* CO2-Ausstoss je Person und Stunde. Schlafend rund 13 l/h, sitzend
         * rund 17, bei leichter Arbeit rund 25 - eine EINSTELLUNG, keine
         * Messung. Und die Aussenkonzentration, gegen die gerechnet wird;
         * 420 ppm ist der heutige Wert der freien Atmosphaere. */
        'co2_ltr'     => 17.0,
        'co2_aussen'  => 420.0,
        /* Welchen Miniserver der Einrichtungs-Assistent fragt. Leer = den
         * ersten, den LoxBerry kennt. Adresse und Zugangsdaten stehen in
         * dessen general.json; niemand traegt sie ein zweites Mal ein. */
        'ms_nr'       => '',
        // MQTT und Endpunkt
        'mqtt_ein'    => 1,
        'mqtt_topic'  => 'raumklima',
        'aktionstoken' => '',
        /* ---- Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.11.15) ----
         * Ab Werk AN seit 0.11.23: ansage_werk_block() traegt die Ausgabeart des Stamms (ansage_werk_modus(),
         * gemessen 21.11.2026: 'musicserver'), bis 0.11.22 stand hier 'aus'. Die beiden Anlaesse sind ab Werk
         * angehakt. (0.11.40, fremder Pruefer A7: Kommentar an den Code angeglichen.) */
        'tts'             => ansage_werk_block(),
        'ansage_lueften'  => 1,
        'ansage_schimmel' => 1,
        'meldung'         => meld_vorgaben(rk_meld_anlaesse(), rk_meld_haken_vorgabe()),     // 0.11.45: Meldungen an SignalBot, ab Werk aus
        /* Ruhezeit der Ansagen (seit 08.10.2026), HH:MM; ab Werk leer = keine. */
        'ansage_ruhe_von' => '',
        'ansage_ruhe_bis' => '',
        /* 0.11.29: die beiden Schluessel des Sprachmoduls (Regeln "Wann gesprochen wird", Herkunft uebernommener
         * Sprechtoken). Bis 0.11.28 fehlten sie hier: das Formular und rk_ansage_token_pflegen() schrieben sie in
         * raumklima.json, aber "Einstellungen sichern" liess ansage_regeln weg, weil rk_sicherung_bauen() nur
         * Vorgabenschluessel ausgibt (gemessen 07.11.2026). Bauart Saugroboter 1.1.33 / Pumpenwacht 1.0.16. */
        'ansage_regeln'   => ansage_regeln_vorgaben(),
        'ansage_token_herkunft' => array(),
        /* ---- Neu in 0.11.40 (Haus-Themen), alle AB WERK AUS ----
         * aussen_haus_name: <name> unter haus/wetter, gilt nur mit aussen_art 'haus'.
         * sonne_ein: die Sonnenlast der Fensterbilanz je Raum lesen und als Hinweis zeigen.
         * haus_raumklima_ein: Anbieter haus/raumklima/... (wirkt nur mit mqtt_ein). */
        'aussen_haus_name'   => '',
        'sonne_ein'          => 0,
        'haus_raumklima_ein' => 0,
        'schaubild'          => schaubild_vorgaben(),
    );
}

/**
 * Was ist ein zulaessiger Wert? An EINER Stelle - fuer das Formular UND
 * fuer die Sicherungsdatei.
 *
 * Bis 0.10.1 gab es darueber zwei Wahrheiten. Das Formular prueft streng
 * (Zahlenbereiche, Adressen mit http, ein MQTT-Thema ohne Filterzeichen),
 * die Sicherungsdatei uebernahm jeden Wert ungeprueft:
 *
 *     rk_sicherung_lesen():  $neu[$k] = $w;
 *
 * Gemessen am 28.08.2026, beide PHP-Fassungen:
 *
 *   "mqtt_topic": "raumklima/#"   Formular: FEHLER.THEMA   Sicherung: uebernommen
 *   "quelle": "file:///etc/passwd" Formular: FEHLER.ADRESSE Sicherung: uebernommen
 *   "raeume": 5                    -                        Sicherung: uebernommen
 *   "aktionstoken": {"x":1}        -                        Sicherung: uebernommen
 *
 * Und die WIRKUNG, mit einem eigenen Horcher am UDP-Eingang des Gateways
 * gemessen: aus dem Thema mit Filterzeichen wurde woertlich
 * `publish raumklima/#/ok 1`. Ein Thema mit # in der Mitte trifft kein Abo -
 * der ganze MQTT-Weg fiel STILL aus, und rk_mqtt_senden() meldete true.
 * Mit einem Zeilenumbruch im Thema wird es schlimmer: das Gateway liest
 * zeilenweise, und aus einem Satz werden zwei. rk_mqtt_wert_saeubern()
 * saeubert den WERT, nicht das THEMA.
 *
 * Der Aktionstoken als Feld ergab `trim((string) $feld)` = 'Array', und
 * `hash_equals('Array','Array')` ist wahr: der Endpunkt stand danach mit
 * einem geratenen Wort offen. Ueber einen echten Webserver gemessen,
 * HTTP 200 statt 403.
 *
 * Rueckgabe: array($wert, '') bei Erfolg, array(null, 'Sprachschluessel')
 * mit den Angaben fuer sprintf sonst.
 */
function rk_wert_pruefen($schluessel, $wert)
{
    $regeln = rk_wert_regeln();
    if (!isset($regeln[$schluessel])) {
        return array(null, 'EINST.SICH_FREMD');
    }
    return rk_regel_pruefen($regeln[$schluessel], $wert);
}

/**
 * Die Regeln je Einstellung - an EINER Stelle fuer Formular, Sicherung und X-3.
 * zahl: von, bis, ganz, leer erlaubt | wahl: Liste | adr | thema | text |
 * flag | token | zugang | raeume. Angewandt von rk_regel_pruefen().
 */
function rk_wert_regeln()
{
    static $regeln = null;
    if ($regeln === null) {
        $regeln = array(
            'takt'          => array('zahl', 300, 3600, true),
            'mindest'       => array('zahl', 0.0, 10.0, false),
            't_min'         => array('zahl', -30.0, 30.0, false),
            'af_unter'      => array('zahl', 0.0, 20.0, false),
            'vorschau'      => array('zahl', 1, 48, true),
            'steht_min'     => array('zahl', 0, 1440, true),
            'hyst'          => array('zahl', 0.0, 1.0, false),
            'dauer_min'     => array('zahl', 0, 120, true),
            'regen_max'     => array('zahl', 0.0, 20.0, false),
            'kuehl_spanne'  => array('zahl', 0.1, 10.0, false),
            'wind_max'      => array('zahl', 0.0, 200.0, false),
            'wand_abstand'  => array('zahl', 0.0, 10.0, false),
            'schwuel_x'     => array('zahl', 1.0, 30.0, false),
            'co2_t_min'     => array('zahl', -30.0, 30.0, false),
            'zwang_std'     => array('zahl', 0, 48, true),
            'vl_zuschlag'   => array('zahl', 0.0, 10.0, false),
            'kuehlfrei_ein' => array('zahl', 0.0, 20.0, false),
            'kuehlfrei_aus' => array('zahl', 0.0, 20.0, false),
            'heizgrenze'    => array('zahl', 0.0, 30.0, false),
            'trend_min'     => array('zahl', 10, 720, true),
            'co2_ltr'       => array('zahl', 1.0, 60.0, false),
            'co2_aussen'    => array('zahl', 300.0, 800.0, false),
            // Fuenftes Feld: leer erlaubt (seit 0.11.7 - kein Standort).
            'breite'        => array('zahl', -90.0, 90.0, false, true),
            'laenge'        => array('zahl', -180.0, 180.0, false, true),
            'aussen_art'    => array('wahl', array('meteo', 'eigen', 'haus')),     // 0.11.40: 'haus' (haus/wetter)
            'aussen_einheit_t'  => array('wahl', array('C', 'F')),
            'aussen_einheit_rf' => array('wahl', array('proz', 'anteil')),
            'quelle'        => array('adr'),
            'aussen_quelle' => array('adr'),
            'aussen_t'      => array('text'),
            'aussen_rf'     => array('text'),
            'mqtt_topic'    => array('thema'),
            'mqtt_ein'      => array('flag'),
            'verlauf_ein'   => array('flag'),
            'aktionstoken'  => array('token'),
            'raeume'        => array('raeume'),
            'zugang'        => array('zugang'),
            'ms_nr'         => array('text'),
            'ansage_lueften'  => array('flag'),
            'ansage_schimmel' => array('flag'),
            'ansage_ruhe_von' => array('zeit'),
            'ansage_ruhe_bis' => array('zeit'),
            /* 0.11.40 (Haus-Themen) */
            'aussen_haus_name'   => array('hausname', 'wetter'),
            'sonne_ein'          => array('flag'),
            'haus_raumklima_ein' => array('flag'),
        );
    }
    return $regeln;
}

/**
 * Eine Regel auf einen Wert anwenden - fuer Formular, Sicherung und X-3
 * (Durchgang 01.10.2026, C7 und U3).
 *
 * Seit dem Durchgang wird nichts mehr still zurechtgebogen (Entscheidungen
 * Nr. 16 und 19): eine Ganzzahl mit Nachkommastellen, ein leeres Pflichtfeld,
 * Anfuehrungs- oder Steuerzeichen, ein leeres MQTT-Thema und ein unbekannter
 * Auswahlwert sind Beanstandungen. Still bleiben nur Leerraum am Rand und die
 * Kleinschreibung des Themas. Bis 0.11.13 wurde gerundet (600.4 -> 600),
 * wurden Zeichen entfernt (Wohn "Zimmer" -> Wohn Zimmer), und ein leeres Thema
 * wurde zu 'raumklima' - jedes MQTT-Abo in Loxone blieb danach stumm
 * (gemessen, Bericht oberflaeche Nr. 3). Die Raumfelder einer Sicherung
 * gingen ganz ungeprueft durch und wurden erst beim Lesen still geklemmt
 * (Bericht code Nr. 7: eine Ruhezeit 25:99 verschwand ohne Meldung).
 *
 * Rueckgabe: array(Wert, '') bei Erfolg, array(null, 'FEHLER.<grund>') sonst;
 * bei 'raeume' im Fehlerfall als drittes Element array(Raumnummer, Feld).
 */
function rk_regel_pruefen($r, $wert)
{
    switch ($r[0]) {
        case 'zahl':
            if (is_bool($wert) || is_array($wert) || is_object($wert) || $wert === null) {
                return array(null, 'FEHLER.KEINE_ZAHL');
            }
            $s = str_replace(',', '.', trim((string) $wert));
            if ($s === '' && !empty($r[4])) { return array('', ''); }
            if ($s === '') { return array(null, 'FEHLER.LEER'); }
            if (!is_numeric($s)) { return array(null, 'FEHLER.KEINE_ZAHL'); }
            $f = (float) $s;
            if (!is_finite($f)) { return array(null, 'FEHLER.KEINE_ZAHL'); }
            /* Eine Ganzzahl mit Nachkommastellen wird beanstandet, nicht gerundet. */
            if ($r[3] && abs($f - round($f)) > 1e-9) { return array(null, 'FEHLER.GANZZAHL'); }
            $w = $r[3] ? (int) round($f) : $f;
            if ($w < $r[1] || $w > $r[2]) { return array(null, 'FEHLER.AUSSERHALB'); }
            return array($w, '');
        case 'wahl':
            if (!is_string($wert) || !in_array($wert, $r[1], true)) {
                return array(null, 'FEHLER.UNBEKANNT');
            }
            return array($wert, '');
        case 'adr':
            if (!is_string($wert)) { return array(null, 'FEHLER.ADRESSE'); }
            $s = trim($wert);
            if ($s === '') { return array('', ''); }
            if (rk_zeichen_unzulaessig($s)) { return array(null, 'FEHLER.ZEICHEN'); }
            if (!preg_match('#^https?://#i', $s)) { return array(null, 'FEHLER.ADRESSE'); }
            return array($s, '');
        case 'thema':
            if (!is_string($wert)) { return array(null, 'FEHLER.THEMA'); }
            /* Leerraum am Rand und Grossbuchstaben bleiben still - alles andere
             * ist eine Beanstandung, auch ein leeres Feld. */
            $s = trim(strtolower(trim($wert)), '/');
            if ($s === '') { return array(null, 'FEHLER.THEMA_LEER'); }
            /* + und # sind Filterzeichen und als Ziel unbrauchbar. */
            if (!preg_match('#^[a-z0-9_\-/]+$#', $s)) { return array(null, 'FEHLER.THEMA'); }
            return array($s, '');
        case 'text':
            if (!is_string($wert)) { return array(null, 'FEHLER.UNBEKANNT'); }
            $s = trim($wert);
            if (rk_zeichen_unzulaessig($s)) { return array(null, 'FEHLER.ZEICHEN'); }
            return array($s, '');
        case 'hausname':
            /* 0.11.40: ein <name> der Haus-Themen - genau in der Form der Namensregel, nie zurechtgebogen. */
            if (!is_string($wert)) { return array(null, 'FEHLER.HAUSNAME'); }
            $s = trim($wert);
            if ($s === '') { return array('', ''); }
            if (!rk_haus_name_ok($s, isset($r[1]) ? $r[1] : 'klima')) { return array(null, 'FEHLER.HAUSNAME'); }
            return array($s, '');
        case 'zeit':
            if (!is_string($wert)) { return array(null, 'FEHLER.ZEIT'); }
            $s = trim($wert);
            if ($s === '') { return array('', ''); }
            if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $s)) { return array(null, 'FEHLER.ZEIT'); }
            return array($s, '');
        case 'flag':
            if (!in_array($wert, array(0, 1, true, false, '0', '1'), true)) {
                return array(null, 'FEHLER.UNBEKANNT');
            }
            return array(empty($wert) ? 0 : 1, '');
        case 'token':
            if (!is_string($wert)) { return array(null, 'FEHLER.TOKEN'); }
            $s = trim($wert);
            if ($s === '') { return array('', ''); }
            if (!preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $s)) {
                return array(null, 'FEHLER.TOKEN');
            }
            return array($s, '');
        case 'zugang':
            /* Genau zwei Schluessel, beide Zeichenketten, hoechstens 256 Zeichen.
             * Ein Feld mit einem dritten Schluessel kommt aus einer anderen
             * Fassung oder einem anderen Plugin und wird beanstandet, nicht
             * beschnitten. Ein Steuerzeichen im Benutzernamen ebenso - es kaeme
             * im Kopf Authorization nie unversehrt an. */
            if (!is_array($wert)) { return array(null, 'FEHLER.ZUGANG'); }
            $z = array('benutzer' => '', 'passwort' => '');
            foreach ($wert as $k2 => $v2) {
                if (!array_key_exists($k2, $z) || !is_string($v2)) {
                    return array(null, 'FEHLER.ZUGANG');
                }
                if (strlen($v2) > 256) { return array(null, 'FEHLER.ZUGANG'); }
                if ($k2 === 'benutzer' && preg_match('/[\x00-\x1F\x7F]/', $v2)) {
                    return array(null, 'FEHLER.ZUGANG');
                }
                $z[$k2] = $v2;
            }
            return array($z, '');
        case 'raeume':
            if (!is_array($wert)) { return array(null, 'FEHLER.RAEUME'); }
            /* Mehr Raeume als Plaetze sind eine BEANSTANDUNG, kein stiller
             * Verlust (seit 0.11.2). */
            if (count($wert) > RK_RAEUME) { return array(null, 'FEHLER.RAEUME_ZUVIEL'); }
            /* Die Schluessel bleiben, was sie sind (seit 0.11.3): ein Platz
             * ausserhalb der Tabelle wird beanstandet, nicht verschoben. Und
             * seit dem Durchgang 01.10.2026 traegt jedes Raumfeld dieselbe
             * Regel wie im Formular (rk_raum_regeln()), dazu die Pruefungen
             * ueber den ganzen Raum (rk_raum_quer_pruefen()). */
            $regeln_r = rk_raum_regeln();
            $out = array();
            foreach ($wert as $i => $r2) {
                if (!is_int($i) && preg_match('/^[0-9]+\z/', (string) $i) !== 1) {
                    return array(null, 'FEHLER.RAEUME');
                }
                $i = (int) $i;
                if ($i < 0 || $i >= RK_RAEUME) { return array(null, 'FEHLER.RAEUME'); }
                if (!is_array($r2)) { return array(null, 'FEHLER.RAEUME'); }
                $neu_r = array();
                foreach ($r2 as $k2 => $v2) {
                    if (!isset($regeln_r[$k2])) {
                        return array(null, 'FEHLER.RAEUME', array($i + 1, (string) $k2));
                    }
                    $e2 = rk_regel_pruefen($regeln_r[$k2], $v2);
                    if ($e2[1] !== '') { return array(null, $e2[1], array($i + 1, (string) $k2)); }
                    $neu_r[$k2] = $e2[0];
                }
                $q = rk_raum_quer_pruefen($neu_r + rk_raum_vorgabe());
                if ($q !== null) { return array(null, $q[0], array($i + 1, $q[1])); }
                $out[$i] = $neu_r;
            }
            return array($out, '');
    }
    return array(null, 'EINST.SICH_FREMD');
}

/** Steuer- oder Anfuehrungszeichen im Text? Sie werden beanstandet, nicht entfernt (U3). */
function rk_zeichen_unzulaessig($s)
{
    return (bool) preg_match('/[\x00-\x1F\x7F"\']/', (string) $s);
}

/**
 * Die Regeln je Raumfeld - an EINER Stelle fuer Formular, Sicherung und X-3
 * (Durchgang 01.10.2026, C7). Die Grenzen sind die des Formulars bis 0.11.13
 * (htmlauth/index.php) und die der letzten Wache in rk_config().
 */
function rk_raum_regeln()
{
    return array(
        'name'         => array('text'),
        'quelle'       => array('adr'),
        'quelle_rf'    => array('adr'),
        'pfad_t'       => array('text'),
        'pfad_rf'      => array('text'),
        'frsi'         => array('zahl', 0.05, 1.0, false),
        'soll_min'     => array('zahl', 0, 100, true),
        'soll_max'     => array('zahl', 0, 100, true),
        'art'          => array('wahl', array('aussen', 'keller', 'innen')),
        'erd_t'        => array('zahl', -20.0, 40.0, false),
        'einheit_t'    => array('wahl', array('C', 'F')),
        'einheit_rf'   => array('wahl', array('proz', 'anteil')),
        'volumen'      => array('zahl', 0.0, 2000.0, false),
        'fenster'      => array('wahl', array('kipp', 'stoss', 'quer')),
        't_soll'       => array('zahl', 0.0, 35.0, false),
        'pfad_co2'     => array('text'),
        'co2_max'      => array('zahl', 0, 5000, true),
        'pfad_fenster' => array('text'),
        'pfad_zuluft'  => array('text'),
        'wrg_eta'      => array('zahl', 0.0, 100.0, false),
        'wasser_g'     => array('zahl', 0.0, 20000.0, false),
        'ruhe_von'     => array('zeit'),
        'ruhe_bis'     => array('zeit'),
        'personen'     => array('zahl', 0.0, 20.0, false),
        /* 0.11.40 (Haus-Themen) */
        'ansage'       => array('flag'),
        'quelle_art'   => array('wahl', array('adresse', 'haus')),
        'haus_name'    => array('hausname', 'klima'),
        'sonne_raum'   => array('hausname', 'klima'),
    );
}

/**
 * Die Pruefungen ueber einen ganzen Raum: wer einen Pfad eintraegt, braucht
 * einen Namen und umgekehrt, und der Feuchtekorridor muss einer sein.
 * Rueckgabe null oder array(Fehlercode, Feld). Ein ganz leerer Platz ist frei.
 */
function rk_raum_quer_pruefen($r)
{
    $name = trim((string) $r['name']);
    $pt = trim((string) $r['pfad_t']);
    $prf = trim((string) $r['pfad_rf']);
    /* 0.11.40: ein Raum mit der Quellenart haus/klima braucht statt der Pfade den Namen unter haus/klima. */
    $haus = isset($r['quelle_art']) && $r['quelle_art'] === 'haus';
    $hn = isset($r['haus_name']) ? trim((string) $r['haus_name']) : '';
    if ($name === '' && $pt === '' && $prf === '' && !($haus && $hn !== '')) { return null; }
    if ($name === '') { return array('FEHLER.NAME_FEHLT', 'name'); }
    if ($haus) {
        if ($hn === '') { return array('FEHLER.HAUSNAME_FEHLT', 'haus_name'); }
    } elseif ($pt === '' && $prf === '') { return array('FEHLER.PFAD_FEHLT', 'pfad_t'); }
    if ((float) $r['soll_min'] > 0 && (float) $r['soll_max'] > 0
        && (float) $r['soll_min'] >= (float) $r['soll_max']) {
        return array('FEHLER.KORRIDOR', 'soll_min');
    }
    return null;
}

/**
 * Der kurze Grund zu einem Fehlercode ('FEHLER.LEER' -> "leer") - ohne den Wert.
 * Mit der Regel nennt ein Zahlenfeld ausserhalb seines Bereichs die Grenzen.
 */
function rk_grund($code, $regel = null)
{
    $kurz = (string) $code;
    $p = strpos($kurz, '.');
    if ($p !== false) { $kurz = substr($kurz, $p + 1); }
    if ($kurz === 'AUSSERHALB' && is_array($regel) && isset($regel[0], $regel[2]) && $regel[0] === 'zahl') {
        return sprintf(rk_t('GRUND.AUSSERHALB_VB'), (string) $regel[1], (string) $regel[2]);
    }
    $t = rk_t('GRUND.' . $kurz);
    return $t === 'GRUND.' . $kurz ? $kurz : $t;
}

/**
 * Steuerzeichen und Anfuehrungszeichen heraus - mehr nicht.
 *
 * Ein hartes preg_replace auf eine Positivliste zerstoert eingefuegte Werte
 * (belegt am ACTi-Plugin am 26.07.2026). Die Funktion stand bis 0.10.1 als
 * anonyme Funktion im Speichern-Handler und war damit fuer die Sicherung
 * nicht erreichbar.
 */
function rk_text_saeubern($s)
{
    return trim(preg_replace('/[\x00-\x1F\x7F"\']/', '', (string) $s));
}

/**
 * Rueckgabe: array(Feld, Lage) mit Lage aus 'fehlt', 'ok', 'kaputt'.
 *
 * Bis 0.10.1 gab diese Funktion bei ungueltigem JSON stillschweigend ein
 * leeres Feld zurueck - genau wie bei einer fehlenden Datei. rk_config()
 * konnte die beiden Faelle deshalb nicht unterscheiden, und was daraus
 * folgte, steht dort.
 */
function rk_json_lage($pfad)
{
    if (!is_file($pfad)) { return array(array(), 'fehlt'); }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') { return array(array(), 'fehlt'); }
    $d = json_decode($roh, true);
    if (is_array($d)) { return array($d, 'ok'); }
    return array(array(), 'kaputt');
}

function rk_json_lesen($pfad)
{
    list($d, $lage) = rk_json_lage($pfad);
    return $lage === 'ok' ? $d : array();
}

/**
 * Erst in eine Nebendatei, dann umbenennen. Die Rechte gehoeren an das
 * ANLEGEN, nicht hinterher; die Nebendatei traegt die PID im Namen, sonst
 * zerlegen zwei gleichzeitige Schreiber einander die Datei.
 */
function rk_json_schreiben($pfad, $daten, $rechte = null)
{
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { return false; }
    return rk_datei_schreiben($pfad, $json, $rechte);
}

/** Den Wortlaut unteilbar ablegen; der Ordner besteht. */
function rk_datei_schreiben($pfad, $json, $rechte = null)
{
    $tmp = $pfad . '.tmp.' . getmypid();
    /* Die Rechte gehoeren an das ANLEGEN. Zwischen fopen() und chmod()
     * laege die Nebendatei sonst mit 0666 & ~umask da - bei geheim.json
     * waeren das die Zugangsdaten des Miniservers, fuer jeden lesbar.
     * Deshalb die umask fuer diesen einen Aufruf enger stellen. */
    $umask_alt = ($rechte !== null) ? umask(~$rechte & 0777) : null;
    $fh = @fopen($tmp, 'c');
    if ($umask_alt !== null) { umask($umask_alt); }
    if ($fh === false) { return false; }
    if ($rechte !== null) { @chmod($tmp, $rechte); }
    /* `!== false` genuegt nicht: bei voller Platte schreibt fwrite() nur
     * einen Teil und liefert dessen Laenge zurueck. Das galt als Erfolg,
     * und die abgeschnittene Nebendatei wurde ueber die gute Datei
     * umbenannt. Auch fflush() und fclose() koennen ENOSPC nachreichen. */
    $ok = ftruncate($fh, 0) && fwrite($fh, $json) === strlen($json);
    if (!fflush($fh)) { $ok = false; }
    if (!fclose($fh)) { $ok = false; }
    if (!$ok) { @unlink($tmp); return false; }
    if (!@rename($tmp, $pfad)) { @unlink($tmp); return false; }
    return true;
}

/**
 * Wie steht die Konfiguration da? 'ok', 'leer', 'zweitschrift', 'kaputt'.
 *
 * Der Reiter Test zeigt das an. Jeder Zustand, den der Code erzeugen kann,
 * braucht seinen Satz - sonst rate der Anwender, was los ist.
 */
function rk_config_lage($setzen = null)
{
    static $lage = 'ok';
    if ($setzen !== null) {
        $lage = (string) $setzen;
        rk_config_lage_anfang($lage);
    }
    return $lage;
}

/**
 * Der erste Zustand dieser Anfrage, der nicht 'ok' war (Durchgang 01.10.2026, U9).
 *
 * Regeln/05: eine Zeile, die den Zustand der Konfiguration meldet, merkt ihn
 * sich, bevor die Selbstheilung ihn beseitigt. Bis 0.11.13 heilte der erste
 * rk_config()-Aufruf aus der Zweitschrift, der naechste setzte 'ok' - der
 * Hinweis ALLG.CFG_ZWEITSCHRIFT erschien nie, und die Pruefzeile meldete
 * "gelesen und in Ordnung" (gemessen, Bericht oberflaeche Nr. 11).
 * Fuer die Anzeige; was geschrieben werden darf, entscheidet rk_config_lage().
 */
function rk_config_lage_anfang($merken = null)
{
    static $erste = null;
    if ($merken !== null && $merken !== 'ok' && $erste === null) { $erste = (string) $merken; }
    return $erste !== null ? $erste : rk_config_lage();
}

/** Nur lesen (Healthcheck, Endpunkt): dann wird nichts geheilt. */
function rk_nur_lesen($setzen = null)
{
    static $an = false;
    if ($setzen !== null) { $an = (bool) $setzen; }
    return $an;
}

/** Eine beschaedigte raumklima.json als .kaputt.<Tag> danebenlegen, eine Kopie je Tag; Rueckgabe: ihr Name, '' bei fehlender oder leerer Datei. */
function rk_config_beiseite()
{
    $datei = rk_paths()['config'];
    $roh = is_file($datei) ? trim((string) @file_get_contents($datei), " \t\r\n") : '';
    if (in_array($roh, array('', '{}', '[]'), true)) { return ''; }
    $ziel = $datei . '.kaputt.' . date('Ymd');
    if (!is_file($ziel)) { @copy($datei, $ziel); @chmod($ziel, 0600); }
    return basename($ziel);
}

/**
 * Die Konfiguration lesen.
 *
 * $heilen = false schaltet JEDEN Schreibvorgang ab. Der unangemeldete
 * Endpunkt liest damit nur.
 *
 * ------------------------------------------------------------------
 * Zwei Befunde vom 28.08.2026, beide hier behoben
 * ------------------------------------------------------------------
 *
 * 1. DIE SELBSTHEILUNG LIEF VOR DER TOKENPRUEFUNG. html/index.php ruft
 *    rk_token_lesen(), das ruft rk_config(), und die legte ein Verzeichnis
 *    an und kopierte die Zweitschrift. Ueber einen echten Webserver
 *    gemessen, beide PHP-Fassungen:
 *
 *        falsches Wortzeichen, Konfigordner leer, Zweitschrift daneben
 *        HTTP 403  'FEHLER;GRUND=TOKEN'
 *        Dateien vorher/nachher: 2 / 3   -> GESCHRIEBEN trotz 403
 *
 *    Der Kommentar ueber rk_token_lesen() begruendete ausfuehrlich, warum
 *    dort nicht rk_token() steht - und die Ebene darunter schrieb doch.
 *
 * 2. EINE BESCHAEDIGTE KONFIGURATION RISS DIE ZWEITSCHRIFT MIT. rk_json_lesen()
 *    gab bei ungueltigem JSON ein leeres Feld zurueck, rk_config() kannte
 *    keinen Zustand 'kaputt', und der Reiter Loxone ruft beim Rendern
 *    rk_token(). Das leere Wortzeichen loeste rk_config_speichern() aus, und
 *    dessen copy() legte den aus der Vorgabe entstandenen Truemmerstand ueber
 *    die HEILE Zweitschrift. Gemessen:
 *
 *        Ausgangslage: raumklima.json halbiert, Zweitschrift heil
 *        Handlung    : EIN Aufruf von rk_token()
 *        Danach      : Zweitschrift enthaelt 'Wohnzimmer' NEIN
 *                      altes Wortzeichen                  NEIN
 *                      .kaputt-Datei beiseitegelegt       NEIN
 *                      Protokolleintrag                   keiner
 *
 *    Nach EINEM Seitenaufruf ohne Knopfdruck waren Raeume, Quellen und
 *    Aktionstoken weg, ohne Rueckweg und ohne ein Wort. Jetzt wird die
 *    kaputte Datei beiseitegelegt und die Zweitschrift zurueckgeholt; ohne
 *    brauchbare Zweitschrift wird nur gemeldet.
 */
function rk_config($heilen = true)
{
    $heilen = $heilen && !rk_nur_lesen();
    $p = rk_paths();
    list($daten, $lage) = rk_json_lage($p['config']);
    list($zdaten, $zlage) = $lage === 'ok' && $daten !== array() ? array(array(), '') : rk_json_lage($p['sicherung']);
    $zgut = $zlage === 'ok' && $zdaten !== array();

    if ($lage === 'kaputt' && !$zgut) {
        rk_config_lage('kaputt');
        if ($heilen) {
            rk_log_gebremst('cfg_kaputt', 'Die Konfiguration ist unlesbar, eine brauchbare Zweitschrift gibt es nicht. Sie liegt als '
                . rk_config_beiseite() . ' daneben. Bis zur Berichtigung gelten die Vorgabewerte.', 900);
        }
        /* Ohne Daten weiter - aber NICHTS zurueckschreiben. */
        $daten = array();
    } elseif ($lage !== 'ok' || $daten === array()) {
        if ($zgut) {
            $daten = $zdaten;
            rk_config_lage('zweitschrift');
            if ($heilen) {
                /* is_dir() davor: '@' unterdrueckt die Meldung nur, solange
                 * KEIN eigener Fehlerbehandler gesetzt ist. Mit einem
                 * gesetzten Behandler schlaegt mkdir() auf ein vorhandenes
                 * Verzeichnis durch - gemessen am 24.08.2026. */
                if (!is_dir($p['configdir'])) { @mkdir($p['configdir'], 0775, true); }
                /* Nicht mit copy(): das legt die Datei mit 0666 & ~umask an.
                 * Gemessen am 18.09.2026 (Fall 16 des eigenen Pruefstands):
                 * die selbstgeheilte raumklima.json stand danach auf 0644 -
                 * mit dem Aktionstoken darin. rk_json_schreiben() haengt die
                 * Rechte ans Anlegen und schreibt unteilbar. */
                /* U9 (Durchgang 01.10.2026): die Heilung sagt es einmal - bis
                 * 0.11.13 stand dafuer keine Zeile im Protokoll, und ein Verlust
                 * der Konfiguration blieb unsichtbar. */
                $ziel = rk_config_beiseite();
                if (rk_datei_schreiben($p['config'], (string) @file_get_contents($p['sicherung']), 0600)) {
                    rk_log_gebremst('cfg_geheilt', 'Die Konfiguration fehlte, war leer oder beschaedigt und wurde aus '
                        . 'der Zweitschrift ' . basename($p['sicherung']) . ' wiederhergestellt '
                        . '(Aktionstoken erhalten).' . ($ziel !== '' ? ' Die beschaedigte Datei liegt als ' . $ziel . ' daneben.' : '')
                        . ' Nach einem Update ist das der uebliche Weg; sonst '
                        . 'bitte nachsehen, was mit der Datei geschehen ist.', 3600);
                } else {
                    rk_log_gebremst('cfg_heilung_fehl', 'Die Konfiguration fehlt, und die Zweitschrift '
                        . 'liess sich nicht zurueckschreiben (Rechte am Ordner ' . $p['configdir']
                        . '?). Bis dahin gilt der Stand der Zweitschrift.', 3600);
                }
            }
        } else {
            rk_config_lage('leer');
        }
    } else {
        rk_config_lage('ok');
    }

    $cfg = array_merge(rk_vorgaben(), $daten);

    if (!is_array($cfg['raeume'])) { $cfg['raeume'] = array(); }
    for ($i = 0; $i < RK_RAEUME; $i++) {
        $r = isset($cfg['raeume'][$i]) && is_array($cfg['raeume'][$i]) ? $cfg['raeume'][$i] : array();
        /* ------------------------------------------------------------
         * Unbekannte Raumschluessel werden ABGELEGT, nicht mitgeschleppt.
         *
         * Bis 0.11.1 stand hier nur `$r += rk_raum_vorgabe();`. Das ergaenzt
         * fehlende Schluessel und laesst fremde stehen - und genau daran
         * zerbrach der eigene Rueckspielweg. rk_wert_pruefen('raeume') weist
         * die GANZE Datei ab, sobald ein Raum einen Schluessel traegt, der
         * nicht in rk_raum_vorgabe() steht. Gemessen am 30.08.2026 mit einem
         * Rest aus einer aelteren Fassung:
         *
         *     rk_config haelt alt_feld:             JA
         *     eigene Sicherung wieder einlesbar:    NEIN
         *
         * Die vom Plugin zwei Zeilen vorher erzeugte Sicherung wurde von der
         * eigenen Bibliothek abgelehnt - der Befund, den der Kopfkommentar
         * zu rk_sicherung_bauen() unter Berufung auf den WiFi-Scanner
         * ausdruecklich vermeiden will. Der Speichern-Handler baut den Raum
         * aus dem gespeicherten Stand auf und schleppte den Schluessel mit;
         * es heilte also auch nicht von selbst.
         * ------------------------------------------------------------ */
        $vorg_r = rk_raum_vorgabe();
        $fremd = array_diff_key($r, $vorg_r);
        /* NUR mit $heilen. Ohne die Klammer schrieb ein unangemeldeter
         * Aufruf mit falschem Wortzeichen zwei Dateien, bevor der 403
         * hinausging - gemessen am 05.09.2026, 8 auf 9 Dateien. Das
         * Ablegen der Fremdschluessel darunter wirkt nur im Speicher. */
        if ($fremd && $heilen) {
            rk_log_gebremst('raum_fremdschluessel',
                'Raum ' . ($i + 1) . ': unbekannte Felder abgelegt ('
                . implode(', ', array_slice(array_keys($fremd), 0, 6))
                . '). Sie stammen aus einer anderen Fassung und haetten die '
                . 'eigene Sicherung unlesbar gemacht.', 86400);
            $r = array_intersect_key($r, $vorg_r);
        }
        $r += $vorg_r;
        $r['name'] = trim((string) $r['name']);
        $r['frsi'] = max(0.05, min(1.0, (float) $r['frsi']));
        $r['soll_min'] = max(0, min(100, (int) $r['soll_min']));
        $r['soll_max'] = max(0, min(100, (int) $r['soll_max']));
        if (!in_array($r['art'], array('aussen', 'keller', 'innen'), true)) {
            $r['art'] = 'aussen';
        }
        $r['erd_t'] = max(-20.0, min(40.0, (float) $r['erd_t']));
        if (!in_array($r['einheit_t'], array('C', 'F'), true)) { $r['einheit_t'] = 'C'; }
        if (!in_array($r['einheit_rf'], array('proz', 'anteil'), true)) {
            $r['einheit_rf'] = 'proz';
        }
        $r['volumen'] = max(0.0, min(2000.0, (float) $r['volumen']));
        if (!in_array($r['fenster'], array('kipp', 'stoss', 'quer'), true)) {
            $r['fenster'] = 'stoss';
        }
        $r['t_soll'] = max(0.0, min(35.0, (float) $r['t_soll']));
        $r['co2_max'] = max(0, min(5000, (int) $r['co2_max']));
        $r['wrg_eta'] = max(0.0, min(100.0, (float) $r['wrg_eta']));
        $r['wasser_g'] = max(0.0, min(20000.0, (float) $r['wasser_g']));
        $r['personen'] = max(0.0, min(20.0, (float) $r['personen']));
        foreach (array('ruhe_von', 'ruhe_bis') as $rz) {
            $r[$rz] = trim((string) $r[$rz]);
            if ($r[$rz] !== '' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $r[$rz])) {
                $r[$rz] = '';
            }
        }
        foreach (array('pfad_t', 'pfad_rf', 'pfad_co2', 'pfad_fenster',
                       'pfad_zuluft', 'quelle', 'quelle_rf') as $pf) {
            if (!is_string($r[$pf])) { $r[$pf] = ''; }
        }
        /* 0.11.40 (Haus-Themen): wie die Felder darueber. */
        $r['ansage'] = !empty($r['ansage']) ? 1 : 0;
        if (!in_array($r['quelle_art'], array('adresse', 'haus'), true)) { $r['quelle_art'] = 'adresse'; }
        /* 0.11.44: ein gespeicherter Name, der die Namensregel nicht erfuellt, bleibt stehen. Bis 0.11.43 wurde er
         * hier still geleert, und das naechste Speichern oder Vervollstaendigen schrieb das Leere in die Datei. Gelesen
         * wird unter ihm nichts (rk_raeume() nimmt rk_haus_name_gilt()); Reiter Test und Seite nennen ihn
         * (rk_haus_namen_ungueltig()), Speichern weist ihn ab wie bisher. */
        foreach (array('haus_name', 'sonne_raum') as $hk) {
            $r[$hk] = is_string($r[$hk]) ? trim($r[$hk]) : '';
        }
        $cfg['raeume'][$i] = $r;
    }
    /* Untergrenze 300, nicht 60: cron.05min ruft alle fuenf Minuten auf.
     * Ein kleinerer Takt bewirkt nichts und verspricht trotzdem etwas. */
    $cfg['takt'] = max(300, min(3600, (int) $cfg['takt']));
    $cfg['mindest'] = max(0.0, min(10.0, (float) $cfg['mindest']));
    $cfg['t_min'] = max(-30, min(30, (float) $cfg['t_min']));
    $cfg['af_unter'] = max(0.0, min(20.0, (float) $cfg['af_unter']));
    $cfg['vorschau'] = max(1, min(48, (int) $cfg['vorschau']));
    $cfg['steht_min'] = max(0, min(1440, (int) $cfg['steht_min']));
    $cfg['hyst'] = max(0.0, min(1.0, (float) $cfg['hyst']));
    $cfg['dauer_min'] = max(0, min(120, (int) $cfg['dauer_min']));
    $cfg['regen_max'] = max(0.0, min(20.0, (float) $cfg['regen_max']));
    $cfg['kuehl_spanne'] = max(0.1, min(10.0, (float) $cfg['kuehl_spanne']));
    $cfg['verlauf_ein'] = !empty($cfg['verlauf_ein']) ? 1 : 0;
    if (!in_array($cfg['aussen_einheit_t'], array('C', 'F'), true)) {
        $cfg['aussen_einheit_t'] = 'C';
    }
    if (!in_array($cfg['aussen_einheit_rf'], array('proz', 'anteil'), true)) {
        $cfg['aussen_einheit_rf'] = 'proz';
    }
    /* Leer bleibt leer. (float) '' waere 0,0 - ein Punkt im Golf von
     * Guinea, und das Plugin holte dort Wetter. */
    $cfg['breite'] = trim((string) $cfg['breite']) === ''
        ? '' : max(-90.0, min(90.0, (float) str_replace(',', '.', (string) $cfg['breite'])));
    $cfg['laenge'] = trim((string) $cfg['laenge']) === ''
        ? '' : max(-180.0, min(180.0, (float) str_replace(',', '.', (string) $cfg['laenge'])));
    if (!in_array($cfg['aussen_art'], array('meteo', 'eigen', 'haus'), true)) {
        $cfg['aussen_art'] = 'meteo';
    }
    /* ---- Neu in 0.11.0 ---- */
    $cfg['wind_max'] = max(0.0, min(200.0, (float) $cfg['wind_max']));
    $cfg['wand_abstand'] = max(0.0, min(10.0, (float) $cfg['wand_abstand']));
    $cfg['schwuel_x'] = max(1.0, min(30.0, (float) $cfg['schwuel_x']));
    $cfg['co2_t_min'] = max(-30.0, min(30.0, (float) $cfg['co2_t_min']));
    $cfg['zwang_std'] = max(0, min(48, (int) $cfg['zwang_std']));
    $cfg['vl_zuschlag'] = max(0.0, min(10.0, (float) $cfg['vl_zuschlag']));
    $cfg['kuehlfrei_ein'] = max(0.0, min(20.0, (float) $cfg['kuehlfrei_ein']));
    $cfg['kuehlfrei_aus'] = max(0.0, min(20.0, (float) $cfg['kuehlfrei_aus']));
    /* Die Ausschaltschwelle liegt unter der Einschaltschwelle - sonst ist es
     * keine Hysterese, sondern ein Flattern mit zwei Namen. */
    if ($cfg['kuehlfrei_aus'] > $cfg['kuehlfrei_ein']) {
        $cfg['kuehlfrei_aus'] = $cfg['kuehlfrei_ein'];
    }
    $cfg['heizgrenze'] = max(0.0, min(30.0, (float) $cfg['heizgrenze']));
    $cfg['trend_min'] = max(10, min(720, (int) $cfg['trend_min']));
    $cfg['co2_ltr'] = max(1.0, min(60.0, (float) $cfg['co2_ltr']));
    $cfg['co2_aussen'] = max(300.0, min(800.0, (float) $cfg['co2_aussen']));

    /* ---- Was bis 0.10.1 GAR NICHT geprueft wurde ----
     * Das MQTT-Thema und die drei Adressen kamen aus der Datei, wie sie
     * dastanden. Ueber die Sicherungsdatei ging damit ein Thema mit
     * Filterzeichen durch, und `publish raumklima/#/ok 1` traf kein Abo -
     * der MQTT-Weg fiel still aus. Hier steht die letzte Wache; die erste
     * steht in rk_wert_pruefen(), die Formular und Sicherung gemeinsam
     * benutzen. */
    list($thema, $m) = rk_wert_pruefen('mqtt_topic', $cfg['mqtt_topic']);
    $cfg['mqtt_topic'] = ($m === '') ? $thema : 'raumklima';
    foreach (array('quelle', 'aussen_quelle') as $adr) {
        list($w, $m) = rk_wert_pruefen($adr, $cfg[$adr]);
        $cfg[$adr] = ($m === '') ? $w : '';
    }
    foreach (array('aussen_t', 'aussen_rf') as $tx) {
        if (!is_string($cfg[$tx])) { $cfg[$tx] = ''; }
    }
    /* Ein Aktionstoken, der kein Wort ist, ergibt beim Vergleich 'Array' -
     * und damit ein Wortzeichen, das jeder kennt. Gemessen: HTTP 200. */
    list($tok, $m) = rk_wert_pruefen('aktionstoken', $cfg['aktionstoken']);
    /* 0.11.45 (Lade-Beanstandungen, Regeln/05): ein vorhandenes Token in falscher Form bleibt (gemeldet,
     * rk_lade_beanstandungen()); bis 0.11.44 wurde es geleert, und rk_token() wuerfelte ein neues - jede Adresse in
     * Loxone bekam 403. Ein Nicht-Text bleibt "kein Token" (sonst 'Array'). */
    $cfg['aktionstoken'] = ($m === '') ? $tok
        : ((is_string($cfg['aktionstoken']) && trim($cfg['aktionstoken']) !== '') ? $cfg['aktionstoken'] : '');
    $cfg['mqtt_ein'] = !empty($cfg['mqtt_ein']) ? 1 : 0;
    /* Sprachausgabe (seit 0.11.15): der Block wird vervollstaendigt, nicht ersetzt. Ungueltige
     * Werte bleiben stehen - das Modul prueft sie vor jedem Senden erneut (Heimnetz). */
    list($cfg['tts']) = ansage_vervollstaendigen(is_array($cfg['tts']) ? $cfg['tts'] : array(), 'aus');
    $cfg['ansage_lueften'] = !empty($cfg['ansage_lueften']) ? 1 : 0;
    $cfg['ansage_schimmel'] = !empty($cfg['ansage_schimmel']) ? 1 : 0;
    /* 0.11.40 (Haus-Themen). 0.11.44: ein ungueltiger gespeicherter Name bleibt stehen wie je Raum; gelesen wird nur
     * unter rk_aussen_haus_name(), gemeldet von rk_haus_namen_ungueltig(). */
    $cfg['aussen_haus_name'] = is_string($cfg['aussen_haus_name']) ? trim($cfg['aussen_haus_name']) : '';
    $cfg['sonne_ein'] = !empty($cfg['sonne_ein']) ? 1 : 0;
    $cfg['haus_raumklima_ein'] = !empty($cfg['haus_raumklima_ein']) ? 1 : 0;
    foreach (array('ansage_ruhe_von', 'ansage_ruhe_bis') as $rz) {
        $cfg[$rz] = is_string($cfg[$rz]) ? trim($cfg[$rz]) : '';
    }
    return $cfg;
}

/**
 * Speichern - und die Zweitschrift nur dann nachziehen, wenn der Stand
 * nicht aus einer kaputten Datei entstanden ist.
 *
 * Die Zweitschrift ist der einzige Rueckweg. Sie mit einem Stand zu
 * ueberschreiben, der in Wahrheit die Vorgabeliste ist, nimmt genau diesen
 * Rueckweg weg - gemessen am 28.08.2026.
 */
/**
 * Die Konfiguration VERVOLLSTAENDIGEN - einmal, mit Protokollzeile.
 *
 * Hausstandard (Regeln/05): fehlende Schluessel werden beim Speichern UND
 * beim Dienststart mit ihrer Vorgabe in die Datei geschrieben. Bis 0.11.7
 * geschah das nur beim Speichern und stumm: am Geraet fehlten ms_nr und
 * zwoelfmal quelle_rf, mehrere Cron-Laeufe liessen es dabei, und die
 * Zeile beim Speichern nannte keinen Schluessel (gemessen 06.09.2026).
 * Gerufen vom Cron-Skript, nicht vom Endpunkt. Nur im Zustand 'ok' -
 * eine kaputte Datei oder eine Zweitschriftlage wird nicht angefasst.
 * Rueckgabe: die Liste der ergaenzten Namen (leer = nichts zu tun).
 */
function rk_config_vervollstaendigen()
{
    $p = rk_paths();
    if ($p['home'] === '') { return array(); }
    list($daten, $lage) = rk_json_lage($p['config']);
    if ($lage !== 'ok' || !is_array($daten) || $daten === array()) { return array(); }
    $fehlt = array_keys(array_diff_key(rk_vorgaben(), $daten));
    $je_raum = array();
    if (isset($daten['raeume']) && is_array($daten['raeume'])) {
        $vorg_r = rk_raum_vorgabe();
        foreach ($daten['raeume'] as $r) {
            if (!is_array($r)) { continue; }
            foreach (array_keys(array_diff_key($vorg_r, $r)) as $k) {
                $je_raum[$k] = isset($je_raum[$k]) ? $je_raum[$k] + 1 : 1;
            }
        }
    }
    foreach ($je_raum as $k => $n) { $fehlt[] = $k . ' (' . $n . ' Raeume)'; }
    if (isset($daten['tts']) && is_array($daten['tts'])) {
        foreach (array_keys(array_diff_key(ansage_vorgaben('aus'), $daten['tts'])) as $k) { $fehlt[] = 'tts.' . $k; }
    }
    if (!$fehlt) { return array(); }
    $rk_sp = rk_config_sperre();     // 0.11.40 (A10): Lesen-Aendern-Schreiben unter der Konfigurationssperre
    $cfg = rk_config();
    /* 0.11.45 (Lade-Beanstandungen, Regeln/05 "Vervollstaendigen, Bauform Docker NG"): geschrieben werden die WERTE AUS
     * DER DATEI plus die fehlenden Schluessel (oben der Wert nach der Lese-Regel von rk_config(), je Raum und im Block
     * tts die Vorgabe). Bis 0.11.44 die ganze normierte Konfiguration (gemessen 23.11.2026, M1: takt 60 -> 300). */
    list($rk_vd, ) = rk_json_lage(rk_paths()['config']);
    $rk_neu = is_array($rk_vd) ? $rk_vd : array();
    foreach (array_keys(array_diff_key(rk_vorgaben(), $rk_neu)) as $rk_vk) {
        $rk_neu[$rk_vk] = array_key_exists($rk_vk, $cfg) ? $cfg[$rk_vk] : rk_vorgaben()[$rk_vk];
    }
    if (isset($rk_neu['raeume']) && is_array($rk_neu['raeume'])) {
        foreach ($rk_neu['raeume'] as $rk_vi => $rk_vr) {
            if (is_array($rk_vr)) { $rk_neu['raeume'][$rk_vi] = $rk_vr + rk_raum_vorgabe(); }
        }
    }
    if (isset($rk_neu['tts']) && is_array($rk_neu['tts'])) { $rk_neu['tts'] = $rk_neu['tts'] + ansage_vorgaben('aus'); }
    $rk_ok = rk_config_lage() === 'ok' ? rk_config_speichern($rk_neu, false) : null;
    rk_config_freigeben($rk_sp);
    if ($rk_ok === null) { return array(); }
    if (!$rk_ok) {
        rk_log_gebremst('cfg_ergaenzen', 'Konfiguration: ' . count($fehlt)
            . ' fehlende Schluessel liessen sich nicht schreiben.', 3600);
        return array();
    }
    rk_log('Konfiguration mit den Vorgabewerten ergaenzt: ' . implode(', ', $fehlt) . '.');
    return $fehlt;
}

/**
 * Die Zweitschrift schreiben - unteilbar, nicht mit copy().
 *
 * Bis 0.11.9 stand hier `@copy($p['config'], $p['sicherung'])`. copy() oeffnet
 * das Ziel mit O_TRUNC: die vorhandene Zweitschrift ist SOFORT leer und wird
 * erst danach gefuellt. Bricht der Lauf in dieser Luecke ab - volle Karte,
 * Stromausfall -, gibt es weder die alte noch eine neue. Gemessen am
 * 18.09.2026 (Bestand-2026-09-18/klasse-D; Fall 14 des eigenen Pruefstands,
 * PHP 8.3.6 unter `ulimit -f 0`): Zweitschrift vorher 120 Byte mit dem
 * Merktoken, nach dem copy() 0 Byte und der Merktoken weg. Derselbe Fall ueber
 * rk_json_schreiben(): 120 Byte, unveraendert.
 *
 * rk_json_schreiben() schreibt in eine Nebendatei und benennt um; die Rechte
 * haengen am Anlegen, nicht an einem chmod hinterher.
 * Vorbild: WaermepumpeCloud 0.9.23 `wp_json_schreiben()`.
 */
function rk_sicherung_schreiben($cfg)
{
    $p = rk_paths();
    return rk_json_schreiben($p['sicherung'], $cfg, 0600);
}

/**
 * 0.11.40 (fremder Pruefer A10): die Konfigurationssperre um Lesen, Aendern und Schreiben - Bauart
 * fb_config_sperre() aus Fensterbilanz 0.12.37, verschachtelbar. Jeder schreibende Vorgang liest die Konfiguration,
 * aendert einen Teil und schreibt sie ganz zurueck; laufen zwei gleichzeitig (zwei Reiter, Takt und Oberflaeche),
 * schreibt der zweite die Aenderung des ersten weg (in Fensterbilanz gemessen: sechs Verluste in acht Durchgaengen).
 * Der Aufrufer holt die Sperre VOR rk_config() und gibt sie nach rk_config_speichern() zurueck. Haelt DIESER
 * Vorgang sie schon, kommt das Merkzeichen true statt eines zweiten Griffs (flock() auf zwei Griffen derselben
 * Datei im selben Vorgang blockierte sich selbst). null: die Sperre liess sich nicht holen - dann wird ohne sie
 * gearbeitet wie bis 0.11.39 (melden statt blockieren).
 */
function rk_config_sperre()
{
    if (!empty($GLOBALS['rk_config_sperre_tiefe'])) {
        $GLOBALS['rk_config_sperre_tiefe']++;
        return true;
    }
    $p = rk_paths();
    if (!is_dir($p['datadir']) && !@mkdir($p['datadir'], 0775, true) && !is_dir($p['datadir'])) {
        return null;
    }
    $fp = @fopen($p['datadir'] . '/config.lock', 'c+');
    if ($fp === false) { return null; }
    if (!@flock($fp, LOCK_EX)) { fclose($fp); return null; }
    $GLOBALS['rk_config_sperre_tiefe'] = 1;
    return $fp;
}

/** Die Gegenstelle zu rk_config_sperre(). Vertraegt null und das Merkzeichen true. */
function rk_config_freigeben($fp)
{
    if ($fp === true) {
        if (!empty($GLOBALS['rk_config_sperre_tiefe'])) { $GLOBALS['rk_config_sperre_tiefe']--; }
        return;
    }
    if ($fp) { @flock($fp, LOCK_UN); fclose($fp); $GLOBALS['rk_config_sperre_tiefe'] = 0; }
}

function rk_config_speichern($cfg, $lade_behalten = true)
{
    $p = rk_paths();
    /* 0.11.45 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn "Dateiwert behalten"): ein beim Laden
     * beanstandetes Feld, das der neue Stand nicht geaendert hat, behaelt seinen gespeicherten Wert. Nicht beim
     * Zurueckspielen, beim Vervollstaendigen (schreibt Dateiwerte) und beim Knopf "Angezeigte Werte uebernehmen". */
    if ($lade_behalten && is_array($cfg)) { $cfg = rk_lade_behalten($cfg); }
    /* M3 (Durchgang 01.10.2026): das bisherige Praefix VOR dem Schreiben lesen.
     * Eine Konfiguration ohne Schluessel mqtt_topic sendete unter der Vorgabe. */
    $vorher = rk_json_lesen($p['config']);
    $alt_pr = '';
    if (is_array($vorher) && $vorher) {
        $alt_pr = (isset($vorher['mqtt_topic']) && is_string($vorher['mqtt_topic']))
            ? trim($vorher['mqtt_topic'], '/') : 'raumklima';
    }
    /* 0.11.45 (Lade-Beanstandungen): Abodatei und Praefixwechsel folgen dem GELTENDEN Praefix (rk_config(false), schreibt
     * nichts), nicht dem gespeicherten Wert - der kann seit "Dateiwert behalten" ein beanstandeter sein. */
    if ($alt_pr !== '') { $alt_pr = trim((string) rk_config(false)['mqtt_topic'], '/'); }
    if (!rk_json_schreiben($p['config'], $cfg, 0600)) { return false; }
    $neu_pr = trim((string) rk_config(false)['mqtt_topic'], '/');
    if (rk_config_lage() !== 'kaputt') {
        rk_sicherung_schreiben($cfg);
        rk_config_lage('ok');
    }
    if ($alt_pr !== '' && $neu_pr !== '' && $alt_pr !== $neu_pr) {
        rk_praefix_alt_merken($alt_pr, $neu_pr);
    }
    /* M5: die Abodatei folgt dem geltenden Praefix. */
    rk_abo_datei($neu_pr !== '' ? $neu_pr : 'raumklima', true);
    return true;
}

/** Zugangsdaten - eigene Datei mit 0600, nie in der Oberflaeche sichtbar. */
/* ==================================================================
 * Lade-Beanstandungen (0.11.45; Regeln/05, Sicherungsmodul 1.3.0)
 *
 * rk_config() bringt eine von Hand verbogene Datei fuer den Betrieb in ihre Grenzen. Das bleibt - aber jede solche
 * Ersetzung wird gemeldet (Reiter Test rot, Seite gelb, einmal ins Protokoll) und nie in die Datei zurueckgeschrieben.
 * Die Haus-Namen meldet die Linie seit 0.11.44 zusaetzlich mit eigener Zeile (rk_pruefe_haus_namen()).
 * ================================================================== */

/** Die rohen Werte der Konfigurationsdatei (ohne jede Normierung), null = keine lesbare Datei. Schreibt nichts. */
function rk_lade_roh()
{
    list($d, $lage) = rk_json_lage(rk_paths()['config']);
    return ($lage === 'ok' && is_array($d)) ? $d : null;
}

/** Die Beschreibung fuer die Lade-Beanstandungen; geheim sind die Sprechtoken und der Teil zugang (aktionstoken immer).
 *  $maskiert = true fuer den gelben Kasten (gibt unmittelbar aus), false fuer Tabelle und Meldungen (die Seite maskiert). */
function rk_lade_b($maskiert = true)
{
    $b = rk_sicherung_beschreibung();
    $b['geheim'] = array_merge(array('zugang'), array_map(function ($n) { return 'tts.' . $n; }, ansage_geheim()));
    if ($maskiert) {
        $b['e'] = 'rk_e';
    } else {
        $b['e'] = function ($s) { return (string) $s; };
    }
    return $b;
}

/** Der verwendete Stand mit dem Sprachblock, wie er im Betrieb gilt (ein ungueltiger als 'aus'). */
function rk_lade_verwendet($cfg = null)
{
    if (!is_array($cfg)) { $cfg = rk_config(false); }
    if (is_array($cfg) && array_key_exists('tts', $cfg)) { $cfg['tts'] = rk_tts($cfg); }
    return $cfg;
}

/** Die Lade-Beanstandungen: rohe Dateiwerte gegen den verwendeten Stand ($cfg, sonst rk_config(false)). */
function rk_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = rk_lade_roh();
    if ($d === null) { return array(); }
    return sicherung_lade_beanstandungen(rk_lade_b($maskiert), $d, rk_lade_verwendet($cfg));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function rk_lade_behalten(array $cfg)
{
    $d = rk_lade_roh();
    if ($d === null) { return $cfg; }
    $v = rk_lade_verwendet();
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(rk_lade_b(false), $d, $v));
    return $cfg;
}

/** Abruf (bin/raumklima_abruf.php): fehlende Einstellungen eintragen, dann die Lade-Beanstandungen einmal melden. */
function rk_dienst_pflege()
{
    $r = rk_config_vervollstaendigen();
    rk_lade_melden(rk_lade_beanstandungen());     // Kennung D
    return $r;
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function rk_lade_melden(array $beanst)
{
    $d = rk_paths()['datadir'];
    if ($d === '' || !is_dir($d)) { return; }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        rk_log(sicherung_lade_protokollzeile($beanst));
    }
}

function rk_geheim()
{
    return array_merge(array('benutzer' => '', 'passwort' => ''),
                       rk_json_lesen(rk_paths()['geheim']));
}

/** geheim.json: 1 lesbar (auch mit geleerten Angaben), 0 fehlt oder leer, -1 beschaedigt. */
function rk_geheim_lage()
{
    $f = rk_paths()['geheim'];
    clearstatcache(true, $f);
    $roh = is_file($f) ? trim((string) @file_get_contents($f), " \t\r\n") : '';
    if (in_array($roh, array('', '{}', '[]'), true)) { return 0; }
    return is_array(json_decode($roh, true)) ? 1 : -1;
}

/** Fehlende oder unlesbare Zugangsdaten aus der Zweitschrift holen, die eine Aktualisierung liegen liess (Oberflaeche, Takt). */
function rk_geheim_heilen()
{
    $p = rk_paths();
    if (!is_file($p['sicherung_geheim']) || rk_nur_lesen() || rk_upgrade_laeuft()) { return; }
    $lage = rk_geheim_lage();
    if ($lage === 1 || (is_file($p['geheim']) && !is_readable($p['geheim']))) { return; }
    $js = (string) @file_get_contents($p['sicherung_geheim']);
    $z = json_decode($js, true);
    if (!is_array($z) || !$z) { return; }
    if (!is_dir($p['configdir'])) { @mkdir($p['configdir'], 0775, true); }
    $kaputt = $p['geheim'] . '.kaputt';
    $weg = $lage < 0 && @rename($p['geheim'], $kaputt);
    if ($weg) { @chmod($kaputt, 0600); }
    if (rk_datei_schreiben($p['geheim'], $js, 0600)) {
        rk_log('Die Zugangsdaten wurden aus der Zweitschrift wiederhergestellt'
            . ($weg ? ', die unlesbare Datei liegt als ' . basename($kaputt) . ' daneben.' : '.'));
    } elseif ($weg) {
        @rename($kaputt, $p['geheim']);
    }
}

/** Speichern; eine liegengebliebene Zweitschrift ist danach veraltet und kommt weg, sonst kaeme ein geloeschter Zugang zurueck. */
function rk_geheim_speichern($g)
{
    $p = rk_paths();
    if (!rk_json_schreiben($p['geheim'], $g, 0600)) { return false; }
    $weg = array($p['sicherung_geheim']);
    if (implode('', array_map('strval', $g)) === '') { $weg[] = $p['geheim'] . '.kaputt'; }
    foreach ($weg as $f) { if (is_file($f)) { @unlink($f); } }
    return true;
}

/**
 * Nur die Raeume, die einen Namen und mindestens einen Pfad tragen.
 *
 * DIE NUMMER IST DER PLATZ IN DER TABELLE, nicht der Rang unter den
 * ausgefuellten. Bis 0.9.8 zaehlte hier ein Zaehler ueber die gefuellten
 * Zeilen hoch. Wer dann eine Zeile in der Mitte leerte, verschob alle
 * folgenden um eins:
 *
 *     vorher : 1 Wohnzimmer, 2 Kueche, 3 Bad, 4 Schlafen
 *     nachher: 1 Wohnzimmer, 2 Bad,    3 Schlafen
 *
 * Der virtuelle Eingang mit dem Suchtext \i;R3TAU= zeigte auf 'Bad' und
 * lieferte danach den Wert von 'Schlafen'. Kein Wert fehlt, nichts steht auf
 * '-', keine Meldung erscheint - beide Zahlen sehen aus wie ein Taupunkt.
 *
 * Mit dem Platz als Nummer bleibt eine geleerte Zeile eine Luecke, und die
 * Nummer in Loxone ist dieselbe, die in der Oberflaeche in der Spalte
 * 'Raum' steht.
 */
function rk_raeume()
{
    $cfg = rk_config();
    $out = array();
    foreach ($cfg['raeume'] as $i => $r) {
        if (trim((string) $r['name']) === '') { continue; }
        /* 0.11.44: unter einem ungueltigen gespeicherten Namen wird nichts gelesen - wie bis 0.11.43, als rk_config()
         * ihn leerte; jetzt bleibt er in der Konfiguration stehen und wird gemeldet. */
        $r['haus_name'] = rk_haus_name_gilt($r['haus_name'], 'klima');
        $r['sonne_raum'] = rk_haus_name_gilt($r['sonne_raum'], 'klima');
        /* 0.11.40: ein Raum mit der Quellenart haus/klima ist mit seinem Namen unter haus/klima eingerichtet. */
        $rk_hr = isset($r['quelle_art']) && $r['quelle_art'] === 'haus' && trim((string) $r['haus_name']) !== '';
        if (!$rk_hr && trim((string) $r['pfad_t']) === '' && trim((string) $r['pfad_rf']) === '') { continue; }
        $nr = (int) $i + 1;
        $r['nr'] = $nr;
        $out[$nr] = $r;
    }
    ksort($out);
    return $out;
}

/**
 * 0.11.40 (fremder Pruefer A2): Kann der Einrichtungs-Assistent uebernehmen? Ja, sobald fuer mindestens einen
 * vorgeschlagenen Raum BEIDE Proben seiner Bauarten gelungen sind - dieselbe Bedingung, unter der die Uebernahme
 * einen Raum eintraegt (Probe der Temperatur- und der Feuchte-Bauart). Bis 0.11.39 hingen Knopf und Handler an der
 * ersten Probe ueberhaupt ($ass['probe']): scheiterte die Probe der ersten Bauart, liess sich auch ein Raum einer
 * zweiten, gelungenen Bauart nicht uebernehmen, und der Knopf fehlte.
 */
function rk_ass_uebernehmbar($ass)
{
    if (!is_array($ass) || empty($ass['voll']) || !is_array($ass['voll'])) { return false; }
    $pr = (isset($ass['proben']) && is_array($ass['proben'])) ? $ass['proben'] : array();
    foreach ($ass['voll'] as $v) {
        $tt = (is_array($v) && isset($v['t']['typ'])) ? (string) $v['t']['typ'] : '';
        $ft = (is_array($v) && isset($v['rf']['typ'])) ? (string) $v['rf']['typ'] : '';
        if (!empty($pr['t'][$tt]['ok']) && !empty($pr['rf'][$ft]['ok'])) { return true; }
    }
    return false;
}

function rk_token_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Nur LESEN, nie erzeugen. Fuer den unangemeldeten Endpunkt.
 *
 * rk_token() legt bei Bedarf ein Wortzeichen an und SCHREIBT dafuer die
 * Konfiguration. Aus webfrontend/html/index.php aufgerufen hiesse das: ein
 * Aufruf ohne jede Anmeldung loest einen Schreibvorgang aus. Abgewiesen
 * wuerde er zwar trotzdem - verglichen wuerde gegen ein frisch gewuerfeltes
 * Wortzeichen -, aber ein unangemeldeter Aufruf hat auf der Platte nichts
 * zu suchen. Angelegt wird das Wortzeichen dort, wo jemand angemeldet ist:
 * in der Oberflaeche.
 */
function rk_token_lesen()
{
    /* rk_config(false) - KEIN Schreibvorgang. Bis 0.10.1 stand hier
     * rk_config(), und die legte bei fehlender Datei ein Verzeichnis an und
     * kopierte die Zweitschrift: ein Aufruf mit falschem Wortzeichen, korrekt
     * mit 403 beantwortet, hinterliess eine neue Datei. Gemessen ueber einen
     * echten Webserver, beide PHP-Fassungen. */
    $cfg = rk_config(false);
    $t = $cfg['aktionstoken'];
    return is_string($t) ? trim($t) : '';
}

/**
 * Liest das Wortzeichen und legt eines an, falls noch keines da ist.
 *
 * Bei unlesbarer Konfiguration wird NICHTS angelegt und nichts geschrieben.
 * Genau dieser Weg hat am 28.08.2026 die heile Zweitschrift ueberschrieben:
 * der Reiter Loxone ruft diese Funktion beim Rendern, das leere Wortzeichen
 * loeste das Speichern aus, und gespeichert wurde der Vorgabestand.
 */
function rk_token()
{
    $cfg = rk_config();
    if (rk_config_lage() === 'kaputt') {
        return is_string($cfg['aktionstoken']) ? (string) $cfg['aktionstoken'] : '';
    }
    if (trim((string) $cfg['aktionstoken']) === '') {
        /* C6 (Durchgang 01.10.2026): bis 0.11.13 wurde hier still gewuerfelt -
         * auch auf einer eingerichteten Anlage, deren Token etwa eine
         * Sicherung mit leerem Token geleert hatte. Danach bekam jede Adresse
         * in Loxone 403, und im Protokoll stand nichts (gemessen, Bericht
         * oberflaeche Nr. 5). Jetzt steht es dort, und ein Token, das sich
         * nicht speichern laesst, wird nicht als gueltig angezeigt. */
        /* 0.11.40 (A10): unter der Konfigurationssperre neu lesen - hat ein zweiter Vorgang inzwischen ein Token
         * angelegt, gilt dieses. */
        $rk_sp = rk_config_sperre();
        $cfg = rk_config();
        if (trim((string) $cfg['aktionstoken']) !== '') {
            rk_config_freigeben($rk_sp);
            return (string) $cfg['aktionstoken'];
        }
        $bestand = rk_json_lesen(rk_paths()['config']);
        $cfg['aktionstoken'] = rk_token_erzeugen();
        $rk_tok_ok = rk_config_speichern($cfg);
        rk_config_freigeben($rk_sp);
        if (!$rk_tok_ok) {
            rk_log_gebremst('token_nicht_gespeichert', 'Ein Aktionstoken liess sich nicht speichern - '
                . 'die Konfiguration ist nicht schreibbar. Es wird keine Adresse angezeigt.', 3600);
            return '';
        }
        if (is_array($bestand) && array_diff_key($bestand, array('aktionstoken' => 1))) {
            rk_log('Das Aktionstoken war leer und wurde neu erzeugt. Jede in Loxone eingetragene '
                . 'Adresse (Vorlage, virtuelle Eingaenge) ist damit ungueltig und muss neu eingetragen werden.');
        } else {
            rk_log('Aktionstoken erstmals angelegt.');
        }
    }
    return (string) $cfg['aktionstoken'];
}

/* ==================================================================
 * Das Formularmerkmal gegen fremde Absender
 *
 * Die Oberflaeche liegt hinter der LoxBerry-Anmeldung - und genau deshalb
 * traegt der Browser des Bedieners sie bei JEDEM Formular mit, auch bei
 * einem, das auf einer fremden Seite steht. Die Anmeldung schuetzt also
 * nicht davor, dass jemand anders das Formular abschickt.
 *
 * Bis 0.10.1 gab es dieses Merkmal nicht. wachposten_pruefen.py hat die
 * Linie deshalb STILL uebersprungen und eine leere Tabelle ausgegeben - kein
 * "in Ordnung", sondern gar keine Messung. Ueber den Bestand gezaehlt
 * erschienen 28 von 53 Ordnern, alle 28 mit Wachposten; Raumklima war unter
 * den 25 uebersprungenen. Der Kommentar in htmlauth/index.php behauptete den
 * Schutz derweil woertlich.
 *
 * Was ein fremdes Formular anrichten konnte, an einem laufenden Server
 * gemessen: ein POST auf 'token_neu' wuerfelt das Wortzeichen neu, und der
 * Miniserver bekommt danach ausnahmslos 403 - ein virtueller Ausgang wertet
 * die Antwort nicht aus, der Ausfall bleibt still. Ein POST auf 'speichern'
 * mit 'feld_einst' leert alle zwoelf Raeume; in Loxone sieht danach alles
 * normal aus, weil virtuelle Eingaenge ihren letzten Wert behalten.
 *
 * Das Merkmal ist NICHT der Aktionstoken. Es lebt in einer eigenen Datei
 * unter data/, gehoert nicht in die Sicherungsdatei und darf nie in einer
 * Adresse stehen.
 *
 * ES IST GESPEICHERT, NICHT ABGELEITET - und das hat eine Folge fuer
 * jeden, der diese Linie prueft.
 *
 * Der Hausstandard kennt beide Bauarten. Die VORLAGE leitet das Merkmal
 * aus dem Aktionstoken ab (hash_hmac('sha256', 'formular-v1', $token));
 * ein Pruefstand kann es dort in drei Zeilen nachrechnen und damit einen
 * POST bauen, der den Wachposten passiert. Hier geht das NICHT: das
 * Merkmal wird einmal gewuerfelt und in data/ abgelegt, es laesst sich
 * aus nichts herleiten. Wer einen Zweig hinter dem Wachposten messen
 * will, muss es deshalb LESEN - aus der gerenderten Seite (jedes
 * Formular traegt es als verstecktes Feld) oder aus der Datei -, und
 * nicht ausrechnen. Ein selbst zusammengesetzter POST wird abgewiesen,
 * bevor der Handler anlaeuft; die Messung misst dann den Wachposten und
 * nicht den Fehler, den sie sucht.
 *
 * wirkungstest.py kommt damit zurecht - es liest die versteckten Felder
 * aus dem gerenderten Formular. Selbst gebaute Pruefstuecke tun das
 * nicht von allein.
 *
 * Gewuerfelt statt abgeleitet ist hier Absicht: waere es abgeleitet,
 * haette jeder, der das Wortzeichen einmal gesehen hat - es steht in
 * der Adresse jedes virtuellen Eingangs -, damit auch das
 * Formularmerkmal.
 * ================================================================== */

function rk_formtoken()
{
    $d = rk_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $f = $d . '/formtoken';
    $t = is_file($f) ? trim((string) @file_get_contents($f)) : '';
    if (strlen($t) < 16) {
        $t = rk_token_erzeugen(32);
        @file_put_contents($f, $t);
        @chmod($f, 0600);
    }
    return $t;
}

/* ==================================================================
 * Einmalmeldung fuer die Umleitung nach einem POST
 *
 * Hausstandard (Regeln/04, Docker NG 06.09.2026): jeder POST-Handler endet
 * mit 303 und exit; das Ergebnis - Meldungen, Fehler, Testausgabe,
 * Vorschau des Assistenten - reist in einer Datei im Datenordner, 0600,
 * wird NUR beim GET gelesen und dabei geloescht, und ist nach zwei
 * Minuten verworfen. Bis 0.11.7 wurde die Seite unmittelbar nach dem POST
 * gerendert: Neuladen wiederholte die Aktion (Abruf, neues Wortzeichen,
 * Protokoll leeren).
 * ================================================================== */

function rk_flash_datei()
{
    return rk_paths()['datadir'] . '/einmalmeldung.json';
}

/** Was aus der Vorschau des Assistenten hinaus darf: KEINE Zugangsdaten. */
function rk_flash_ohne_geheimnis($w)
{
    if (!is_array($w)) { return $w; }
    $aus = array();
    foreach ($w as $k => $v) {
        if (is_string($k) && preg_match('/pass|kennwort|token|auth|benutzer|user/i', $k)) { continue; }
        $aus[$k] = rk_flash_ohne_geheimnis($v);
    }
    return $aus;
}

function rk_flash_schreiben($daten)
{
    $daten['ts'] = time();
    if (isset($daten['ass']) && is_array($daten['ass'])) {
        $ms = isset($daten['ass']['ms']) && is_array($daten['ass']['ms']) ? $daten['ass']['ms'] : array();
        $daten['ass'] = rk_flash_ohne_geheimnis($daten['ass']);
        $daten['ass']['ms'] = array(
            'name'    => isset($ms['name']) ? (string) $ms['name'] : '',
            'adresse' => isset($ms['adresse']) ? (string) $ms['adresse'] : '');
    }
    return rk_json_schreiben(rk_flash_datei(), $daten, 0600);
}

/** Liest die Einmalmeldung und LOESCHT sie. null = keine oder zu alt. */
function rk_flash_lesen()
{
    $f = rk_flash_datei();
    if (!is_file($f)) { return null; }
    $d = rk_json_lesen($f);
    @unlink($f);
    if (!is_array($d) || !isset($d['ts'])) { return null; }
    $alter = time() - (int) $d['ts'];
    if ($alter < -5 || $alter > 120) { return null; }
    return $d;
}

/** Traegt die Anfrage das Merkmal? Nur fuer POST-Handler. */
function rk_formtoken_ok()
{
    /* Aus $_POST, nie aus $_REQUEST - sonst traegt auch ein Wert aus der
     * Adresszeile, und der steht in jedem Verlauf. */
    $ist = (isset($_POST['formtoken']) && is_string($_POST['formtoken']))
        ? $_POST['formtoken'] : '';
    $soll = rk_formtoken();
    /* Der leere Fall MUSS vor hash_equals abgefangen werden:
     * hash_equals('', '') ist true. */
    return $soll !== '' && $ist !== '' && hash_equals($soll, $ist);
}

/* ==================================================================
 * Protokoll
 * ================================================================== */

function rk_log($text)
{
    $p = rk_paths();
    if (!is_dir($p['logdir'])) { @mkdir($p['logdir'], 0775, true); }
    /* log/plugins liegt auf einer Ramdisk - eine unbegrenzt wachsende
     * Logdatei frisst Arbeitsspeicher, nicht Plattenplatz. */
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000) {
        $rest = array_slice(file($p['log'], FILE_IGNORE_NEW_LINES) ?: array(), -400);
        @file_put_contents($p['log'], implode("\n", $rest) . "\n");
    }
    @file_put_contents($p['log'], '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n", FILE_APPEND);
}

/** Dieselbe Meldung hoechstens einmal je Zeitfenster. */
function rk_log_gebremst($schluessel, $text, $sekunden = 3600)
{
    $f = rk_paths()['datadir'] . '/.meld_' . preg_replace('/[^a-z0-9_]/i', '', $schluessel);
    $letzte = is_file($f) ? (int) @file_get_contents($f) : 0;
    if (time() - $letzte >= $sekunden) {
        @file_put_contents($f, (string) time());
        rk_log($text);
    }
}

/**
 * Die letzten Zeilen einer Datei, neueste zuerst - rueckwaerts mit fseek.
 * Gemessen an 12.000 Zeilen: file() 0,37 ms und 2 MB, exec("tail") 2,17 ms,
 * fseek 0,05 ms und 0 kB. Ein Prozessstart kostet mehr, als das Einlesen
 * je gespart hat.
 */
function rk_log_ende($datei, $anzahl = 400, $block = 8192)
{
    /* is_file() davor: auf einer frischen Installation gibt es die Datei
     * noch nicht, und '@' haelt die Meldung nur zurueck, solange kein
     * eigener Fehlerbehandler gesetzt ist. */
    if (!is_file($datei)) { return array(); }
    $fp = @fopen($datei, 'rb');
    if ($fp === false) { return array(); }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $puffer = '';
    $zeilen = array();
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fp, $pos, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
        $zeilen = explode("\n", $puffer);
    }
    fclose($fp);
    $zeilen = array_values(array_filter(array_map('rtrim', $zeilen), 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/* ==================================================================
 * Fremde Auskuenfte holen
 * ================================================================== */

/** Einen Punktpfad in einem verschachtelten Feld aufloesen. */
function rk_pfad($daten, $pfad)
{
    $pfad = trim((string) $pfad);
    if ($pfad === '') { return null; }
    foreach (explode('.', $pfad) as $teil) {
        if (is_array($daten) && array_key_exists($teil, $daten)) {
            $daten = $daten[$teil];
        } else {
            return null;
        }
    }
    return (is_array($daten) || is_object($daten)) ? null : $daten;
}

/**
 * Eine JSON-Adresse holen. Rueckgabe: array(Feld|null, Meldung).
 *
 * Ein Fehler ist ein Fehler und kein leerer Wert: wer nicht sagt, dass die
 * Quelle stumm blieb, laesst die Oberflaeche alte Zahlen als aktuelle
 * zeigen.
 */
/**
 * Der Wirt einer Adresse, klein geschrieben und ohne Port. Leer, wenn sich
 * keiner lesen laesst - und ein leerer Wirt darf nie zu jemandem passen.
 */
function rk_wirt($url)
{
    $h = parse_url(trim((string) $url), PHP_URL_HOST);
    return is_string($h) ? strtolower($h) : '';
}

/**
 * Darf diese Adresse die Zugangsdaten aus geheim.json bekommen?
 *
 * ------------------------------------------------------------------------
 * Der Befund vom 30.08.2026. `geheim.json` traegt EINEN Satz Zugangsdaten,
 * und `rk_holen($url, true)` haengte ihn an JEDE Adresse - gleich wem sie
 * gehoert. Seit 0.11.1 legt der Einrichtungs-Assistent dort die
 * ADMINISTRATORDATEN DES MINISERVERS ab; vorher stand dort meist ein
 * Shelly-Zugang.
 *
 * Gemessen mit einem Horcher an einer frei eingetragenen Aussenquelle:
 *
 *     [Authorization] => Basic bG94YWRtaW46U2VockdlaGVpbTEyMw==
 *     entschluesselt:    loxadmin:SehrGeheim123
 *
 * 288 Cron-Laeufe am Tag, bei http:// im Klartext. Der Kommentar in
 * rk_holen() begruendet ausfuehrlich, warum keiner WEITERLEITUNG gefolgt
 * wird - dass die Daten an eine unmittelbar eingetragene Fremdadresse
 * gehen, war nicht bedacht.
 *
 * Erlaubt ist ein Wirt, der in dieser Anlage ohnehin die Zugangsdaten
 * kennt: einer der Raumquellen, oder der Miniserver aus der general.json.
 * Wer seine Aussenwerte vom selben Geraet holt, merkt nichts; wer eine
 * fremde Adresse eintraegt, verschickt nichts mehr.
 * ------------------------------------------------------------------------
 */
function rk_zugang_erlaubt($url, $cfg = null)
{
    $wirt = rk_wirt($url);
    if ($wirt === '') { return false; }
    if (!is_array($cfg)) { $cfg = rk_config(); }

    $bekannt = array();
    foreach ((array) (isset($cfg['raeume']) ? $cfg['raeume'] : array()) as $r) {
        if (!is_array($r)) { continue; }
        foreach (array('quelle', 'quelle_rf') as $k) {
            $w = isset($r[$k]) ? rk_wirt($r[$k]) : '';
            if ($w !== '') { $bekannt[$w] = 1; }
        }
    }
    $w = isset($cfg['quelle']) ? rk_wirt($cfg['quelle']) : '';
    if ($w !== '') { $bekannt[$w] = 1; }
    $ms = rk_miniserver_gewaehlt($cfg);
    if (is_array($ms) && $ms['adresse'] !== '') {
        $bekannt[strtolower($ms['adresse'])] = 1;
    }

    if (isset($bekannt[$wirt])) { return true; }
    $g = rk_geheim();
    if ($g['benutzer'] !== '') {
        rk_log_gebremst('zugang_fremd_' . $wirt,
            'Zugangsdaten NICHT mitgeschickt: ' . $wirt . ' traegt keinen '
            . 'Fuehler dieser Anlage. Sie gehen nur an die Wirte der '
            . 'Raumquellen und an den Miniserver.', 3600);
    }
    return false;
}

function rk_holen($url, $mit_zugang = false)
{
    /* Die Frist gilt fuer den ganzen Lauf, nicht je Abruf. Ist sie
     * abgelaufen, wird nicht mehr gefragt - sonst haengt der Lauf laenger
     * als sein eigener Takt. Ohne gesetzte Frist (Oberflaeche, Reiter
     * Test) aendert sich nichts. */
    $rest = rk_frist_rest();
    if (rk_frist() > 0 && $rest <= 0) { return array(null, 'ZEIT_ABGELAUFEN'); }
    $url = trim((string) $url);
    if ($url === '') { return array(null, 'KEINE_ADRESSE'); }
    if (!preg_match('#^https?://#i', $url)) { return array(null, 'KEINE_ADRESSE'); }
    /* 0.11.33: zeigt die Quelle per https auf einen Miniserver aus der LoxBerry-Einstellung, wird gegen den
     * Loxone-Namen geprueft (rk_ms_tls_ziel); jede andere Adresse wie bisher gegen ihren eigenen Namen. */
    $tls = rk_ms_tls_ziel($url);
    if ($tls !== null && $tls['fehler'] !== '') { return array(null, $tls['fehler'] === 'streng' ? 'TLS_MINISERVER' : 'NICHT_ERREICHBAR'); }

    /* Ohne Fassungsnummer: eine Zahl an dieser Stelle wird beim naechsten
     * Release vergessen und widerspricht dann der plugin.cfg. */
    $kopf = array('Accept: application/json',
                  'User-Agent: LoxBerry-Raumklima');
    if ($mit_zugang) {
        $g = rk_geheim();
        if ($g['benutzer'] !== '') {
            $kopf[] = 'Authorization: Basic '
                    . base64_encode($g['benutzer'] . ':' . $g['passwort']);
        }
    }

    if (function_exists('curl_init')) {
        /* ------------------------------------------------------------------
         * Obergrenze fuer die Antwort. Bis 0.11.1 gab es nur eine Zeitschranke
         * von 12 Sekunden - und ein LAN-Geraet schafft darin sehr viel.
         * Gemessen am 30.08.2026 gegen eine Quelle, die 40 MB lieferte, bei
         * memory_limit=128M: Speicherspitze 84 MB. Ein Gateway, das statt
         * JSON sein Protokoll ausliefert, bringt damit den Cron-Lauf mit
         * einem Fatal error zu Fall - und ueber ?aktion=abrufen den
         * Webarbeiter gleich mit.
         *
         * CURLOPT_MAXFILESIZE allein reicht nicht: es greift nur, wenn der
         * Server eine Laenge ANKUENDIGT. Deshalb zusaetzlich eine eigene
         * Schreibfunktion, die abbricht, sobald das Empfangene zu gross wird.
         * ------------------------------------------------------------------ */
        $grenze = RK_ANTWORT_MAX;
        $text = '';
        $zuviel = false;
        /* Die Schranken je Abruf, gedeckelt durch die verbleibende Frist. */
        $zeit = 12;
        $verb = 6;
        if (rk_frist() > 0) {
            $zeit = max(2, min($zeit, (int) $rest));
            $verb = max(1, min($verb, $zeit));
        }
        $ch = curl_init($tls !== null ? $tls['url'] : $url);
        if ($tls !== null) { curl_setopt_array($ch, $tls['curl']); }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $kopf);
        curl_setopt($ch, CURLOPT_TIMEOUT, $zeit);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $verb);
        curl_setopt($ch, CURLOPT_MAXFILESIZE, $grenze);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION,
            function ($ch2, $stueck) use (&$text, &$zuviel, $grenze) {
                $n = strlen($stueck);
                if (strlen($text) + $n > $grenze) {
                    $zuviel = true;
                    return 0;   /* 0 heisst: abbrechen */
                }
                $text .= $stueck;
                return $n;
            });
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fehler = curl_error($ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        if ($zuviel) {
            rk_log_gebremst('antwort_zu_gross_' . rk_wirt($url),
                'Antwort von ' . rk_wirt($url) . ' ueberschreitet '
                . $grenze . ' Byte - abgebrochen. Liefert die Quelle wirklich '
                . 'JSON?', 3600);
            return array(null, 'ANTWORT_ZU_GROSS');
        }
        if ($ok === false && $text === '') { return array(null, 'NICHT_ERREICHBAR'); }
    } else {
        /* follow_location=0 ist kein Schoenheitsfehler, sondern gleicht die
         * beiden Wege an. Oben wird CURLOPT_FOLLOWLOCATION nicht gesetzt,
         * curl folgt also KEINER Weiterleitung. file_get_contents folgt von
         * sich aus (bis zu 20-mal) UND schickt den mitgegebenen Kopf erneut -
         * samt 'Authorization: Basic'. Eine Quelle koennte damit auf einen
         * fremden Rechner weiterleiten und bekaeme die Zugangsdaten dorthin
         * geliefert; wohin weitergeleitet wird, bestimmt die Quelle, nicht
         * der Betreiber. Ohne diese Zeile haengt es also davon ab, ob
         * php-curl geladen ist, ob die Zugangsdaten abfliessen koennen. */
        $ctx_opt = array('http' => array(
            'timeout' => (rk_frist() > 0 ? max(2, min(12, (int) $rest)) : 12),
            'header' => implode("\r\n", $kopf), 'ignore_errors' => true,
            'follow_location' => 0, 'max_redirects' => 1));
        if ($tls !== null) { $ctx_opt['ssl'] = $tls['ssl']; }
        $ctx = stream_context_create($ctx_opt);
        /* Dieselbe Obergrenze wie im curl-Zweig - sonst haengt es davon ab,
         * ob php-curl geladen ist, ob eine Quelle den Lauf umbringen kann.
         * Ein Byte mehr als die Grenze wird geholt, damit sich "genau voll"
         * von "abgeschnitten" unterscheiden laesst. */
        /* Bauart A (Durchgang 01.10.2026, C5): fopen() und stream_get_meta_data()
         * statt der vordefinierten Kopfzeilen-Variable von PHP. PHP 8.5 meldet
         * diese schon beim Uebersetzen als ueberholt (Pruefkette: zwei Meldungen
         * je Einbindung), PHP 9 soll sie abschaffen - dann hiesse jeder Code 0,
         * und eine Fehlerseite mit 404 oder 500 ginge wieder als Daten durch
         * (der stumme Raum ohne Meldung aus 0.11.2). Bauform ap_http_abruf()
         * (APC-UPS 1.2.17). 'ignore_errors' liefert auch bei 4xx/5xx einen
         * Datenstrom; es gilt die letzte Statuszeile (rk_http_code()). */
        $fp = @fopen($url, 'rb', false, $ctx);
        if ($fp === false) { return array(null, 'NICHT_ERREICHBAR'); }
        $meta = @stream_get_meta_data($fp);
        $text = @stream_get_contents($fp, RK_ANTWORT_MAX + 1);
        @fclose($fp);
        if (is_string($text) && strlen($text) > RK_ANTWORT_MAX) {
            rk_log_gebremst('antwort_zu_gross_' . rk_wirt($url),
                'Antwort von ' . rk_wirt($url) . ' ueberschreitet '
                . RK_ANTWORT_MAX . ' Byte - abgebrochen. Liefert die Quelle '
                . 'wirklich JSON?', 3600);
            return array(null, 'ANTWORT_ZU_GROSS');
        }
        $code = rk_http_code($meta);
        if ($text === false) { return array(null, 'NICHT_ERREICHBAR'); }
    }
    if ($code === 401 || $code === 403) { return array(null, 'ZUGANG_ABGELEHNT'); }
    /* Jeder andere Fehlercode ebenfalls. Bis 0.11.2 ging eine Antwort mit
     * 404, 500 oder 502 unbesehen durch json_decode(): der Pfad wurde nicht
     * gefunden, der Raum stand auf ok=0, und in meldungen stand NICHTS -
     * der Anwender sah einen stummen Raum ohne Grund und suchte am Pfad.
     * rk_struktur_holen() macht es seit jeher richtig. */
    if ($code > 0 && ($code < 200 || $code > 299)) {
        /* Die Nummer gehoert ins Protokoll, nicht in den Meldungscode:
         * der wird ueber rk_t('MELD.' . <code>) in einen Satz
         * uebersetzt, und ein je Fehlercode anderer Schluessel haette
         * in den Sprachdateien nie einen. */
        rk_log_gebremst('http_' . rk_wirt($url) . '_' . (int) $code,
            'Die Quelle ' . rk_wirt($url) . ' hat mit HTTP ' . (int) $code
            . ' geantwortet. Es wurde kein Wert uebernommen.', 3600);
        return array(null, 'HTTP_FEHLER');
    }
    $d = json_decode((string) $text, true);
    if (!is_array($d)) {
        /* Kommt HTML statt JSON zurueck, hat ein Anmeldeportal oder ein
         * Gateway geantwortet und nicht die Quelle. Das gehoert
         * unterschieden, sonst sucht man den Fehler am Pfad. */
        $anfang = ltrim(substr((string) $text, 0, 40));
        if ($anfang !== '' && $anfang[0] === '<') { return array(null, 'HTML_STATT_JSON'); }
        return array(null, 'KEIN_JSON');
    }
    return array($d, '');
}

/* ==================================================================
 * Der Miniserver als Quelle
 *
 * ------------------------------------------------------------------
 * Warum dieser Weg, und warum nicht die Fuehler selbst
 * ------------------------------------------------------------------
 *
 * Ein Shelly H&T Gen3 ist ein BATTERIEGERAET. Es schlaeft und meldet sich
 * nur bei Ereignissen; es publiziert dann ueber MQTT nach
 * `shellyhtg3-<Name>/events/rpc`, und das LoxBerry-Gateway fuellt daraus
 * virtuelle Eingaenge. Ein HTTP-Abruf auf seine Adresse laeuft in die
 * Zeitschranke, weil dort meistens niemand horcht. Das Modell "Adresse
 * eintragen und Pfad" kann solche Fuehler prinzipiell nicht erreichen.
 *
 * Im Miniserver stehen die Werte aber laengst. Am 29.08.2026 an einer
 * Anlage mit zwoelf solcher Fuehler abgelesen:
 *
 *     Baustein "01) Temperatur Kueche"        ->  "27.2 °C"
 *     Baustein "02) Luftfeuchtigkeit Kueche"  ->  "51 % - gut"
 *
 * Beide Formen liest rk_zahl_aus() ohne Aenderung; die Gegenprobe
 * ("keine Verbindung", "--") ergibt null. Der Weg ueber den Miniserver ist
 * damit der richtige - nicht als Notnagel, sondern weil dort die Werte
 * aller Fuehler zusammenlaufen, gleich wie sie hereinkommen.
 *
 * Die Adresse und die Zugangsdaten stehen in der general.json des
 * LoxBerry; niemand muss sie ein zweites Mal eintragen. Das Muster ist aus
 * dem Beschattungswaechter uebernommen, der denselben Weg geht.
 * ================================================================== */

/** Die Miniserver, die LoxBerry kennt. Leeres Feld, wenn keiner da ist. */
function rk_miniserver()
{
    $p = rk_paths();
    if ($p['home'] === '') { return array(); }
    $j = rk_json_lesen($p['home'] . '/config/system/general.json');
    if (empty($j['Miniserver']) || !is_array($j['Miniserver'])) { return array(); }
    $aus = array();
    foreach ($j['Miniserver'] as $nr => $ms) {
        if (!is_array($ms)) { continue; }
        $adresse = '';
        foreach (array('Ipaddress', 'IPAddress') as $k) {
            if (!empty($ms[$k])) { $adresse = (string) $ms[$k]; break; }
        }
        if ($adresse === '') { continue; }
        /* ------------------------------------------------------------
         * HTTPS wird GELESEN, nicht angenommen.
         *
         * Bis 0.11.1 las rk_miniserver() nur `Port` und rk_ms_url() baute
         * fest 'http://'. Die general.json von LoxBerry fuehrt aber
         * `Porthttps` und `Preferhttps`; steht das zweite auf 1, redet das
         * Plugin Klartext gegen einen Port, der TLS erwartet. Gemessen am
         * 30.08.2026 mit Preferhttps=1: MELD.MS_STUMM, obwohl der Server
         * antwortete - und der Anwender hat kein Feld, um das zu
         * berichtigen. Selbst wenn die Suche gelaenge, stuende in
         * quelle/quelle_rf eine http://-Adresse, die bei jedem Cron-Lauf
         * scheitert.
         * ------------------------------------------------------------ */
        $https = false;
        foreach (array('Preferhttps', 'PreferHttps', 'preferhttps') as $k) {
            if (isset($ms[$k])) {
                $https = in_array((string) $ms[$k], array('1', 'true'), true);
                break;
            }
        }
        $port_https = 443;
        foreach (array('Porthttps', 'PortHttps', 'porthttps') as $k) {
            if (!empty($ms[$k])) { $port_https = (int) $ms[$k]; break; }
        }
        $aus[] = array(
            'nr'      => (string) $nr,
            'name'    => !empty($ms['Name']) ? (string) $ms['Name'] : ('Miniserver ' . $nr),
            'adresse' => $adresse,
            'https'   => $https ? 1 : 0,
            'port'    => $https ? $port_https
                         : (!empty($ms['Port']) ? (int) $ms['Port'] : 80),
            'user'    => rk_ms_zugang($ms, 'Admin_raw', 'Admin', 'Username'),
            'pass'    => rk_ms_zugang($ms, 'Pass_raw', 'Pass', 'Password'),
        );
    }
    return $aus;
}

/**
 * Ein Zugangsfeld des Miniservers im Klartext.
 *
 * LoxBerry fuehrt Benutzer und Passwort zweimal: 'Admin'/'Pass' fuer die
 * Adresse kodiert (aus '!' wird '%21'), 'Admin_raw'/'Pass_raw' im Klartext
 * (LoxBerry::System, read_generaljson). Bis 0.11.30 nahm das Plugin das
 * kodierte Feld fuer die Basic-Anmeldung - ein Passwort mit Sonderzeichen
 * ergab HTTP 401. Gefunden als Bauart von Beschattungswaechter Issue #2
 * (09.11.2026). Vorrang hat das Klartextfeld; fehlt es (aeltere Anlage),
 * wird das kodierte Feld zurueckgewandelt. rawurldecode, nicht urldecode:
 * ein '+' im Passwort bleibt ein '+'. Der dritte Name ist die alte
 * Schreibweise und war nie kodiert.
 */
function rk_ms_zugang(array $ms, $roh, $kodiert, $alt)
{
    if (isset($ms[$roh]) && is_scalar($ms[$roh]) && (string) $ms[$roh] !== '') {
        return (string) $ms[$roh];
    }
    if (isset($ms[$kodiert]) && is_scalar($ms[$kodiert]) && (string) $ms[$kodiert] !== '') {
        return rawurldecode((string) $ms[$kodiert]);
    }
    if (isset($ms[$alt]) && is_scalar($ms[$alt]) && (string) $ms[$alt] !== '') {
        return (string) $ms[$alt];
    }
    return '';
}

/** Den eingestellten Miniserver auswaehlen, sonst den ersten. */
function rk_miniserver_gewaehlt($cfg, ?array $alle = null)
{
    if ($alle === null) { $alle = rk_miniserver(); }
    if (!$alle) { return null; }
    $nr = isset($cfg['ms_nr']) ? trim((string) $cfg['ms_nr']) : '';
    if ($nr !== '') {
        foreach ($alle as $m) { if ($m['nr'] === $nr) { return $m; } }
    }
    /* reset(), nicht [0]: rk_miniserver() liefert zwar eine Liste, aber ein
     * Aufrufer darf sie gefiltert haben - dann gibt es keinen Schluessel 0. */
    return reset($alle);
}

/** Die Adresse eines Miniserver-Aufrufs. An EINER Stelle. */
function rk_ms_url($ms, $pfad)
{
    /* Das Schema kommt aus der general.json, nicht aus einer Annahme -
     * siehe rk_miniserver(). Aeltere Aufrufer, die kein 'https' im Feld
     * haben, bekommen wie bisher http. */
    $schema = !empty($ms['https']) ? 'https://' : 'http://';
    return $schema . $ms['adresse'] . ':' . (int) $ms['port'] . '/'
         . ltrim((string) $pfad, '/');
}

/**
 * https auf die IPv4-Adresse eines Miniservers aus der LoxBerry-Einstellung geht ueber mstls_weg(), hier immer streng:
 * ungeprueft wird nicht verbunden. Rueckgabe: null = nichts zu tun, sonst das Ergebnis von mstls_weg(). Jede andere
 * Adresse wird wie bisher gegen ihren eigenen Namen geprueft.
 */
function rk_ms_tls_ziel($url)
{
    static $stumm = array();
    if (!preg_match('#^https://(\d{1,3}(?:\.\d{1,3}){3})(?::(\d+))?(/.*)?\z#i', (string) $url, $m)) {
        return null;
    }
    $ist_ms = false;
    foreach (rk_miniserver() as $ms) {
        if ((string) $ms['adresse'] === $m[1]) { $ist_ms = true; break; }
    }
    if (!$ist_ms) { return null; }
    $schl = $m[1] . ':' . (isset($m[2]) ? $m[2] : '');
    if (isset($stumm[$schl])) { return $stumm[$schl]; }
    $weg = mstls_weg($url, true, 4);
    if ($weg['fehler'] === 'keine') { $stumm[$schl] = $weg; }
    return $weg;
}

/**
 * Einen Aufruf an den Miniserver. Rueckgabe: array(code, roh, fehler).
 *
 * Die Zugangsdaten gehen in den KOPF, nicht in die Adresse: eine Adresse
 * landet im Protokoll jedes Webservers und in jedem Verlauf, ein Kopf
 * nicht. Derselbe Satz steht im Beschattungswaechter.
 */
function rk_ms_holen($ms, $pfad, $zeit = 12)
{
    $url = rk_ms_url($ms, $pfad);
    /* 0.11.33: HTTPS zum Miniserver ueber den Loxone-Namen, mit Pruefung (rk_ms_tls_ziel). */
    $tls = rk_ms_tls_ziel($url);
    if ($tls !== null && $tls['fehler'] !== '') { return array(0, '', rk_t($tls['fehler'] === 'streng' ? 'TEST.E_TLS_MINISERVER' : 'TEST.E_KEINE_ANTWORT')); }
    $kopf = array('Accept: application/json', 'User-Agent: LoxBerry-Raumklima');
    if ($ms['user'] !== '') {
        $kopf[] = 'Authorization: Basic '
                . base64_encode($ms['user'] . ':' . $ms['pass']);
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($tls !== null ? $tls['url'] : $url);
        if ($tls !== null) { curl_setopt_array($ch, $tls['curl']); }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $kopf);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int) $zeit);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(8, (int) $zeit));
        $roh = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fehler = curl_error($ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        if ($roh === false) { return array(0, '', $fehler !== '' ? $fehler : rk_t('TEST.E_KEINE_ANTWORT')); }
        return array($code, (string) $roh, '');
    }
    /* follow_location = 0 aus demselben Grund wie in rk_holen(): der Kopf
     * mit den Zugangsdaten darf keiner fremden Weiterleitung folgen. */
    $ctx_opt = array('http' => array(
        'timeout' => (int) $zeit, 'header' => implode("\r\n", $kopf),
        'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1));
    if ($tls !== null) { $ctx_opt['ssl'] = $tls['ssl']; }
    $ctx = stream_context_create($ctx_opt);
    /* Bauart A (Durchgang 01.10.2026, C5): wie in rk_holen(). */
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) { return array(0, '', rk_t('TEST.E_KEINE_ANTWORT')); }
    $meta = @stream_get_meta_data($fp);
    $roh = @stream_get_contents($fp);
    @fclose($fp);
    if ($roh === false) { return array(0, '', rk_t('TEST.E_KEINE_ANTWORT')); }
    return array(rk_http_code($meta), (string) $roh, '');
}

/** Der HTTP-Code aus den Kopfzeilen eines Datenstroms; die letzte Statuszeile gilt (C5). */
function rk_http_code($meta)
{
    $code = 0;
    $kopf = (is_array($meta) && isset($meta['wrapper_data']) && is_array($meta['wrapper_data']))
        ? $meta['wrapper_data'] : array();
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+(\d{3})#', $z, $m)) { $code = (int) $m[1]; }
    }
    return $code;
}

/**
 * Die Strukturdatei holen und in Raeume und Bausteine zerlegen.
 *
 * Rueckgabe: array(ok, Meldungsschluessel, Raeume, Bausteine)
 *   Raeume    uuid => Name
 *   Bausteine Liste aus array(uuid, name, raum, kategorie, typ)
 */
function rk_struktur_holen($ms, $zeit = 30)
{
    if (!is_array($ms)) { return array(0, 'MELD.MS_KEINER', array(), array()); }
    list($code, $roh, $fehler) = rk_ms_holen($ms, 'data/LoxAPP3.json', $zeit);
    if ($code === 0)   { return array(0, 'MELD.MS_STUMM', array(), array()); }
    if ($code === 401) { return array(0, 'MELD.MS_401', array(), array()); }
    if ($code !== 200) { return array(0, 'MELD.MS_HTTP', array(), array()); }
    $j = json_decode($roh, true);
    if (!is_array($j) || empty($j['controls'])) {
        return array(0, 'MELD.MS_KEIN_JSON', array(), array());
    }
    $raeume = array();
    foreach ((array) (isset($j['rooms']) ? $j['rooms'] : array()) as $u => $r) {
        if (is_array($r) && isset($r['name'])) { $raeume[(string) $u] = (string) $r['name']; }
    }
    $kat = array();
    foreach ((array) (isset($j['cats']) ? $j['cats'] : array()) as $u => $c) {
        if (is_array($c) && isset($c['name'])) { $kat[(string) $u] = (string) $c['name']; }
    }
    $bausteine = array();
    foreach ($j['controls'] as $u => $c) {
        if (!is_array($c) || !isset($c['name'])) { continue; }
        $ru = isset($c['room']) ? (string) $c['room'] : '';
        $cu = isset($c['cat']) ? (string) $c['cat'] : '';
        $bausteine[] = array(
            'uuid' => (string) $u,
            'name' => (string) $c['name'],
            'raum' => isset($raeume[$ru]) ? $raeume[$ru] : '',
            'kategorie' => isset($kat[$cu]) ? $kat[$cu] : '',
            'typ'  => isset($c['type']) ? (string) $c['type'] : '',
        );
    }
    return array(1, '', $raeume, $bausteine);
}

/**
 * Je Raum den Temperatur- und den Feuchtebaustein vorschlagen.
 *
 * ZUGEORDNET WIRD UEBER DEN RAUM, NICHT UEBER DEN NAMEN. An einer echten
 * Anlage heissen dieselben Kacheln je nach Raum ganz verschieden - mal
 * nach dem Zimmer, mal nach der Person, die darin wohnt, mal nach dem
 * Stockwerk:
 *
 *     "01) Temperatur Kueche"       "01) Temperatur OG Kinderzimmer"
 *     "01) Temperatur Arbeitsraum"  "01) Temperatur OG Schlafzimmer"
 *
 * (Die Beispiele trugen bis 0.11.2 die Vornamen aus dem Haushalt, an dem
 * gemessen wurde - in ausgeliefertem Quelltext haben die nichts zu
 * suchen.)
 *
 * Ueber den Namen ginge die Zuordnung also schief, ueber den Raum nicht.
 * Der Name entscheidet nur, WELCHE der beiden Groessen ein Baustein traegt.
 *
 * Gibt es in einem Raum mehrere Bewerber, wird der erste genommen UND die
 * Zahl gemeldet - eine stille Auswahl unter mehreren ist eine Entscheidung,
 * die der Anwender treffen muss, nicht das Plugin.
 */
function rk_fuehler_vorschlag($bausteine, $nur_kategorie = '')
{
    $t_wort  = array('temperatur', 'temp');
    $rf_wort = array('luftfeuchtigkeit', 'feuchtigkeit', 'feuchte', 'humidity');
    /* Kein Bewerber sein duerfen die abgeleiteten Merker - sie tragen
     * dieselben Woerter und sind doch keine Messwerte. */
    /* 'lueften' UND 'lüften': mb_strtolower_ersatz() bildet Ü auf ü ab, aus
     * `Lüften` wird also `lüften` und nie `lueften`. Das Ausschlusswort
     * konnte damit nie greifen. An der Anlage vom 30.08.2026 fiel es nicht
     * auf, weil die Kacheln `Lüften sinnvoll (außen trockener)` heissen und
     * schon `sinnvoll` sie ausschliesst - ein Merker namens `Lüften Feuchte`
     * waere dagegen als Feuchtequelle eingetragen worden, und der Raum
     * haette dauerhaft 1 % relative Feuchte gemeldet. */
    $nicht = array('schimmel', 'lueften', "l\xc3\xbcften", 'sinnvoll', 'gefahr',
                   'warnung', 'taupunkt', 'soll', 'ziel');
    $raeume = array();
    foreach ($bausteine as $b) {
        if ($b['raum'] === '') { continue; }
        /* 0.11.32 (Issue #1): Eine Intelligente Raumregelung ist kein
         * Fuehler, auch wenn ihr Name "Temperatur" traegt. Gemessen am
         * 10.11.2026 an 18 Raumregelungen (Firmware dieser Anlage):
         * `jdev/sps/io/<uuid>/all` antwortet mit LL.value = 0.000 (das ist
         * der Ausgang H, nicht die Raumtemperatur; tempActual lag zugleich
         * zwischen 17,9 und 22,2 Grad). Als Bewerber haette der Assistent
         * also 0 Grad eingetragen. Gezaehlt wird sie in
         * rk_raumregelungen_ohne_fuehler(). */
        if (isset($b['typ']) && $b['typ'] === 'IRoomControllerV2') { continue; }
        if ($nur_kategorie !== ''
            && stripos($b['kategorie'], $nur_kategorie) === false) { continue; }
        $n = mb_strtolower_ersatz($b['name']);
        foreach ($nicht as $w) { if (strpos($n, $w) !== false) { continue 2; } }
        $ist_t = false; $ist_rf = false;
        foreach ($rf_wort as $w) { if (strpos($n, $w) !== false) { $ist_rf = true; break; } }
        if (!$ist_rf) {
            foreach ($t_wort as $w) { if (strpos($n, $w) !== false) { $ist_t = true; break; } }
        }
        if (!$ist_t && !$ist_rf) { continue; }
        $r = $b['raum'];
        if (!isset($raeume[$r])) {
            $raeume[$r] = array('raum' => $r, 't' => null, 'rf' => null,
                                't_mehr' => 0, 'rf_mehr' => 0);
        }
        $k = $ist_rf ? 'rf' : 't';
        if ($raeume[$r][$k] === null) { $raeume[$r][$k] = $b; }
        else { $raeume[$r][$k . '_mehr']++; }
    }
    ksort($raeume);
    return array_values($raeume);
}

/**
 * Wie viele Intelligente Raumregelungen stehen in einem Raum, fuer den die
 * Suche keinen vollstaendigen Vorschlag (Temperatur UND Feuchte) hat?
 *
 * ------------------------------------------------------------------------
 * 0.11.32, Issue #1: Wer Homematic ueber ccu-jack und das MQTT-Gateway
 * einbindet, haengt die Fuehler oft nur an die Eingaenge der Raumregelung
 * und gibt die virtuellen Eingaenge nicht in die Visualisierung. Dann
 * stehen sie nicht in der Strukturdatei, und die Suche findet nichts.
 *
 * Die Werte der Raumregelung selbst lassen sich ueber HTTP nicht lesen -
 * gemessen am 10.11.2026 an 18 Raumregelungen: die Zustands-UUID von
 * tempActual und humidityActual antwortet auf `jdev/sps/io/<uuid>`,
 * `.../state` und `.../all` mit Code 404, und `jdev/sps/io/<baustein>/all`
 * fuehrt die beiden Zustaende nicht. Sie kommen nur ueber die
 * Websocket-Statusmeldungen.
 *
 * Lesbar ist dagegen der virtuelle Eingang UEBER SEINEN NAMEN, auch wenn er
 * nicht in der Strukturdatei steht: `jdev/sps/io/<Name>/all` antwortete am
 * selben Tag an zwei nicht visualisierten Gateway-Eingaengen mit Code 200
 * und der Zahl unter LL.value. Die Oberflaeche nennt deshalb diese Zahl und
 * den Weg zum Eintragen von Hand; sie schreibt nichts.
 * ------------------------------------------------------------------------
 */
function rk_raumregelungen_ohne_fuehler($bausteine, $vorschlag)
{
    $voll = array();
    foreach ((array) $vorschlag as $v) {
        if (is_array($v) && !empty($v['t']) && !empty($v['rf'])) {
            $voll[mb_strtolower_ersatz(trim((string) $v['raum']))] = 1;
        }
    }
    $n = 0;
    foreach ((array) $bausteine as $b) {
        if (!is_array($b) || !isset($b['typ']) || $b['typ'] !== 'IRoomControllerV2') { continue; }
        $r = mb_strtolower_ersatz(trim(isset($b['raum']) ? (string) $b['raum'] : ''));
        if ($r === '' || !isset($voll[$r])) { $n++; }
    }
    return $n;
}

/**
 * Kleinschreibung ohne mbstring.
 *
 * `mb_strtolower` ist auf einem LoxBerry nicht garantiert geladen - das
 * steht seit der Govee-Sitzung in den Hausregeln, und es war dort die
 * einzige mb_-Stelle im ganzen Plugin. Fuer die Woerter, nach denen hier
 * gesucht wird, reicht ASCII plus die deutschen Umlaute.
 */
function mb_strtolower_ersatz($s)
{
    /* NICHT strtolower(): das ist bis PHP 8.1 gebietsschema-abhaengig und
     * bildet unter einem Einbyte-Gebietsschema auch das Byte 0xC3 der
     * UTF-8-Folge mit ab. Aus "L" + 0xC3 0xBC + "ften" wurde dann 0xE3,
     * das Ausschlusswort griff nicht mehr, und der Assistent trug einen
     * Merker namens "Lueften Feuchte" als Feuchtequelle ein - der Raum
     * meldete danach dauerhaft 1 % relative Feuchte. Gemessen am
     * 05.09.2026 unter PHP 7.4.33 mit LC_CTYPE German_Germany.1252: der
     * eigene Selbsttest fiel an genau dieser Stelle durch, unter 8.4.24
     * nicht. strtr() mit ausgeschriebenen Tabellen kennt kein
     * Gebietsschema und arbeitet Byte fuer Byte. */
    $s = strtr((string) $s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
                            'abcdefghijklmnopqrstuvwxyz');
    return strtr($s, array("\xc3\x84" => "\xc3\xa4", "\xc3\x96" => "\xc3\xb6",
                           "\xc3\x9c" => "\xc3\xbc"));
}

/**
 * Einen einzelnen Baustein am Miniserver ablesen - und den Pfad in der
 * Antwort MESSEN, nicht annehmen.
 *
 * Der Umschlag von `jdev/sps/io/<uuid>/all` ist dokumentiert als
 * `{"LL":{"control":…,"value":…,"Code":"200"}}`. Dokumentiert ist aber
 * nicht gemessen: welche Felder wirklich kommen, sagt nur die Anlage. Diese
 * Funktion holt die Antwort und sucht darin selbst den Pfad, unter dem eine
 * lesbare Zahl steht. Was der Assistent danach eintraegt, ist damit an der
 * eigenen Anlage abgelesen.
 *
 * Rueckgabe: array(ok, Meldung, Pfad, Rohwert, Zahl)
 */
function rk_ms_probe($ms, $uuid, $zeit = 12)
{
    list($code, $roh, $fehler) = rk_ms_holen($ms, 'jdev/sps/io/' . rawurlencode($uuid) . '/all', $zeit);
    if ($code === 0)   { return array(0, 'MELD.MS_STUMM', '', '', null); }
    if ($code === 401) { return array(0, 'MELD.MS_401', '', '', null); }
    if ($code !== 200) { return array(0, 'MELD.MS_HTTP', '', '', null); }
    $j = json_decode($roh, true);
    if (!is_array($j)) { return array(0, 'MELD.MS_KEIN_JSON', '', substr($roh, 0, 60), null); }
    list($pok, $pfad, $wert) = rk_wert_pfad($j);
    if (!$pok) {
        return array(0, 'MELD.MS_KEINE_ZAHL', '',
                     $wert !== '' ? $wert : substr($roh, 0, 80), null);
    }
    return array(1, '', $pfad, $wert, rk_zahl_aus($wert));
}

/**
 * Ist dieser Raumplatz wirklich frei?
 *
 * ------------------------------------------------------------------------
 * Bis 0.11.1 stand die Bedingung im Assistenten und sah nur auf drei
 * Felder: `name`, `pfad_t`, `pfad_rf`. Ein Platz, in den jemand von Hand
 * eine Adresse eingetragen hatte, aber noch keinen Namen, galt damit als
 * frei. Gemessen am 30.08.2026 mit `quelle = http://192.0.2.66/rpc/
 * Shelly.GetStatus` und sonst leerem Platz: nach der Uebernahme stand dort
 * der Miniserver, die von Hand eingetragene Shelly-Adresse war weg.
 * (Die Adresse ist fuer diese Aufzeichnung durch die Dokumentationsadresse
 * aus RFC 5737 ersetzt; gemessen wurde an einem echten Shelly.)
 *
 * Frei ist ein Platz, in dem NICHTS steht, was jemand eingetragen haben
 * koennte. Die Zahlenfelder zaehlen nicht mit - sie tragen Vorgabewerte,
 * und ein Platz, an dem nur die Vorgabe steht, ist unberuehrt.
 * ------------------------------------------------------------------------
 */
function rk_platz_frei($r)
{
    if (!is_array($r)) { return true; }
    foreach (array('name', 'quelle', 'quelle_rf', 'pfad_t', 'pfad_rf',
                   'pfad_co2', 'pfad_fenster', 'pfad_zuluft', 'haus_name', 'sonne_raum') as $k) {     // 0.11.40: Haus-Namen
        if (isset($r[$k]) && trim((string) $r[$k]) !== '') { return false; }
    }
    return true;
}

/**
 * Zwei Raumnamen vergleichen - so, wie sie nach dem Speichern dastehen.
 *
 * ------------------------------------------------------------------------
 * Der Assistent verglich bis 0.11.1 `trim($eintrag) === $loxone_name` und
 * schrieb danach den UNGETRIMMTEN Loxone-Namen. rk_config() trimmt beim
 * naechsten Lesen - der Waechter "Raum steht schon" fand seinen eigenen
 * Eintrag also nie wieder. Gemessen mit einem Loxone-Raum `'Dachboden '`:
 *
 *     vorher : ['Dachboden ', 'EG Gast', ..., 'EG Wohnzimmer', ...]
 *     nachher: ['Dachboden',  'EG Gast', ..., 'Dachboden ',    ...]
 *
 * `Dachboden` stand zweimal, `EG Wohnzimmer` war weg - und der Suchtext in
 * Loxone zeigte danach auf den falschen Raum.
 *
 * Verglichen wird getrimmt und ohne Ruecksicht auf Gross- und
 * Kleinschreibung: `Küche` und `küche` sind derselbe Raum, und zwei Zeilen
 * dafuer anzulegen waere nie das, was jemand wollte.
 * ------------------------------------------------------------------------
 */
function rk_raum_gleich($a, $b)
{
    $a = trim((string) $a);
    $b = trim((string) $b);
    if ($a === '' || $b === '') { return false; }
    return mb_strtolower_ersatz($a) === mb_strtolower_ersatz($b);
}

/**
 * Je BAUSTEINART eine Probe - fuer Temperatur und Feuchte getrennt.
 *
 * ------------------------------------------------------------------------
 * Der Befund vom 30.08.2026. Bis 0.11.1 machte der Assistent GENAU EINE
 * Probe, am ersten Temperaturbaustein, und trug deren Pfad in `pfad_t` UND
 * `pfad_rf` ein - fuer alle zwoelf Raeume. Auf der Seite stand dazu "an
 * deiner Anlage abgelesen, nicht angenommen". Fuer die Feuchte war genau
 * das nicht wahr. Gemessen mit einem Feuchtebaustein anderer Bauart:
 *
 *     Probe T : ok=1 pfad=LL.value               roh=19.7 °C
 *     Probe RF: ok=1 pfad=daten.zustand.aktuell  roh=45 % - gut
 *     eingetragen wurde aber pfad_rf = LL.value  ->  ergibt NULL
 *
 * Der Raum bekaeme nie einen Feuchtewert - keine Schimmelbewertung, kein
 * Taupunkt, keine Lueftungsempfehlung. Das ist der Kern des Plugins.
 *
 * Alle 24 Bausteine zu proben waere ehrlich, aber zu langsam: 24 Abrufe zu
 * je 12 Sekunden Zeitschranke sind im schlimmsten Fall fuenf Minuten, und
 * so lange wartet kein Webarbeiter. Geprobt wird deshalb EIN Vertreter je
 * (Groesse, Loxone-Bauart). An der eigenen Anlage sind alle Fuehler
 * `TextState`, das sind zwei Abrufe; eine gemischte Anlage kostet ein paar
 * mehr. Die Zahl der Proben ist damit durch die Zahl der Bauarten begrenzt
 * und nicht durch die Zahl der Raeume.
 *
 * Rueckgabe: array('t' => array(typ => probe, ...), 'rf' => ...), wobei
 * eine Probe array(ok, meld, pfad, roh, zahl, name) ist.
 * ------------------------------------------------------------------------
 */
function rk_ms_proben($ms, $voll, $zeit = 12)
{
    $aus = array('t' => array(), 'rf' => array());
    foreach (array('t', 'rf') as $g) {
        foreach ($voll as $v) {
            if (empty($v[$g]) || !is_array($v[$g])) { continue; }
            $typ = (string) $v[$g]['typ'];
            if (isset($aus[$g][$typ])) { continue; }
            list($ok, $meld, $pfad, $roh, $zahl)
                = rk_ms_probe($ms, $v[$g]['uuid'], $zeit);
            $aus[$g][$typ] = array('ok' => $ok, 'meld' => $meld, 'pfad' => $pfad,
                                   'roh' => $roh, 'zahl' => $zahl,
                                   'name' => (string) $v[$g]['name'],
                                   'typ' => $typ, 'raum' => (string) $v['raum']);
        }
    }
    return $aus;
}

/**
 * Aus einer Miniserver-Antwort den Pfad heraussuchen, unter dem der
 * MESSWERT steht. Rueckgabe: array(ok, pfad, rohwert).
 *
 * Eigene Funktion, damit sie sich OHNE Miniserver pruefen laesst - die
 * Selbstpruefung im Reiter Test fuehrt sie am Geraet mit erfundenen
 * Antworten vor. Solange sie in rk_ms_probe() steckte, war sie nur mit
 * einem laufenden Miniserver messbar, und damit am Geraet gar nicht.
 *
 * ZWEI FALLEN, beide am 29.08.2026 vom Gegenfall des Pruefstands gefunden -
 * der Code hatte sie, das Lesen hatte sie nicht gezeigt:
 *
 * 1. `Code` IST EINE ZAHL. Antwortet der Miniserver mit
 *    {"LL":{"value":"keine Verbindung","Code":"200"}}, dann trug die erste
 *    Fassung dieser Funktion den Pfad LL.Code ein - und danach haette jeder
 *    Raum 200 Grad gemessen. Ein Statuscode ist nie ein Messwert; solche
 *    Namen kommen gar nicht erst in die Auswahl.
 *
 * 2. GIBT ES EINEN value-PFAD, DANN ENTSCHEIDET NUR ER. Steht dort keine
 *    Zahl, ist das ein Fehlschlag und kein Grund, ein anderes Feld zu
 *    nehmen. Sonst waehlt der Assistent ein Feld, das gerade zufaellig eine
 *    Zahl traegt, und der Anwender sucht spaeter lange - der Funkpegel
 *    eines Shelly ist eine tadellose Zahl und keine Raumtemperatur.
 */
function rk_wert_pfad($j)
{
    $treffer = array();
    rk_blaetter($j, '', $treffer, 0);
    $nie = array('code', 'control', 'uuid', 'id', 'ts', 'timestamp');
    $wert_pfad = '';
    $best = '';
    foreach ($treffer as $pfad => $wert) {
        $letzt = strtolower(substr($pfad, (int) strrpos('.' . $pfad, '.')));
        if (in_array($letzt, $nie, true)) { continue; }
        if ($letzt === 'value' && $wert_pfad === '') { $wert_pfad = $pfad; }
        if ($best === '' && rk_zahl_aus($wert) !== null) { $best = $pfad; }
    }
    if ($wert_pfad !== '') {
        /* Es gibt ein value - dann gilt es, und nur es. */
        if (rk_zahl_aus($treffer[$wert_pfad]) === null) {
            return array(0, '', (string) $treffer[$wert_pfad]);
        }
        $best = $wert_pfad;
    }
    if ($best === '') { return array(0, '', ''); }
    return array(1, $best, (string) $treffer[$best]);
}

/** Rekursiv durch eine Antwort - nur Blaetter, mit vollem Punktpfad. */
function rk_blaetter($daten, $praefix, &$treffer, $tiefe)
{
    if ($tiefe > 8 || count($treffer) > 200 || !is_array($daten)) { return; }
    foreach ($daten as $k => $v) {
        $pfad = ($praefix === '') ? (string) $k : $praefix . '.' . $k;
        if (is_array($v)) { rk_blaetter($v, $pfad, $treffer, $tiefe + 1); }
        elseif (!is_bool($v) && $v !== null) { $treffer[$pfad] = $v; }
    }
}

/* ==================================================================
 * Verlaufsspeicher
 *
 * Bis 0.9.9 hatte das Plugin KEIN Gedaechtnis: stand.json war eine
 * Momentaufnahme. Damit liessen sich drei Fragen nicht beantworten, die
 * wichtiger sind als jede Momentaufnahme:
 *
 *   Wie lange steht die kalte Flaeche schon ueber 80 %? Schimmel waechst
 *   nicht aus einer Minute, sondern aus Stunden.
 *   Ist die Empfehlung eigentlich befolgt worden - und hat sie gewirkt?
 *   Wie viel Wasser kommt in diesem Raum je Stunde dazu?
 *
 * Zwei Aufloesungen, beide hart begrenzt: die Feinreihe traegt zwoelf
 * Stunden im Fuenfminutentakt, die Stundenreihe dreissig Tage. Der Ordner
 * data/ liegt auf der Platte, nicht auf der Ramdisk - anders als log/.
 * ================================================================== */

define('RK_FEIN_MAX', 144);      // 12 Stunden zu 5 Minuten
define('RK_DUSCHE_HALT_S', 10800);  // 0.11.26 (RK-2): so lange haelt der Dusch-Merker hoechstens, seit der Sprung zuletzt lief
define('RK_STUNDEN_MAX', 720);   // 30 Tage
define('RK_EREIGNIS_MAX', 20);

function rk_verlauf_lesen()
{
    /* ------------------------------------------------------------------
     * Eine KAPUTTE Verlaufsdatei ist etwas anderes als eine fehlende.
     *
     * Bis 0.11.1 stand hier rk_json_lesen(), und das liefert bei
     * ungueltigem JSON dasselbe leere Feld wie bei "noch keine Datei". Der
     * naechste Schreibvorgang ueberschrieb sie dann - dreissig Tage
     * Stundenreihe, Aussenmittel, Erfolgsquote und die Strecke ohne
     * Empfehlung waren weg, NASS24/NASS7T/ERFOLG sprangen auf -1,
     * HEIZFALL ebenfalls, und im Protokoll stand kein Wort.
     *
     * rk_config() behandelt genau denselben Fall fuer raumklima.json seit
     * 0.10.1 vorbildlich: beiseitelegen und melden. Der Verlauf hatte diese
     * Behandlung nie bekommen. Er ist weniger wichtig als die
     * Konfiguration - aber "weniger wichtig" ist kein Grund, ihn WORTLOS zu
     * verlieren. Wer im Protokoll liest, warum NASS24 auf -1 steht, findet
     * die Antwort jetzt dort.
     * ------------------------------------------------------------------ */
    $pfad = rk_paths()['datadir'] . '/verlauf.json';
    list($v, $lage) = rk_json_lage($pfad);
    if ($lage === 'kaputt') {
        $ziel = $pfad . '.kaputt.' . date('Ymd');
        if (!is_file($ziel)) { @copy($pfad, $ziel); @chmod($ziel, 0600); }
        rk_log_gebremst('verlauf_kaputt',
            'Der Verlaufsspeicher war unlesbar und liegt als '
            . basename($ziel) . ' daneben. Die Reihen beginnen von vorn; '
            . 'NASS24, NASS7T und ERFOLG stehen bis dahin auf -1.', 900);
        $v = array();
    }
    if (!isset($v['raeume']) || !is_array($v['raeume'])) { $v['raeume'] = array(); }
    return $v;
}

/** Ohne JSON_PRETTY_PRINT: die Datei waere sonst um ein Vielfaches groesser. */
function rk_verlauf_schreiben($v)
{
    $p = rk_paths();
    $ordner = $p['datadir'];
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) { return false; }
    $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { return false; }
    $ziel = $ordner . '/verlauf.json';
    $tmp = $ziel . '.tmp.' . getmypid();
    $fh = @fopen($tmp, 'c');
    if ($fh === false) { return false; }
    /* `!== false` genuegt nicht: bei voller Platte schreibt fwrite() nur
     * einen Teil und liefert dessen Laenge zurueck. Das galt als Erfolg,
     * und die abgeschnittene Nebendatei wurde ueber die gute Datei
     * umbenannt. Auch fflush() und fclose() koennen ENOSPC nachreichen. */
    $ok = ftruncate($fh, 0) && fwrite($fh, $json) === strlen($json);
    if (!fflush($fh)) { $ok = false; }
    if (!fclose($fh)) { $ok = false; }
    if (!$ok) { @unlink($tmp); return false; }
    if (!@rename($tmp, $ziel)) { @unlink($tmp); return false; }
    return true;
}

/**
 * Einen Raum fortschreiben. Veraendert $vr an Ort und Stelle.
 *
 * Feinreihe: ts, t, rf, absolut, ober_rf, co2, lueften
 * Stundenreihe: ts, t, rf, absolut, Stunden ueber 80 % (0 bis 1)
 */
function rk_verlauf_raum(&$vr, $e, $jetzt, $takt = 300)
{
    if (!is_array($vr)) { $vr = array(); }
    foreach (array('fein', 'stunden', 'ereignisse') as $k) {
        if (!isset($vr[$k]) || !is_array($vr[$k])) { $vr[$k] = array(); }
    }
    /* Die Strecke ohne Empfehlung laeuft auch waehrend eines Ausfalls
     * weiter - der Feuchteschutz haengt nicht daran, dass gerade jemand
     * misst. Sie wird deshalb VOR dem Ausstieg fortgeschrieben. */
    if (!isset($vr['ohne_ts']) || !is_numeric($vr['ohne_ts'])) {
        $vr['ohne_ts'] = (int) $jetzt;
    }
    if (!empty($e['lueften'])) { $vr['ohne_ts'] = (int) $jetzt; }

    if (empty($e['ok'])) { return; }

    $takt = max(60, min(3600, (int) $takt));

    /* ------------------------------------------------------------------
     * EIN PUNKT JE TAKT - auch wenn oefter gemessen wird.
     *
     * Der Stundenkorb rechnet jede Messung als takt/3600 Stunden. Das gilt,
     * solange ausschliesslich der Cron misst. Jeder Druck auf "Jetzt
     * abrufen" und jedes ?aktion=abrufen haengt aber einen weiteren Punkt
     * an. Gemessen am 30.08.2026, eine Stunde mit zwoelf regulaeren
     * Messungen (sechs davon nass) plus sechs Handabrufen im nassen
     * Abschnitt:
     *
     *     wahr: 0,5 h nass   -   gemeldet: nass24 = 1,0
     *     Feinreihe traegt 18 Punkte statt 12
     *
     * Zweierlei ging schief. Die Nassstunden liefen nach oben - wieder die
     * Richtung Fehlalarm. Und die Feinreihe (144 Punkte fest) deckte statt
     * zwoelf nur noch acht Stunden ab; wer den Endpunkt mit aktion=abrufen
     * statt aktion=status abfragt, verkuerzt das Fenster beliebig weit.
     *
     * Der Messwert selbst geht dadurch nicht verloren - er steht in
     * stand.json und geht nach Loxone. Nur der VERLAUF nimmt ihn nicht auf,
     * und genau der lebt davon, dass seine Punkte gleich viel wiegen.
     *
     * 0,8 statt 1,0: ein Cron laeuft nie auf die Sekunde genau, und ein
     * Lauf, der drei Sekunden zu frueh kommt, ist der regulaere.
     * ------------------------------------------------------------------ */
    $letzter = !empty($vr['fein']) ? (int) $vr['fein'][count($vr['fein']) - 1][0] : 0;
    if ($letzter > 0 && (int) $jetzt >= $letzter
        && ((int) $jetzt - $letzter) < (int) round($takt * 0.8)) {
        return;
    }

    $vr['fein'][] = array((int) $jetzt, $e['t'], $e['rf'], $e['absolut'],
                          $e['ober_rf'], $e['co2'], (int) $e['lueften']);
    if (count($vr['fein']) > RK_FEIN_MAX) {
        $vr['fein'] = array_slice($vr['fein'], -RK_FEIN_MAX);
    }

    /* ------------------------------------------------------------------
     * Stundenkorb: sammeln, und beim Stundenwechsel als Mittel ablegen.
     *
     * Zwei Zaehlfehler vom 28.08.2026 sind hier behoben:
     *
     * 1. DER KORB NORMIERTE AUF DIE MESSZAHL, NICHT AUF DIE STUNDE. Die
     *    Nassstunden wurden als `summe / anzahl` abgelegt. Eine Stunde, in
     *    der der Fuehler 55 Minuten schwieg und einmal Naesse meldete, ging
     *    damit als VOLLE Nassstunde ein:
     *
     *        12 von 12 Messungen, alle nass -> Anteil 1
     *         6 von 12 Messungen, alle nass -> Anteil 1   (falsch)
     *         1 von 12 Messungen, alle nass -> Anteil 1   (falsch)
     *
     *    Der Fehler wirkte einseitig nach oben, also in Richtung Fehlalarm.
     *    Gerechnet wird jetzt mit der TAKTZEIT: jede Messung steht fuer
     *    takt/3600 Stunden. Sechs von zwoelf ergeben 0,5 - die fehlende
     *    Zeit zaehlt nicht als nass, denn niemand weiss, wie sie war.
     *
     * 2. EIN ZEITSPRUNG VERDOPPELTE STUNDEN. Geprueft wurde nur `!==` gegen
     *    die laufende Stunde, nicht die Reihenfolge. Mit zehn Vor- und
     *    Ruecksprungen ueber 20 Stunden Naesse standen 37 Koerbe im Ring,
     *    davon 9 mit doppelter Stundenmarke, und nass24 kam auf 28 - bei
     *    einer physikalischen Obergrenze von 24. Ein LoxBerry auf
     *    Raspberry-Grundlage hat keine gepufferte Uhr und springt nach jedem
     *    Start. Eine Stundenmarke, die schon im Ring steht, wird jetzt
     *    ersetzt statt angehaengt.
     * ------------------------------------------------------------------ */
    $stunde = (int) $jetzt - ((int) $jetzt % 3600);
    $korb_gut = isset($vr['korb']) && is_array($vr['korb']) && count($vr['korb']) >= 6;
    if (!$korb_gut || (int) $vr['korb'][0] !== $stunde) {
        if ($korb_gut && (int) $vr['korb'][1] > 0) {
            $k = $vr['korb'];
            $n = (int) $k[1];
            /* ------------------------------------------------------------
             * Feld 7: wie viele Messungen dieser Stunde ueberhaupt eine
             * Aussage ueber die kalte Flaeche trugen.
             *
             * Bis 0.11.1 stand hier nur die Zahl der NASSEN Messungen, und
             * `ober_rf === null` fiel in denselben Zweig wie "gemessen und
             * trocken". Gemessen am 30.08.2026, zwoelf Stunden im
             * Fuenfminutentakt:
             *
             *     ohne Aussenwerte (ober_rf null) -> nass24 = 0,0
             *     dieselbe Reihe mit ober_rf 88 % -> nass24 = 12,0
             *
             * Ein tagelanger Ausfall der Aussenquelle erschien damit als
             * lueckenlos TROCKENE Wand. Das ist die gefaehrliche Richtung:
             * nicht ein Fehlalarm, sondern ein unterdrueckter.
             *
             * Eine Stunde ganz ohne Aussage bekommt jetzt -1 statt 0,0 und
             * wird beim Summieren uebersprungen. Aeltere Stundeneintraege
             * tragen nie eine -1, sie rechnen unveraendert weiter.
             * ------------------------------------------------------------ */
            $gemessen = isset($k[7]) ? (int) $k[7] : $n;
            $nassstd = $gemessen > 0
                ? round(min(1.0, $k[5] * $k[6] / 3600.0), 3)
                : -1.0;
            $eintrag = array((int) $k[0], round($k[2] / $n, 2), round($k[3] / $n, 1),
                             round($k[4] / $n, 3), $nassstd);
            $ersetzt = false;
            foreach ($vr['stunden'] as $i => $alt) {
                if ((int) $alt[0] === (int) $k[0]) {
                    $vr['stunden'][$i] = $eintrag;
                    $ersetzt = true;
                    break;
                }
            }
            if (!$ersetzt) { $vr['stunden'][] = $eintrag; }
            if (count($vr['stunden']) > RK_STUNDEN_MAX) {
                $vr['stunden'] = array_slice($vr['stunden'], -RK_STUNDEN_MAX);
            }
        }
        /* Feld 6 ist die Taktzeit: die Normierung muss dieselbe sein, mit
         * der gesammelt wurde - auch wenn der Anwender den Takt inzwischen
         * verstellt hat. */
        $vr['korb'] = array($stunde, 0, 0.0, 0.0, 0.0, 0.0, $takt, 0);
    }
    /* Ein Korb aus 0.11.1 traegt sieben Felder. Ihn zu verwerfen kostete
     * eine angefangene Stunde; das Feld nachzutragen kostet nichts. */
    if (!isset($vr['korb'][7])) { $vr['korb'][7] = 0; }
    $vr['korb'][1]++;
    $vr['korb'][2] += (float) $e['t'];
    $vr['korb'][3] += (float) $e['rf'];
    $vr['korb'][4] += (float) $e['absolut'];
    if ($e['ober_rf'] !== null) {
        $vr['korb'][7]++;
        $vr['korb'][5] += ($e['ober_rf'] >= 80.0) ? 1.0 : 0.0;
    }

    /* Lueftungsereignis: beim Wechsel aus -> ein merken, spaeter bewerten. */
    $anzahl = count($vr['fein']);
    $vorher_an = ($anzahl >= 2) ? (int) $vr['fein'][$anzahl - 2][6] : 0;
    if (!$vorher_an && (int) $e['lueften']) {
        $vr['ereignisse'][] = array((int) $jetzt, (float) $e['absolut'], null, null);
        if (count($vr['ereignisse']) > RK_EREIGNIS_MAX) {
            $vr['ereignisse'] = array_slice($vr['ereignisse'], -RK_EREIGNIS_MAX);
        }
    }
    /* Offene Ereignisse nach 30 Minuten bewerten: ist die absolute Feuchte
     * wirklich gefallen? Das prueft die WIRKUNG der Empfehlung, nicht ihre
     * Ausgabe. 0,3 g/m3 liegen sicher ueber dem Messrauschen. */
    foreach ($vr['ereignisse'] as $i => $er) {
        if ($er[2] !== null) { continue; }
        if ((int) $jetzt - (int) $er[0] < 1800) { continue; }
        $vr['ereignisse'][$i][2] = (float) $e['absolut'];
        $vr['ereignisse'][$i][3] = (((float) $er[1] - (float) $e['absolut']) >= 0.3) ? 1 : 0;
    }
}

/**
 * Die abgeleiteten Werte eines Raums. Rueckgabe mit -1, wo die Reihe noch
 * zu kurz ist - eine 0 waere hier eine Aussage, die nicht belegt ist.
 */
function rk_verlauf_werte($vr, $jetzt, $volumen = 0, $trend_min = 60)
{
    $out = array('nass24' => -1, 'nass7t' => -1, 'erfolg' => -1, 'eintrag' => -1,
                 'trend' => null, 'dusche' => 0, 'ohne_std' => -1,
                 'co2_anstieg' => null);
    if (!is_array($vr)) { return $out; }

    /* Die Strecke ohne Empfehlung - fuer die Zwangslueftung. */
    if (isset($vr['ohne_ts']) && is_numeric($vr['ohne_ts'])) {
        $out['ohne_std'] = (int) floor(max(0, (int) $jetzt - (int) $vr['ohne_ts']) / 3600);
    }

    /* ------------------------------------------------------------------
     * Nassstunden - jetzt einschliesslich der LAUFENDEN Stunde.
     *
     * Bis 0.10.1 ging der offene Korb nie ein (er wird erst beim
     * Stundenwechsel abgelegt), und die Fenstergrenze schnitt eine weitere
     * ab. Gemessen: 24 Stunden ununterbrochene Naesse ergaben nass24 = 23,
     * 26 Stunden ebenfalls 23. Die Anzeige konnte "24 von 24" nie
     * erreichen - und die ersten 60 Minuten nach dem Einschalten lieferten
     * gar nichts, obwohl der Korb schon elf Treffer hielt.
     * ------------------------------------------------------------------ */
    $offen = 0.0;
    $hat_offen = false;
    if (isset($vr['korb']) && is_array($vr['korb']) && count($vr['korb']) >= 7
        && (int) $vr['korb'][1] > 0
        /* Der offene Korb zaehlt nur mit, wenn in dieser Stunde ueberhaupt
         * eine Aussage ueber die kalte Flaeche gemessen wurde. Ohne diese
         * Bedingung ginge er als 0,0 - also als "trocken" - ein. */
        && (!isset($vr['korb'][7]) || (int) $vr['korb'][7] > 0)) {
        $offen = min(1.0, (float) $vr['korb'][5] * (float) $vr['korb'][6] / 3600.0);
        $hat_offen = true;
    }
    if (!empty($vr['stunden']) || $hat_offen) {
        $s24 = $offen; $n24 = $hat_offen ? 1 : 0;
        $s7 = $offen;  $n7 = $n24;
        foreach ((array) $vr['stunden'] as $h) {
            if (!is_array($h) || count($h) < 5) { continue; }
            /* Eine Stunde ohne jede Aussage traegt -1 und wird
             * uebersprungen - nicht als 0 mitgezaehlt. Sonst waere ein
             * Ausfall von der gemessenen Trockenheit nicht zu
             * unterscheiden. */
            if ((float) $h[4] < 0) { continue; }
            $alt = (int) $jetzt - (int) $h[0];
            if ($alt < 0) { continue; }
            if ($alt < 24 * 3600) { $s24 += (float) $h[4]; $n24++; }
            if ($alt < 7 * 24 * 3600) { $s7 += (float) $h[4]; $n7++; }
        }
        if ($n24 > 0) { $out['nass24'] = round(min(24.0, $s24), 1); }
        if ($n7 > 0) { $out['nass7t'] = round(min(168.0, $s7), 1); }
    }

    if (!empty($vr['ereignisse'])) {
        $g = 0; $n = 0;
        foreach ($vr['ereignisse'] as $er) {
            if ($er[3] === null) { continue; }
            $n++;
            if ((int) $er[3]) { $g++; }
        }
        if ($n > 0) { $out['erfolg'] = (int) round(100.0 * $g / $n); }
    }

    /* Feuchteeintrag: der Anstieg der absoluten Feuchte in einer Strecke,
     * in der NICHT gelueftet wurde, mal das Raumvolumen. Gebraucht werden
     * mindestens zwei Stunden am Stueck; sonst ist die Steigung Rauschen. */
    if ((float) $volumen > 0 && !empty($vr['fein'])) {
        $strecke = array();
        foreach (array_reverse($vr['fein']) as $f) {
            if ((int) $f[6]) { break; }
            if ($f[3] === null) { break; }
            $strecke[] = $f;
        }
        $anz = count($strecke);
        if ($anz >= 24) {
            $neu = $strecke[0];
            $alt = $strecke[$anz - 1];
            $stunden = ((int) $neu[0] - (int) $alt[0]) / 3600.0;
            if ($stunden >= 2.0) {
                $g = ((float) $neu[3] - (float) $alt[3]) * (float) $volumen;
                $out['eintrag'] = round($g / $stunden, 1);
            }
        }
    }

    /* ------------------------------------------------------------------
     * Der Trend: wie schnell steigt oder faellt die absolute Feuchte?
     *
     * Ausgleichsgerade ueber die Feinreihe im eingestellten Fenster. Anders
     * als 'eintrag' braucht der Trend KEIN Raumvolumen und keine ungelueftete
     * Strecke - er beantwortet "wohin geht es gerade", nicht "wie viel Wasser
     * kommt dazu". Deshalb steht er auch dann da, wenn kein Volumen
     * eingetragen ist, und das ist der Normalfall.
     *
     * Einheit: g/m3 je Stunde. Rueckgabe null bei weniger als drei Punkten
     * oder ohne Zeitspanne - eine 0 hiesse "steht", und das waere eine
     * Aussage, die auf zwei Messwerten nicht belegt ist.
     * ------------------------------------------------------------------ */
    $fenster = max(10, min(720, (int) $trend_min)) * 60;

    /* Die Ausgleichsgerade steht in einer Funktion, nicht zweimal im Text -
     * sie wird fuer die Feuchte UND fuer CO2 gebraucht, und zwei Abschriften
     * derselben Rechnung laufen frueher oder spaeter auseinander. */
    $steigung = function ($spalte, $stellen) use ($vr, $jetzt, $fenster) {
        $px = array();
        foreach ((array) (isset($vr['fein']) ? $vr['fein'] : array()) as $f) {
            if (!is_array($f) || count($f) <= $spalte || $f[$spalte] === null) { continue; }
            $alt = (int) $jetzt - (int) $f[0];
            if ($alt < 0 || $alt > $fenster) { continue; }
            $px[] = array((int) $f[0], (float) $f[$spalte]);
        }
        $anz = count($px);
        if ($anz < 3) { return null; }
        $sx = $sy = $sxy = $sxx = 0.0;
        $t0p = (int) $px[0][0];
        foreach ($px as $q) {
            $x = ((int) $q[0] - $t0p) / 3600.0;   // Stunden
            $sx += $x; $sy += $q[1]; $sxy += $x * $q[1]; $sxx += $x * $x;
        }
        $nenner = $anz * $sxx - $sx * $sx;
        if (abs($nenner) < 1e-9) { return null; }
        return round(($anz * $sxy - $sx * $sy) / $nenner, $stellen);
    };

    $out['trend'] = $steigung(3, 2);          // absolute Feuchte, g/(m3*h)
    $out['co2_anstieg'] = $steigung(5, 0);    // CO2, ppm/h

    /* ------------------------------------------------------------------
     * Duschstoss: ein Sprung der absoluten Feuchte, wie ihn nur eine
     * Wasserquelle im Raum erzeugt.
     *
     * Erkannt wird an der Steigung ueber die letzten dreissig Minuten (die
     * Schranke unten ist 1800 s; bis 0.11.2 sagte dieser Satz zwanzig, und
     * eine der beiden Zahlen musste falsch sein) - nicht
     * an einem festen Schwellwert der Feuchte, denn wie feucht ein Bad
     * "normal" ist, weiss niemand. Abgeschaltet wird nicht nach einer festen
     * Minutenzahl, sondern wenn die Feuchte wieder unter den Wert VOR dem
     * Sprung faellt; sonst steht die Empfehlung, waehrend das Wasser noch
     * an den Fliesen haengt.
     *
     * 0.11.26 (RK-2): so steht es jetzt auch im Code. Bis 0.11.25 fiel der
     * Merker, sobald der Sprung aus dem 30-Minuten-Fenster lief: 10 auf 14 g/m3
     * und dann gleichbleibend ergab nach 30 Minuten dusche=0 bei 14 g/m3. Die
     * Reihe wird deshalb von vorn abgegangen: der Sprung setzt den Merker und
     * merkt den Wert vor dem Sprung, der Merker faellt, wenn die Feuchte wieder
     * dort ist (0,2 g/m3 Spielraum; sie naehert sich dem Wert nur an). Hoechstens
     * RK_DUSCHE_HALT_S lang: draussen kann es feuchter geworden sein, dann
     * kommt sie nie zurueck. Beide Zahlen sind gesetzt, nicht gemessen.
     * ------------------------------------------------------------------ */
    $reihe = array();
    foreach ((array) (isset($vr['fein']) ? $vr['fein'] : array()) as $f) {
        if (!is_array($f) || count($f) < 4 || $f[3] === null) { continue; }
        if ((int) $f[0] > (int) $jetzt) { continue; }
        $reihe[] = array((int) $f[0], (float) $f[3]);
    }
    $an = false;
    $basis = 0.0;
    $seit = 0;
    foreach ($reihe as $i => $p) {
        $sprung = false;
        $erster = null;
        $zahl = 0;
        foreach ($reihe as $j => $q) {
            if ($j > $i) { break; }
            if ($p[0] - $q[0] > 1800) { continue; }
            if ($erster === null) { $erster = $q; }
            $zahl++;
        }
        if ($zahl >= 3) {
            $std = ($p[0] - $erster[0]) / 3600.0;
            /* 2,0 g/(m3*h) trennt eine Dusche von jeder Alltagsbewegung -
             * Kochen und Waesche liegen darunter, ein Mensch im Raum weit
             * darunter. Die Zahl ist eine EINSTELLUNG in Zahlenform, keine
             * Messung; sie steht hier, weil ein Feld dafuer in der
             * Oberflaeche mehr Verwirrung als Nutzen braechte. */
            $sprung = ($std >= 0.15) && (($p[1] - $erster[1]) / $std >= 2.0);
        }
        if ($sprung) {
            if (!$an) { $basis = $erster[1]; }
            $an = true;
            $seit = $p[0];
        } elseif ($an && ($p[1] <= $basis + 0.2 || $p[0] - $seit > RK_DUSCHE_HALT_S)) {
            $an = false;
        }
    }
    if ($an && (int) $jetzt - $seit <= RK_DUSCHE_HALT_S) { $out['dusche'] = 1; }
    return $out;
}

/* ==================================================================
 * Der Aussenspeicher - fuer das gleitende Aussenmittel
 *
 * Der Raumspeicher haelt je Raum nur t, rf, absolut und den Nassanteil; die
 * AUSSENtemperatur wurde bis 0.10.1 nirgends historisiert. Ohne sie laesst
 * sich Heiz- von Kuehlfall nicht unterscheiden - aus der Vorhersage geht es
 * nicht, sie reicht nur vorwaerts.
 *
 * Gefuehrt werden Tagesmittel, dreissig Tage weit. Das gleitende Mittel
 * folgt der ueblichen Form mit alpha = 0,8: der gestrige Tag zaehlt am
 * meisten, und je weiter zurueck, desto weniger.
 * ================================================================== */

define('RK_AUSSEN_TAGE', 30);

function rk_verlauf_aussen(&$va, $t_aussen, $jetzt)
{
    if (!is_array($va)) { $va = array(); }
    if (!isset($va['tage']) || !is_array($va['tage'])) { $va['tage'] = array(); }
    if (!rk_t_gueltig($t_aussen)) { return; }
    /* Der Kalendertag, nicht der UTC-Tag. `% 86400` teilt den Zeitstempel
     * an der UTC-Mitternacht, also um 02:00 MESZ bzw. 01:00 MEZ - das
     * Tagesmittel enthielt damit die beiden kaeltesten Stunden der
     * FOLGENDEN Nacht, und ueber rk_aussen_mittel() verschob das an der
     * Heizgrenze den Umschaltpunkt um einen Tag. */
    $tag = (int) strtotime('today 00:00', (int) $jetzt);
    $korb_gut = isset($va['korb']) && is_array($va['korb']) && count($va['korb']) >= 3;
    if (!$korb_gut || (int) $va['korb'][0] !== $tag) {
        if ($korb_gut && (int) $va['korb'][1] > 0) {
            $eintrag = array((int) $va['korb'][0],
                             round($va['korb'][2] / (int) $va['korb'][1], 2));
            $ersetzt = false;
            foreach ($va['tage'] as $i => $alt) {
                if ((int) $alt[0] === (int) $va['korb'][0]) {
                    $va['tage'][$i] = $eintrag; $ersetzt = true; break;
                }
            }
            if (!$ersetzt) { $va['tage'][] = $eintrag; }
            if (count($va['tage']) > RK_AUSSEN_TAGE) {
                $va['tage'] = array_slice($va['tage'], -RK_AUSSEN_TAGE);
            }
        }
        $va['korb'] = array($tag, 0, 0.0);
    }
    $va['korb'][1]++;
    $va['korb'][2] += (float) $t_aussen;
}

/**
 * Das gleitende Aussenmittel. Rueckgabe null, solange zu wenig Tage
 * vorliegen - drei sind das Mindeste, darunter ist es das Wetter von
 * gestern und kein Mittel.
 */
function rk_aussen_mittel($va, $jetzt)
{
    if (!is_array($va) || empty($va['tage'])) { return null; }
    $tage = array();
    foreach ($va['tage'] as $e) {
        if (!is_array($e) || count($e) < 2) { continue; }
        if ((int) $e[0] > (int) $jetzt) { continue; }
        $tage[(int) $e[0]] = (float) $e[1];
    }
    if (count($tage) < 3) { return null; }
    krsort($tage);
    $alpha = 0.8;
    $zaehler = 0.0; $nenner = 0.0; $g = 1.0;
    foreach ($tage as $w) {
        $zaehler += $g * $w;
        $nenner += $g;
        $g *= $alpha;
        if ($g < 0.01) { break; }
    }
    return $nenner > 0 ? round($zaehler / $nenner, 2) : null;
}

/* ==================================================================
 * Der Zustand: alle Raeume, einmal gerechnet
 * ================================================================== */

function rk_stand()
{
    return rk_json_lesen(rk_paths()['datadir'] . '/stand.json');
}

/**
 * Das Abbild zur LESEZEIT (Durchgang 01.10.2026, C1 und C2) - fuer den Endpunkt.
 *
 * Entscheidung Nr. 4: OK ist 0, sobald ALTER groesser ist als das Dreifache
 * des Takts; ALTER bleibt daneben. Bis 0.11.13 stand im Endpunkt OK=1 neben
 * ALTER=7200 (Takt 300) - ein toter Cron sah aus wie ein gesunder (gemessen,
 * Bericht code Nr. 1). Und das Alter je Raum (RALTER) wurde beim Abruf
 * eingefroren: R1RALTER=0 neben ALTER=7200, der Baustein "Raum stumm" griff
 * nie (Nr. 2, Regeln/03 "Alter zur Lesezeit"). Beides wird jetzt aus den
 * gespeicherten Zeitstempeln gerechnet: ts fuer ALTER, letzt_ts je Raum.
 * Ueber MQTT gehen die Werte beim Lauf hinaus und tragen das Alter dieses
 * Augenblicks; das Plugin rechnet es in jedem Lauf neu (alter, raumN/alter). Gruppe 3 / MQTT
 * (0.11.21): bis 0.11.20 stand hier, der Miniserver rechne mit ts selbst - das ist nicht der Weg
 * (Loxone rechnet in Ortszeit); einen toten Abruf meldet die Analogwertvalidierung an status/zaehler.
 */
function rk_stand_lesezeit($stand, $takt = null)
{
    if (!is_array($stand)) { $stand = array(); }
    if ($takt === null) {
        $c = rk_config(false);
        $takt = isset($c['takt']) ? (int) $c['takt'] : 300;
    }
    $takt = max(300, min(3600, (int) $takt));
    $jetzt = time();
    $alter = !empty($stand['ts']) ? max(0, $jetzt - (int) $stand['ts']) : -1;
    $stand['alter'] = $alter;
    $stand['ok'] = (!empty($stand['ok']) && $alter >= 0 && $alter <= 3 * $takt) ? 1 : 0;
    if (isset($stand['raeume']) && is_array($stand['raeume'])) {
        foreach ($stand['raeume'] as $nr => $e) {
            if (!is_array($e)) { continue; }
            $lt = isset($e['letzt_ts']) ? (int) $e['letzt_ts'] : 0;
            $stand['raeume'][$nr]['alter'] = $lt > 0 ? max(0, $jetzt - $lt) : -1;
        }
    }
    return $stand;
}

/**
 * Deckt eine gespeicherte Vorhersage die laufende Stunde? Dann die Vorhersage
 * (ts => Werte, aufsteigend), sonst ein leeres Feld (Durchgang 01.10.2026, C9).
 */
function rk_vorher_deckt($v, $jetzt)
{
    if (!is_array($v) || !$v) { return array(); }
    $aus = array();
    foreach ($v as $ts => $w) {
        if (!is_numeric($ts) || !is_array($w) || !isset($w['t'], $w['rf'])) { continue; }
        $aus[(int) $ts] = $w;
    }
    ksort($aus);
    foreach (array_keys($aus) as $ts) {
        if ($ts <= (int) $jetzt && (int) $jetzt < $ts + 3600) { return $aus; }
    }
    return array();
}

/**
 * Alles abrufen und rechnen. Rueckgabe: das Abbild, das auch geschrieben
 * wird. $erzwingen umgeht den Takt.
 */
function rk_abrufen($erzwingen = false)
{
    /* Waehrend einer Aktualisierung nichts holen und nichts schreiben - auch
     * nicht aus der Oberflaeche oder ueber den Endpunkt; siehe
     * rk_upgrade_laeuft(). Das Abbild bleibt, wie es ist. */
    if (rk_upgrade_laeuft()) {
        rk_log('Eine Aktualisierung laeuft (Marke ' . basename(rk_paths()['marke'])
            . ') - dieser Abruf setzt aus.');
        return rk_stand();
    }
    $cfg = rk_config();
    $p = rk_paths();
    $alt = rk_stand();
    /* Der Takt haengt am LAUF, nicht am Messwert. Seit 0.11.0 sind das zwei
     * verschiedene Zeitstempel - siehe unten. */
    $letzter_lauf = isset($alt['lauf_ts']) ? (int) $alt['lauf_ts']
        : (isset($alt['ts']) ? (int) $alt['ts'] : 0);
    /* $abstand >= 0 gehoert dazu. Steht in stand.json ein Zeitstempel in
     * der ZUKUNFT - ein Raspberry ohne gepufferte Uhr springt beim ersten
     * Zeitabgleich -, ist der Abstand negativ und damit immer kleiner als
     * der Takt: rk_abrufen(false) kehrte dann bei JEDEM Cron-Lauf um, bis
     * die echte Zeit den Zeitstempel eingeholt hat. Gemessen am 05.09.2026
     * mit lauf_ts + 30 Tage: drei Laeufe, Zaehler blieb auf 1. Dieselbe
     * Wache steht an den drei anderen Zeitstellen laengst. */
    /* Die Frist: der Takt abzueglich einer halben Minute, mindestens 30 s.
     * Bei der Vorgabe 300 s sind das 270 s - der naechste Cron-Lauf findet
     * damit immer einen beendeten Vorgaenger. */
    rk_frist(time() + max(30, (int) $cfg['takt'] - 30));

    /* Die Schranke liegt eine halbe Minute UNTER dem Takt - dieselbe Zahl
     * wie die Frist oben. Bis 0.11.7 stand hier der volle Takt: der Cron
     * startet alle 300 s, und am Geraet hielt der Abstand die Schranke um
     * genau null Sekunden ein. Brauchte PHP einmal eine Sekunde weniger,
     * fiel der Lauf aus - gemessen 06.09.2026 um 03:10 und 03:25, jeweils
     * zehn Minuten Pause, und in einem ausgefallenen Lauf ging auch das
     * Lebenszeichen nicht hinaus. */
    $abstand = time() - $letzter_lauf;
    if (!$erzwingen && $letzter_lauf > 0
        && $abstand >= 0 && $abstand < max(30, (int) $cfg['takt'] - 30)) {
        return $alt;
    }

    /* ------------------------------------------------------------------
     * DIE SPERRE STEHT SEIT 0.11.2 HIER - nicht mehr nur im Cron-Skript.
     *
     * `flock` gab es bis 0.11.1 an genau einer Stelle: bin/raumklima_abruf.php.
     * Damit war der Cron gegen sich selbst geschuetzt, gegen die Oberflaeche
     * aber nicht - und rk_abrufen() wird von sechs weiteren Stellen gerufen
     * (html/index.php ueber ?aktion=abrufen, htmlauth/index.php dreimal,
     * rk_test.php).
     *
     * Gemessen am 30.08.2026 mit einem Cron-Lauf und einem gleichzeitigen
     * ?aktion=abrufen: rk_json_schreiben() schreibt zwar atomar (erst
     * daneben, dann umbenennen), der Zyklus LESEN-RECHNEN-SCHREIBEN aber
     * ist ungeschuetzt. Beide lasen dieselbe verlauf.json, beide rechneten,
     * der zweite schrieb:
     *
     *     Start: fein = 1   nach zwei Laeufen: fein = 2   (erwartet 3)
     *     der Eintrag des Cron war weg
     *
     * Verloren gehen Messpunkte, Stundenkoerbe, Lueftungsereignisse und der
     * Laufzaehler - lautlos.
     *
     * Nicht blockierend: wer nicht drankommt, bekommt den letzten Stand
     * zurueck. Warten waere schlechter - der Webarbeiter haenge dann an
     * einem Netzabruf, den ein anderer gerade macht, und der naechste Takt
     * kommt ohnehin gleich.
     * ------------------------------------------------------------------ */
    $sperrdatei = $p['datadir'] . '/.abruf.lock';
    $sperre = @fopen($sperrdatei, 'c');
    if ($sperre === false) {
        /* Kein Schloss zu bekommen ist kein Grund, gar nicht zu messen -
         * aber es gehoert gesagt. */
        rk_log_gebremst('sperre_nicht_moeglich',
            'Die Abrufsperre liess sich nicht anlegen (' . $sperrdatei
            . '). Gleichzeitige Laeufe koennen einander ueberschreiben.', 3600);
    } elseif (!flock($sperre, LOCK_EX | LOCK_NB)) {
        fclose($sperre);
        return $alt;
    }

    $jetzt = time();
    /* ------------------------------------------------------------------
     * ZWEI Zeitstempel und ein Zaehler - der Befund vom 28.08.2026
     * ------------------------------------------------------------------
     *
     * Bis 0.10.1 gab es nur 'ts', und es wurde bei JEDEM Lauf aufgefrischt -
     * auch wenn keine einzige Quelle geantwortet hatte. Drei echte Cron-
     * Laeufe gegen eine tote Quelle, mit einem Horcher am UDP-Eingang:
     *
     *     Lauf  RC  stand.ts     alter (MQTT)  ok (MQTT)
     *     1     1   1787872668   4             0
     *     2     1   1787872677   4             0
     *     3     1   1787872685   4             0
     *     mit_werten: 0, drei Stoermeldungen
     *
     * Zweierlei steckt darin. Erstens mass 'ts' nicht das Alter der WERTE,
     * sondern nur, dass der Cron lief. Zweitens ist 'alter' ueber MQTT
     * strukturell konstant: rk_abrufen() setzt ts auf jetzt und sendet
     * unmittelbar danach. Stirbt der Cron, wird gar nichts mehr gesendet,
     * und der Broker liefert die letzte 4 mit Retain weiter - in Loxone
     * steht dann auf Dauer "vor vier Sekunden gemessen".
     *
     *   ts        Zeitpunkt der letzten ERFOLGREICHEN Messung. Nur dann
     *             aufgefrischt. Daraus rechnet der HTTP-Weg ALTER zur
     *             Lesezeit - und das ist jetzt das wahre Alter der Werte.
     *   lauf_ts   Zeitpunkt des letzten Laufs, gleichgueltig wie er ausging.
     *             Daran haengt der Takt, und ueber MQTT geht er als eigenes
     *             Thema hinaus; der Miniserver rechnet selbst.
     *   zaehler   0...999, laeuft um. Er beantwortet, was ein Zeitstempel
     *             nicht kann: ein Raspberry ohne gepufferte Uhr springt beim
     *             ersten Zeitabgleich, und ein Alter kann danach negativ
     *             sein. Eine umlaufende Zahl nicht.
     * ------------------------------------------------------------------ */
    $zaehler = (isset($alt['zaehler']) ? ((int) $alt['zaehler'] + 1) : 0) % 1000;
    $stand = array('ts' => 0, 'lauf_ts' => $jetzt, 'zaehler' => $zaehler,
                   'raeume' => array(), 'aussen' => null,
                   'meldungen' => array(), 'vorher_n' => 0);
    $verlauf = !empty($cfg['verlauf_ein']) ? rk_verlauf_lesen() : array('raeume' => array());
    /* 0.11.40 (Haus-Themen): die Ablage der letzten Lesesitzung (rk_haus_lesen() im Abruf alle fuenf Minuten). */
    $hq = rk_haus_quellen();

    /* ---- Aussen ---- */
    $vorher = array();
    /* 0.11.40 (R3): mit der Quelle haus/wetter kommt die Vorhersage (Regen, Wind, die Stunden voraus) weiter von
     * Open-Meteo; nur Temperatur und Feuchte des Augenblicks kommen aus haus/wetter (unten). */
    $rk_meteo = in_array($cfg['aussen_art'], array('meteo', 'haus'), true);
    if ($rk_meteo && ($cfg['breite'] === '' || $cfg['laenge'] === '')) {
        /* Ohne Standort kein Abruf - und keine stille Vorgabe (seit 0.11.7). */
        if ($cfg['aussen_art'] === 'haus') { $stand['meldungen']['vorhersage'] = 'HAUS_OHNE_VORHERSAGE'; }
        else { $stand['meldungen']['aussen'] = 'KEIN_STANDORT'; }
    } elseif ($rk_meteo) {
        list($d, $m) = rk_holen(rk_meteo_url($cfg['breite'], $cfg['laenge'], 2));
        if ($d !== null) {
            list($vorher, $m) = rk_meteo_lesen($d);
        }
        if ($m === '') {
            $stand['vorher_ts'] = $jetzt;
        } else {
            /* C9 (Durchgang 01.10.2026): ein einzelner Aussetzer bei Open-Meteo
             * verwarf bis 0.11.13 die gueltige 48-h-Vorhersage aus dem vorigen
             * Lauf - allen Raeumen der Art "aussen" fehlten fuer einen Takt
             * Schimmelwarnung und Empfehlung (ampel 2 -> -1, schimmel 1 -> -1,
             * best_in 0 -> -1; gemessen, Bericht code Nr. 9), und in Loxone
             * flatterte die Warnung. Jetzt gilt die gespeicherte Vorhersage
             * weiter, solange sie die laufende Stunde deckt; die Meldung sagt
             * es, das Protokoll nennt Grund und Alter. */
            $vorher = rk_vorher_deckt(isset($alt['vorher']) ? $alt['vorher'] : null, $jetzt);
            if ($vorher) {
                $stand['vorher_ts'] = isset($alt['vorher_ts']) ? (int) $alt['vorher_ts'] : 0;
                $stand['meldungen']['aussen'] = 'VORHERSAGE_ALT';
                rk_log_gebremst('vorhersage_alt', 'Open-Meteo: ' . $m . ' - die zuletzt geholte '
                    . 'Vorhersage gilt weiter ('
                    . ($stand['vorher_ts'] > 0 ? 'geholt vor ' . max(0, $jetzt - $stand['vorher_ts']) . ' s'
                                               : 'Alter unbekannt')
                    . '), solange sie die laufende Stunde deckt.', 3600);
            } else {
                $vorher = array();
                $stand['meldungen']['aussen'] = $m;
            }
        }
        if ($vorher) {
            $jetztwert = rk_meteo_jetzt($vorher, $jetzt);
            if ($jetztwert !== null) { $stand['aussen'] = $jetztwert; }
        }
    } else {
        /* Zugangsdaten NUR an einen Wirt, der auch die Fuehler traegt -
         * siehe rk_zugang_erlaubt(). Die Aussenquelle ist das einzige Feld,
         * in das ueblicherweise eine FREMDE Adresse eingetragen wird. */
        list($d, $m) = rk_holen($cfg['aussen_quelle'],
                                rk_zugang_erlaubt($cfg['aussen_quelle'], $cfg));
        if ($d === null) {
            $stand['meldungen']['aussen'] = $m;
        } else {
            $t = rk_temp_c(rk_zahl_aus(rk_pfad($d, $cfg['aussen_t'])),
                           $cfg['aussen_einheit_t']);
            $rf = rk_rf_prozent(rk_zahl_aus(rk_pfad($d, $cfg['aussen_rf'])),
                                $cfg['aussen_einheit_rf']);
            /* RK_RF_MIN wie im Raum (C3): unter 1 % ist es ein Fuehler am Anschlag. */
            if (rk_t_gueltig($t) && $rf !== null && $rf >= RK_RF_MIN && $rf <= 100.0) {
                $stand['aussen'] = array('t' => (float) $t, 'rf' => (float) $rf);
            } else {
                $stand['meldungen']['aussen'] = 'PFAD_LEER';
            }
        }
        /* Ohne Vorhersage bleibt die Momentaufnahme - und genau das ist die
         * Luecke, die dieses Plugin schliessen soll. Deshalb steht es als
         * Meldung da und nicht nur im Handbuch. */
        $stand['meldungen']['vorhersage'] = 'EIGENE_QUELLE_OHNE_VORHERSAGE';
    }
    /* 0.11.40 (R3): Temperatur und Feuchte draussen aus haus/wetter/<name>/ - nur frisch (Zaehler binnen 120 s, zeit
     * juenger als eine Stunde). Schweigt die Quelle, gilt der Augenblickswert von Open-Meteo (das bisherige Verhalten,
     * Regeln/07), und die Meldung sagt es; ohne Standort steht die Aussenluft dann ohne Werte da. */
    $stand['aussen_quelle'] = '';
    if ($cfg['aussen_art'] === 'haus') {
        $rk_aw = rk_haus_wert($hq, 'wetter', rk_aussen_haus_name($cfg), $jetzt);
        if ($rk_aw['lage'] === 'frisch' && $rk_aw['t'] !== null && $rk_aw['rf'] !== null && rk_t_gueltig($rk_aw['t'])
            && $rk_aw['rf'] >= RK_RF_MIN && $rk_aw['rf'] <= 100.0) {
            $stand['aussen'] = array_merge(is_array($stand['aussen']) ? $stand['aussen'] : array(),
                                           array('t' => (float) $rk_aw['t'], 'rf' => (float) $rk_aw['rf']));
            $stand['aussen_quelle'] = 'haus';
        } else {
            $stand['meldungen']['aussen_haus'] = 'HAUS_WETTER_' . strtoupper($rk_aw['lage'] === 'frisch' ? 'ohne' : $rk_aw['lage']);
            $stand['aussen_quelle'] = is_array($stand['aussen']) ? 'meteo' : '';
        }
    }
    $stand['vorher_n'] = count($vorher);
    if ($vorher) {
        // Nur die naechsten zwei Tage aufheben - mehr braucht niemand, und
        // das Abbild soll klein bleiben.
        $stand['vorher'] = array_slice($vorher, 0, 48, true);
    }

    /* ---- Raeume ---- */
    $gemeinsam = null;
    $bewertung = array('mindest' => $cfg['mindest'], 't_min' => $cfg['t_min'],
                       'af_unter' => $cfg['af_unter'], 'vorschau' => $cfg['vorschau'],
                       'steht_min' => $cfg['steht_min'], 'hyst' => $cfg['hyst'],
                       'dauer_min' => $cfg['dauer_min'], 'regen_max' => $cfg['regen_max'],
                       'kuehl_spanne' => $cfg['kuehl_spanne'],
                       'wind_max' => $cfg['wind_max'],
                       'wand_abstand' => $cfg['wand_abstand'],
                       'schwuel_x' => $cfg['schwuel_x'],
                       'co2_t_min' => $cfg['co2_t_min'],
                       'zwang_std' => $cfg['zwang_std'],
                       'vl_zuschlag' => $cfg['vl_zuschlag'],
                       'kuehlfrei_ein' => $cfg['kuehlfrei_ein'],
                       'kuehlfrei_aus' => $cfg['kuehlfrei_aus'],
                       'co2_ltr' => $cfg['co2_ltr'],
                       'co2_aussen' => $cfg['co2_aussen']);
    /* 0.11.26 (RK-1): die Kuehl-Empfehlung fragt den Heizfall. Er stammt aus dem Aussenspeicher, der erst nach den
     * Raeumen fortgeschrieben wird; das Tagesmittel aendert sich dadurch nur einmal am Tag, der Stand davor genuegt. */
    $bewertung['heizfall'] = !empty($cfg['verlauf_ein'])
        ? rk_heizfall(rk_aussen_mittel(isset($verlauf['aussen']) ? $verlauf['aussen'] : array(), $jetzt), $cfg['heizgrenze'])
        : -1;
    $aussen = is_array($stand['aussen']) ? $stand['aussen'] : array('t' => null, 'rf' => null);

    foreach (rk_raeume() as $nr => $r) {
        /* 0.11.40 (R2): ein Raum mit der Quellenart haus/klima holt keine Adresse - weder die eigene noch die
         * gemeinsame; seine Werte kommen aus der Ablage der Lesesitzung (rk_haus_wert()). */
        $rk_haus_r = ($r['quelle_art'] === 'haus');
        if ($rk_haus_r) { $r['quelle'] = ''; $r['quelle_rf'] = ''; }
        $quelle = trim((string) $r['quelle']) !== '' ? $r['quelle'] : $cfg['quelle'];
        $daten = null;
        if (!$rk_haus_r && trim((string) $r['quelle']) === '' && trim((string) $cfg['quelle']) !== '') {
            // Die gemeinsame Adresse wird EINMAL geholt, nicht je Raum.
            if ($gemeinsam === null) {
                list($gd, $gm) = rk_holen($cfg['quelle'], true);
                $gemeinsam = array($gd, $gm);
                if ($gd === null) { $stand['meldungen']['quelle'] = $gm; }
            }
            $daten = $gemeinsam[0];
        } elseif (!$rk_haus_r && trim((string) $quelle) !== '') {
            list($daten, $m) = rk_holen($quelle, true);
            if ($daten === null) { $stand['meldungen']['raum' . $nr] = $m; }
        }

        /* ---- Die zweite Adresse, nur fuer die Feuchte ----
         *
         * Beim Miniserver ist jeder Baustein eine eigene Adresse; Temperatur
         * und Feuchte sind zwei. Leer heisst weiterhin "dieselbe Antwort wie
         * fuer die Temperatur", und dann wird auch nichts zweites geholt -
         * eine Quelle, die alles auf einmal liefert, wird nicht zweimal
         * gefragt. Gleiche Adressen werden ebenfalls nur einmal geholt. */
        $daten_rf = $daten;
        $q_rf = trim((string) $r['quelle_rf']);
        if ($q_rf !== '' && $q_rf !== trim((string) $quelle)) {
            list($daten_rf, $m2) = rk_holen($q_rf, true);
            if ($daten_rf === null) { $stand['meldungen']['raum' . $nr . '_rf'] = $m2; }
        }

        $roh = array('name' => $r['name'], 't' => null, 'rf' => null,
                     'frsi' => $r['frsi'], 'soll_min' => $r['soll_min'],
                     'soll_max' => $r['soll_max'], 'art' => $r['art'],
                     'erd_t' => $r['erd_t'], 'einheit_t' => $r['einheit_t'],
                     'einheit_rf' => $r['einheit_rf'], 'volumen' => $r['volumen'],
                     'fenster' => $r['fenster'], 't_soll' => $r['t_soll'],
                     'co2_max' => $r['co2_max'], 'co2' => null,
                     'fenster_offen' => null,
                     'zuluft' => null, 'wrg_eta' => $r['wrg_eta'],
                     'wasser_g' => $r['wasser_g'],
                     'ruhe_von' => $r['ruhe_von'], 'ruhe_bis' => $r['ruhe_bis'],
                     'personen' => $r['personen']);
        if (is_array($daten_rf)) {
            $roh['rf'] = rk_pfad($daten_rf, $r['pfad_rf']);
        }
        if (is_array($daten)) {
            $roh['t'] = rk_pfad($daten, $r['pfad_t']);
            if (trim((string) $r['pfad_co2']) !== '') {
                $roh['co2'] = rk_pfad($daten, $r['pfad_co2']);
            }
            if (trim((string) $r['pfad_fenster']) !== '') {
                $roh['fenster_offen'] = rk_pfad($daten, $r['pfad_fenster']);
            }
            if (trim((string) $r['pfad_zuluft']) !== '') {
                $roh['zuluft'] = rk_pfad($daten, $r['pfad_zuluft']);
            }
        }
        /* 0.11.40 (R2): haus/klima in Grad Celsius und Prozent (Regeln/07) - nur ein FRISCHER Wert zaehlt; schweigt
         * der Anbieter, ist die Meldung des Geraets alt oder fehlt der Wert, steht der Raum ohne Werte da. */
        $rk_hl = '';
        if ($rk_haus_r) {
            $rk_hw = rk_haus_wert($hq, 'klima', (string) $r['haus_name'], $jetzt);
            $rk_hl = $rk_hw['lage'];
            $roh['einheit_t'] = 'C';
            $roh['einheit_rf'] = 'proz';
            $roh['t'] = $rk_hl === 'frisch' ? $rk_hw['t'] : null;
            $roh['rf'] = $rk_hl === 'frisch' ? $rk_hw['rf'] : null;
            $roh['co2'] = ($rk_hl === 'frisch' && (int) $r['co2_max'] > 0) ? $rk_hw['co2'] : null;
            if ($rk_hl !== 'frisch') { $stand['meldungen']['raum' . $nr] = 'HAUS_' . strtoupper($rk_hl); }
        }
        /* Der vorige Eintrag desselben Raums - daraus entsteht die
         * Ausfallerkennung: seit wann kein Wert mehr kam und seit wann sich
         * der vorhandene nicht mehr bewegt. */
        $letzt = isset($alt['raeume'][$nr]) && is_array($alt['raeume'][$nr])
            ? $alt['raeume'][$nr] : null;
        $vr = isset($verlauf['raeume'][$nr]) ? $verlauf['raeume'][$nr] : array();
        $abgeleitet = !empty($cfg['verlauf_ein'])
            ? rk_verlauf_werte($vr, $jetzt, $r['volumen'], $cfg['trend_min']) : null;
        $e = rk_raum_rechnen($roh, $aussen, $vorher, $bewertung, $jetzt, $letzt, $abgeleitet);
        if ($rk_haus_r) { $e['haus_lage'] = $rk_hl; }     // 0.11.40 (R2): fuer Oberflaeche und Test
        $e['nr'] = $nr;
        /* 0.11.40 (R5): die Sonnenlast der Fensterbilanz (haus/sonne/raum/<raum>/) - NUR als Hinweis neben dem Urteil;
         * Lueften und Kuehlen sind oben ohne sie gerechnet und bleiben, wie sie sind. */
        if (!empty($cfg['sonne_ein']) && $r['sonne_raum'] !== '') {
            $rk_so = rk_haus_sonne($hq, (string) $r['sonne_raum'], $jetzt);
            $e['sonne_lage'] = $rk_so['lage'];
            if ($rk_so['lage'] === 'frisch') {
                $e['sonne_w'] = $rk_so['watt_rein'];
                $e['sonne_w30'] = $rk_so['watt30'];
                $e['sonne_wh'] = $rk_so['wh_heute'];
            }
        }
        $stand['raeume'][$nr] = $e;
        if (!empty($cfg['verlauf_ein'])) {
            rk_verlauf_raum($vr, $e, $jetzt, $cfg['takt']);
            $verlauf['raeume'][$nr] = $vr;
        }
    }

    /* Der Aussenspeicher - er traegt das gleitende Mittel und damit die
     * Unterscheidung Heiz- gegen Kuehlfall. Er laeuft unabhaengig von den
     * Raeumen; ohne einen einzigen eingerichteten Raum fuellt er sich
     * trotzdem, und das ist richtig so. */
    if (!empty($cfg['verlauf_ein'])) {
        $va = isset($verlauf['aussen']) ? $verlauf['aussen'] : array();
        rk_verlauf_aussen($va, isset($stand['aussen']['t']) ? $stand['aussen']['t'] : null,
                          $jetzt);
        $verlauf['aussen'] = $va;
        $stand['aussen_mittel'] = rk_aussen_mittel($va, $jetzt);
    } else {
        $stand['aussen_mittel'] = null;
    }
    $stand['heizfall'] = rk_heizfall($stand['aussen_mittel'], $cfg['heizgrenze']);

    /* ---- Zusammenfassung ---- */
    $stand['schimmel_n'] = 0;
    $stand['lueften_n'] = 0;
    $stand['feucht_n'] = 0;
    $stand['trocken_n'] = 0;
    $stand['ohne_n'] = 0;
    $stand['steht_n'] = 0;
    $stand['kuehl_n'] = 0;
    $stand['co2_n'] = 0;
    $stand['fenster_n'] = 0;
    /* Neu in 0.11.0 - hinten angehaengt, wie es die Regel verlangt. */
    $stand['ampellos_n'] = 0;
    $stand['schwuel_n'] = 0;
    $stand['zwang_n'] = 0;
    $stand['sperre_n'] = 0;
    $stand['vereist_n'] = 0;
    $mit_werten = 0;
    foreach ($stand['raeume'] as $e) {
        /* === 1 und nicht "wahr". Seit 0.11.2 kann SCHIMMEL auch -1 tragen
         * ("keine Aussage moeglich"), und -1 ist in PHP wahr. Ein blosses
         * `if ($e['schimmel'])` haette jeden stummen Fuehler als
         * Schimmelgefahr gezaehlt - aus einer fehlenden Aussage waere ein
         * Alarm geworden. */
        if ((int) $e['schimmel'] === 1) { $stand['schimmel_n']++; }
        if ($e['lueften']) { $stand['lueften_n']++; }
        if ($e['feucht']) { $stand['feucht_n']++; }
        if ($e['trocken']) { $stand['trocken_n']++; }
        if ($e['ok']) { $mit_werten++; } else { $stand['ohne_n']++; }
        if (!empty($e['steht'])) { $stand['steht_n']++; }
        if (!empty($e['kuehlen'])) { $stand['kuehl_n']++; }
        if (!empty($e['co2_hoch'])) { $stand['co2_n']++; }
        if (!empty($e['fenster_zu'])) { $stand['fenster_n']++; }
        /* Raeume, ueber deren Schimmelgefahr sich NICHTS sagen laesst.
         * Die Ampel steht dort auf -1; frueher stand dort eine 0, und die
         * war von "gemessen und unbedenklich" nicht zu unterscheiden. Wer
         * einen Waechter auf schimmel_n legt, braucht diese Zahl daneben.
         *
         * OHNE die $e['ok']-Bedingung, seit 0.11.2. Sie stand dort, solange
         * ein stummer Fuehler AMPEL=0 lieferte - dann waere er hier gar
         * nicht aufgefallen. Seit dem Ausfallzweig oben AMPEL=-1 setzt, ist
         * er genau das, was der Name sagt: ein Raum, ueber dessen
         * Schimmelgefahr sich nichts sagen laesst. Ihn hier auszunehmen
         * hiesse, die Zahl kleiner zu machen als die Wirklichkeit. Wie viele
         * Raeume ueberhaupt Werte tragen, sagt OK daneben. */
        if (isset($e['ampel']) && (int) $e['ampel'] < 0) { $stand['ampellos_n']++; }
        if (!empty($e['schwuel']) && (int) $e['schwuel'] === 1) { $stand['schwuel_n']++; }
        if (!empty($e['zwang'])) { $stand['zwang_n']++; }
        if (!empty($e['sperre'])) { $stand['sperre_n']++; }
        if (!empty($e['vereist'])) { $stand['vereist_n']++; }
    }
    /* OK zaehlt Raeume MIT WERTEN, nicht eingetragene Raeume.
     *
     * Gemessen am 24.08.2026: mit einer Quelle, die nur unlesbare Werte
     * lieferte, stand in der Antwortzeile OK=1 und ALTER=1 - frisch und in
     * Ordnung -, waehrend jeder einzelne Raum auf '-' stand. Ein Waechter
     * in Loxone konnte diesen Zustand von einem gesunden nicht
     * unterscheiden. */
    $stand['ok'] = $mit_werten > 0 ? 1 : 0;
    $stand['mit_werten'] = $mit_werten;

    /* Der Zeitstempel der WERTE wandert nur bei Erfolg. Hat kein Raum
     * geantwortet, bleibt der alte stehen - und ALTER waechst, wie es soll.
     * Bis 0.10.1 wurde er bedingungslos aufgefrischt und mass damit nur
     * noch, dass der Cron lief. */
    $stand['ts'] = ($mit_werten > 0)
        ? $jetzt
        : (isset($alt['ts']) ? (int) $alt['ts'] : 0);

    /* Der Rueckgabewert wird angesehen: schlaegt das Schreiben fehl, zeigte
     * die Oberflaeche sonst alte Zahlen als aktuelle. */
    if (!rk_json_schreiben($p['datadir'] . '/stand.json', $stand)) {
        $stand['meldungen']['stand'] = 'NICHT_GESPEICHERT';
    }
    if (!empty($cfg['verlauf_ein'])) { rk_verlauf_schreiben($verlauf); }

    /* Erst hier loesen: der Verlauf ist der Teil, um den es bei der Sperre
     * geht, und er wird eine Zeile darueber geschrieben. Das Versenden
     * darunter liest nur noch. */
    if (is_resource($sperre)) {
        @flock($sperre, LOCK_UN);
        @fclose($sperre);
    }

    foreach ($stand['meldungen'] as $k => $m) {
        rk_log_gebremst('quelle_' . $k, 'Quelle ' . $k . ': ' . $m);
    }
    /* M2 braucht den vorigen Stand: welcher Raum war beim letzten Lauf noch da. */
    rk_mqtt_senden($stand, $alt);
    return $stand;
}

/* ==================================================================
 * Haus-Themen (0.11.40, Entscheidungen des Hausherrn 21.11.2026: "Raumklima, Ansage je Raum bauen"; "Setze
 * Raum-Themen unter haus/raumklima um. Mache die Kopplung.") - alles ab Werk aus bzw. ohne Verhaltensaenderung:
 *   Lesen  haus/klima/<name>/temperatur|feuchte|co2|zeit|anbieter|frist je Raum mit der Quellenart "haus/klima",
 *          haus/wetter/<name>/temperatur|feuchte|zeit|anbieter fuer die Aussenluft (aussen_art 'haus'),
 *          haus/sonne/ts und haus/sonne/raum/<raum>/watt_rein|watt30|wh_heute (Fensterbilanz 0.12.37, sonne_ein),
 *          dazu die Zaehler haus/klima|wetter/zaehler/<anbieter> der gemeldeten Anbieter.
 *   Senden haus/raumklima/... (haus_raumklima_ein, wirkt nur mit mqtt_ein).
 * Technik wie die Linien ohne Dauerdienst (Regeln/07, Abfahrts-Assistent 1.6.45 abfahrt_haus_sitzung()): eine kurze
 * TCP-Sitzung am Broker aus general.json, genaue Themen (keine Platzhalter), hoechstens RK_HAUS_THEMEN_MAX, Kennwort nur
 * im CONNECT-Paket. Raumklima hat keinen Minutenlauf, sondern den Abruf alle fuenf Minuten: der Abruf liest VOR dem
 * Rechnen selbst (rk_haus_lesen(), bis RK_HAUS_FENSTER s, bis jeder gewartete Zaehler einmal live kam) - derselbe
 * handgeschriebene Client wie rk_mqtt_behalten_liste(), um Senden und Fenster erweitert. Ein abgekoppelter Leser
 * braucht es hier nicht: der Takt (mindestens 300 s) ist laenger als das Fenster, und gerechnet wird mit dem Stand
 * genau dieser Sitzung. Eigene Haus-Themen gehen direkt an den Broker, nie ueber den UDP-Eingang des Gateways.
 * Ein Abnehmer schreibt nichts unter fremden Haus-Themen und raeumt nie fremde Themen ab.
 * ================================================================== */

/** Frist der Haus-Themen (Regeln/07 Nr. 15): ein Zaehler, der sich binnen 120 s nicht aendert, heisst "schweigt". */
if (!defined('RK_HAUS_FRIST')) { define('RK_HAUS_FRIST', 120); }
/** haus/klima und haus/wetter: Werte nur, solange zeit juenger als eine Stunde ist (Regeln/07) - die Vorgabe, wenn
 *  der Anbieter keine gueltige frist nennt. */
if (!defined('RK_HAUS_KLIMA_ALTER')) { define('RK_HAUS_KLIMA_ALTER', 3600); }
/** haus/klima/<name>/frist (Regeln/07 Nr. 15, 0.11.43): nur eine ganze Zahl von RK_HAUS_KLIMA_ALTER bis zu dieser
 *  Grenze (Sekunden) gilt; alles andere heisst eine Stunde. */
if (!defined('RK_HAUS_FRIST_MAX')) { define('RK_HAUS_FRIST_MAX', 43200); }
/** haus/sonne: der Satz gilt, solange ts juenger als 15 Minuten ist (Regeln/07, Fensterbilanz). */
if (!defined('RK_HAUS_SONNE_ALTER')) { define('RK_HAUS_SONNE_ALTER', 900); }
/** Hoechstens so viele genaue Themen in einer Sitzung (wie ABFAHRT_HAUS_THEMEN_MAX). */
if (!defined('RK_HAUS_THEMEN_MAX')) { define('RK_HAUS_THEMEN_MAX', 50); }
/** Platz fuer die Zaehler der Anbieter, die erst die Sitzung selbst nennt (zweites SUBSCRIBE). */
if (!defined('RK_HAUS_ZAEHLER_PLATZ')) { define('RK_HAUS_ZAEHLER_PLATZ', 4); }
/** Das Fenster der Lesesitzung in Sekunden (eine Sendeperiode der Zaehler von 60 s plus Spiel). */
if (!defined('RK_HAUS_FENSTER')) { define('RK_HAUS_FENSTER', 65); }

/** Reservierte Namen je Bereich (Regeln/07, Namensregel): nie ein <name>. */
function rk_haus_reserviert($bereich)
{
    $r = array('zaehler', 'anbieter');
    if ($bereich === 'wetter') {
        $r = array_merge($r, array('jetzt', 'heute', 'morgen', 'warnung', 'pollen', 'ok', 'datum', 'datum_text', 'zeit', 'sprache'));
    }
    return $r;
}

/**
 * Ist $n ein Name in der Form der Namensregel (Regeln/07): klein, nur a-z, 0-9, _ und -, hoechstens 40 Zeichen, nicht
 * reserviert? Eingetragen wird der Name GENAU so, wie ihn der Anbieter meldet - das Formular biegt nichts zurecht.
 */
function rk_haus_name_ok($n, $bereich = 'klima')
{
    $n = (string) $n;
    return (bool) preg_match('/^[a-z0-9_\-]{1,40}$/', $n) && !in_array($n, rk_haus_reserviert($bereich), true);
}

/**
 * 0.11.44: Der Name, unter dem gelesen wird: der gespeicherte, wenn er die Namensregel erfuellt, sonst ''. Ein
 * ungueltiger gespeicherter Name bleibt in der Konfiguration stehen (rk_config() leert ihn nicht mehr still) und wird
 * im Reiter Test und am Feld gemeldet (rk_haus_namen_ungueltig()).
 */
function rk_haus_name_gilt($n, $bereich = 'klima')
{
    $n = is_string($n) ? $n : '';
    return ($n !== '' && rk_haus_name_ok($n, $bereich)) ? $n : '';
}

/** 0.11.44: Der Name unter haus/wetter, unter dem gelesen wird ('' = keiner oder ungueltig). */
function rk_aussen_haus_name($cfg)
{
    return rk_haus_name_gilt(isset($cfg['aussen_haus_name']) ? $cfg['aussen_haus_name'] : '', 'wetter');
}

/**
 * 0.11.44: Die GESPEICHERTEN Namen unter haus/, die die Namensregel nicht erfuellen - je Fund array('feld' =>
 * Formularfeld, 'raum' => Nummer (0 = Aussenluft), 'raumname', 'schluessel', 'wert'); leer = keiner. Liest die
 * Konfiguration ohne zu schreiben (rk_config(false)).
 */
function rk_haus_namen_ungueltig($cfg = null)
{
    if (!is_array($cfg)) { $cfg = rk_config(false); }
    $aus = array();
    foreach ((isset($cfg['raeume']) && is_array($cfg['raeume'])) ? $cfg['raeume'] : array() as $i => $r) {
        if (!is_array($r)) { continue; }
        foreach (array('haus_name' => 'r_haus_name', 'sonne_raum' => 'r_sonne_raum') as $k => $f) {
            $w = (isset($r[$k]) && is_string($r[$k])) ? $r[$k] : '';
            if ($w !== '' && rk_haus_name_gilt($w, 'klima') === '') {
                $aus[] = array('feld' => $f . '[' . (int) $i . ']', 'raum' => (int) $i + 1,
                               'raumname' => isset($r['name']) ? (string) $r['name'] : '', 'schluessel' => $k, 'wert' => $w);
            }
        }
    }
    $w = (isset($cfg['aussen_haus_name']) && is_string($cfg['aussen_haus_name'])) ? $cfg['aussen_haus_name'] : '';
    if ($w !== '' && rk_haus_name_gilt($w, 'wetter') === '') {
        $aus[] = array('feld' => 'aussen_haus_name', 'raum' => 0, 'raumname' => '', 'schluessel' => 'aussen_haus_name',
                       'wert' => $w);
    }
    return $aus;
}

/** 0.11.44: Ein Fund aus rk_haus_namen_ungueltig() als Klartext - roh, maskiert wird bei der Ausgabe. */
function rk_haus_namen_text(array $x)
{
    $feld = array('haus_name' => 'EINST.HAUS_NAME', 'sonne_raum' => 'EINST.SONNE_RAUM',
                  'aussen_haus_name' => 'EINST.AUSSEN_HAUS_NAME');
    $wert = rk_zeichen_kuerzen((string) $x['wert'], 60);
    if ((int) $x['raum'] === 0) {
        return sprintf(rk_t('EINST.HN_AUSSEN'), rk_t($feld[$x['schluessel']]), $wert);
    }
    return sprintf(rk_t('EINST.HN_RAUM'), (int) $x['raum'], ((string) $x['raumname'] !== '') ? ' (' . $x['raumname'] . ')' : '',
                   rk_t($feld[$x['schluessel']]), $wert);
}

/**
 * 0.11.44: Zeile des Reiters Test - erfuellen die gespeicherten Namen unter haus/ die Namensregel? 0 Kreuz mit Raum,
 * Feld und Wert; 1 Haken mit der Zahl der angesehenen Namen; 2 Strich, wenn keiner eingetragen ist (leere Menge).
 */
function rk_pruefe_haus_namen($cfg = null)
{
    if (!is_array($cfg)) { $cfg = rk_config(false); }
    $n = 0;
    foreach ((isset($cfg['raeume']) && is_array($cfg['raeume'])) ? $cfg['raeume'] : array() as $r) {
        foreach (array('haus_name', 'sonne_raum') as $k) {
            if (is_array($r) && isset($r[$k]) && is_string($r[$k]) && $r[$k] !== '') { $n++; }
        }
    }
    if (isset($cfg['aussen_haus_name']) && is_string($cfg['aussen_haus_name']) && $cfg['aussen_haus_name'] !== '') { $n++; }
    if ($n === 0) { return array(2, rk_t('PRUEFTEXT.HN_KEINE')); }
    $f = rk_haus_namen_ungueltig($cfg);
    if (!$f) { return array(1, sprintf(rk_t('PRUEFTEXT.HN_OK'), $n)); }
    return array(0, sprintf(rk_t('PRUEFTEXT.HN_FALSCH'), count($f), $n, implode('; ', array_map('rk_haus_namen_text', $f))));
}

/**
 * Ein Raumname als <name> nach der gemeinsamen Namensregel (Regeln/07 Nr. 15, Entscheidung des Hausherrn 22.11.2026), wie
 * ew_haus_name() (Ecowitt-Weiche), hausName() (Zigbee2MqttNG) und klima_name() (BLE-Scanner NG): klein, ae/oe/ue/ss,
 * jede Folge anderer Zeichen ausser a-z, 0-9, _ und - wird ein _, _ am Rand faellt weg, hoechstens 40 Zeichen
 * (danach rechts kein _); '' = unbrauchbar.
 * Wortgleich fb_sonne_raumname() (Fensterbilanz 0.12.39). Bis 0.11.40: rk_haus_name_alt().
 */
function rk_haus_name($text)
{
    $t = str_replace(array("\u{00E4}", "\u{00F6}", "\u{00FC}", "\u{00DF}", "\u{00C4}", "\u{00D6}", "\u{00DC}"),
                     array('ae', 'oe', 'ue', 'ss', 'ae', 'oe', 'ue'), (string) $text);
    $t = preg_replace('/[^a-z0-9_-]+/', '_', strtolower($t));
    $t = rtrim(substr(trim((string) $t, '_'), 0, 40), '_');
    return rk_haus_name_ok($t, 'klima') ? $t : '';
}

/**
 * Eine kurze Sitzung am Broker - Abschrift von abfahrt_haus_sitzung() (Abfahrts-Assistent 1.6.45), die Anmeldung wie
 * rk_mqtt_behalten_liste() dieser Linie. Erweitert um $nachlesen: function (Werte) -> array('lesen' => [], 'warten' =>
 * []) fuer ein zweites SUBSCRIBE nach dem Zurueckbehaltenen (die Zaehler der Anbieter, deren Namen erst unter
 * .../anbieter stehen).
 *   $senden  Thema => array(Wert, retain) - PUBLISH QoS 0; eine leere Nutzlast nur mit retain (Abraeumen)
 *   $lesen   genaue Themen (kein # und kein +); SUBSCRIBE QoS 0, SUBACK mit Rueckgabebyte-Pruefung
 *   $warten  Themen, die LIVE (Retain-Bit 0) gesehen sein muessen, bevor das Fenster endet
 *   $fenster Sekunden ab dem ersten SUBACK, hoechstens 66; ohne $warten endet das Lesen 1 s nach dem SUBACK
 * Rueckgabe array('lage' => ok|kein_broker|abgelehnt|zeit, 'werte' => Thema => Wert, 'live' => Thema => true,
 * 'gesendet' => n, 'themen' => n gelesen, 'weggelassen' => Themen ueber der Grenze). Client-ID 'rkhaus<pid>'.
 */
function rk_haus_sitzung(array $senden, array $lesen, array $warten, $fenster, $nachlesen = null)
{
    $aus = array('lage' => 'kein_broker', 'werte' => array(), 'live' => array(), 'gesendet' => 0,
                 'themen' => 0, 'weggelassen' => array());
    $p = rk_paths();
    if ($p['home'] === '') { return $aus; }
    $gen = rk_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross]) && is_scalar($m[$gross])) { return (string) $m[$gross]; }
        return (isset($m[$klein]) && is_scalar($m[$klein])) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $genau = function (array $liste) {
        $o = array();
        foreach ($liste as $t) {
            $t = (string) $t;
            if ($t !== '' && strpbrk($t, "#+\0") === false) { $o[$t] = true; }
        }
        return array_keys($o);
    };
    $alle = $genau($lesen);
    $soll = array_slice($alle, 0, RK_HAUS_THEMEN_MAX);
    $aus['weggelassen'] = array_slice($alle, RK_HAUS_THEMEN_MAX);
    $warte = array();
    foreach ($warten as $t) {
        if (in_array((string) $t, $soll, true)) { $warte[(string) $t] = true; }
    }
    $fenster = max(0.0, min(66.0, (float) $fenster));

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);
    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Eine Frist ueber allem: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, haelt die Sitzung
     * nicht ueber ihr Fenster hinaus fest (wie abfahrt_haus_sitzung() seit 1.6.35). */
    $lies_bis = microtime(true) + $fenster + 8.0;
    $lies = function ($n) use ($s, $lies_bis) {
        $d = '';
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0;
        $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };
    /* Ein PUBLISH merken: Wert und, ohne Retain-Bit, "live gesehen". Nur abonnierte Themen. */
    $merke = function ($pk) use (&$aus, &$soll) {
        if (strlen($pk[1]) < 2) { return; }
        $tl = unpack('n', substr($pk[1], 0, 2));
        $t = substr($pk[1], 2, $tl[1]);
        $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
        if (!in_array($t, $soll, true)) { return; }
        $aus['werte'][$t] = (string) substr($pk[1], $versatz);
        if (!($pk[0] & 1)) { $aus['live'][$t] = true; }
    };
    /* SUBSCRIBE mit Kennung $id, bis zu 3 s auf das passende SUBACK warten. ok | abgelehnt | zeit */
    $abonnieren = function (array $themen, $id) use ($s, $zk, $laenge, $paket, $merke) {
        $sub = pack('n', $id);
        foreach ($themen as $t) { $sub .= $zk($t) . chr(0); }
        if (@fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub) === false) { return 'zeit'; }
        $ende = microtime(true) + 3.0;
        while (microtime(true) < $ende) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            $art = $pk[0] >> 4;
            if ($art === 9 && strlen($pk[1]) >= 2) {
                $k = unpack('n', substr($pk[1], 0, 2));
                if ((int) $k[1] !== (int) $id) { continue; }
                $rc = (string) substr($pk[1], 2);
                if (strlen($rc) !== count($themen)) { return 'abgelehnt'; }
                for ($i = 0; $i < strlen($rc); $i++) {
                    if (ord($rc[$i]) >= 0x80) { return 'abgelehnt'; }
                }
                return 'ok';
            } elseif ($art === 3) {
                $merke($pk);
            }
        }
        return 'zeit';
    };

    $flags = 0x02;
    $nutz = $zk('rkhaus' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 90);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) === false) {
        fclose($s);
        return $aus;
    }
    $ack = $paket();
    if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) {
        fclose($s);
        $aus['lage'] = 'zeit';
        return $aus;
    }
    if (ord($ack[1][1]) !== 0) {
        fclose($s);
        $aus['lage'] = 'abgelehnt';
        return $aus;
    }
    $lage = 'ok';
    $suback_zeit = microtime(true);
    if ($soll) {
        $lage = $abonnieren($soll, 1);
        $suback_zeit = microtime(true);
        /* Zurueckbehaltenes kommt unmittelbar nach dem SUBACK - eine Sekunde einsammeln. */
        if ($lage === 'ok') {
            $ende = $suback_zeit + 1.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { if (feof($s)) { break; } continue; }
                if (($pk[0] >> 4) === 3) { $merke($pk); }
            }
        }
        if ($lage === 'ok' && is_callable($nachlesen)) {
            $x = call_user_func($nachlesen, $aus['werte']);
            $neu = array();
            foreach ($genau(isset($x['lesen']) ? (array) $x['lesen'] : array()) as $t) {
                if (!in_array($t, $soll, true)) { $neu[] = $t; }
            }
            $platz = max(0, RK_HAUS_THEMEN_MAX - count($soll));
            $aus['weggelassen'] = array_merge($aus['weggelassen'], array_slice($neu, $platz));
            $neu = array_slice($neu, 0, $platz);
            if ($neu) {
                $soll = array_merge($soll, $neu);
                $lage = $abonnieren($neu, 2);
                foreach ((isset($x['warten']) ? (array) $x['warten'] : array()) as $t) {
                    if (in_array((string) $t, $neu, true)) { $warte[(string) $t] = true; }
                }
            }
        }
    }
    $aus['themen'] = count($soll);
    if ($lage === 'ok') {
        foreach ($senden as $t => $wr) {
            $t = (string) $t;
            $w = (string) (is_array($wr) ? $wr[0] : $wr);
            $ret = is_array($wr) && !empty($wr[1]);
            if ($t === '' || strpbrk($t, "#+\0") !== false || ($w === '' && !$ret)) { continue; }
            $rumpf = $zk($t) . $w;
            if (@fwrite($s, chr(0x30 | ($ret ? 1 : 0)) . $laenge(strlen($rumpf)) . $rumpf) !== false) {
                $aus['gesendet']++;
            }
        }
    }
    if ($lage === 'ok' && $soll && $warte) {
        $offen = function () use (&$aus, &$warte) {
            foreach (array_keys($warte) as $t) { if (empty($aus['live'][$t])) { return true; } }
            return false;
        };
        $ende = $suback_zeit + max(1.0, $fenster);
        while (microtime(true) < $ende && $offen()) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            if (($pk[0] >> 4) === 3) { $merke($pk); }
        }
    }
    @fwrite($s, chr(0xE0) . chr(0));
    fclose($s);
    $aus['lage'] = $lage;
    return $aus;
}

/** Die Ablage der gelesenen Haus-Quellen (Datenordner, 0600): der Abruf schreibt, Oberflaeche und Test lesen. */
function rk_haus_quellen_datei()
{
    return rk_paths()['datadir'] . '/haus_quellen.json';
}

/** Die gelesenen Haus-Quellen: array('sitzung', 'werte', 'zaehler', 'sonne') oder array() vor der ersten Sitzung. */
function rk_haus_quellen()
{
    $d = rk_json_lesen(rk_haus_quellen_datei());
    return is_array($d) ? $d : array();
}

/**
 * Was ist eingeschaltet? array('klima' => Namen, 'co2' => Namen, 'wetter' => Name|'', 'sonne' => Raeume). Nur
 * eingerichtete Raeume (rk_raeume()); ein Name, den zwei Raeume tragen, wird einmal gelesen.
 */
function rk_haus_bedarf()
{
    $cfg = rk_config();
    $k = array();
    $co2 = array();
    $so = array();
    foreach (rk_raeume() as $r) {
        if ($r['quelle_art'] === 'haus' && $r['haus_name'] !== '') {
            $k[$r['haus_name']] = true;
            if ((int) $r['co2_max'] > 0) { $co2[$r['haus_name']] = true; }
        }
        if (!empty($cfg['sonne_ein']) && $r['sonne_raum'] !== '') { $so[$r['sonne_raum']] = true; }
    }
    return array('klima' => array_keys($k), 'co2' => array_keys($co2),
                 'wetter' => ($cfg['aussen_art'] === 'haus' ? rk_aussen_haus_name($cfg) : ''),
                 'sonne' => array_keys($so));
}

/**
 * Die Themen der Lesesitzung in Rangfolge - was ueber der Grenze liegt, faellt von hinten weg: zuerst je Raum
 * Temperatur, Feuchte, Zeit und Anbieter, dann die Aussenluft, dann haus/sonne/ts, dann die Frist je Raum (0.11.43;
 * faellt sie weg, gilt eine Stunde - strenger, nie laenger), dann die Sonnenwerte je Raum, zuletzt CO2.
 */
function rk_haus_lesethemen(array $b)
{
    $kern = array();
    $spaet = array();
    foreach ($b['klima'] as $n) { $spaet[] = 'haus/klima/' . $n . '/frist'; }
    foreach ($b['klima'] as $n) {
        foreach (array('temperatur', 'feuchte', 'zeit', 'anbieter') as $f) { $kern[] = 'haus/klima/' . $n . '/' . $f; }
    }
    if ($b['wetter'] !== '') {
        foreach (array('temperatur', 'feuchte', 'zeit', 'anbieter') as $f) { $kern[] = 'haus/wetter/' . $b['wetter'] . '/' . $f; }
    }
    if ($b['sonne']) {
        $kern[] = 'haus/sonne/ts';
        foreach ($b['sonne'] as $r) {
            foreach (array('watt_rein', 'watt30', 'wh_heute') as $f) { $spaet[] = 'haus/sonne/raum/' . $r . '/' . $f; }
        }
    }
    foreach ($b['co2'] as $n) { $spaet[] = 'haus/klima/' . $n . '/co2'; }
    return array_merge($kern, $spaet);
}

/**
 * Das Ergebnis einer Lesesitzung in die Ablage einarbeiten (Bauart abfahrt_haus_merken()). Werte: die retained
 * gelesenen (ein bestaetigtes Abo ohne Wert heisst ''); scheitert die Sitzung, bleiben die alten Werte - gewertet wird
 * ueber die Zaehler, nie ueber das Alter der Ablage. Zaehler je bereich/anbieter: der zuletzt LIVE gesehene Wert und
 * 'seit' = Zeitpunkt seiner letzten Aenderung; ein live gesehener, aber unveraenderter Zaehler verlaengert nichts
 * (Anbieter klemmt). Sonne: nur ein live gesehenes haus/sonne/ts mit den live gesehenen Raumwerten derselben Sitzung.
 */
function rk_haus_merken(array $alt, array $erg, array $themen, $jetzt)
{
    $c = array('werte' => array(),
               'zaehler' => (isset($alt['zaehler']) && is_array($alt['zaehler'])) ? $alt['zaehler'] : array(),
               'sonne' => (isset($alt['sonne']) && is_array($alt['sonne'])) ? $alt['sonne'] : null);
    if ($erg['lage'] === 'ok') {
        foreach ($themen as $t) {
            if (strpos($t, 'haus/sonne/') === 0) { continue; }
            $c['werte'][$t] = isset($erg['werte'][$t]) ? (string) $erg['werte'][$t] : '';
        }
    } else {
        $c['werte'] = (isset($alt['werte']) && is_array($alt['werte'])) ? $alt['werte'] : array();
    }
    foreach ($erg['werte'] as $t => $w) {
        if (!preg_match('#^haus/(klima|wetter)/zaehler/([A-Za-z0-9_\-]{1,64})$#', (string) $t, $mm)) { continue; }
        $k = $mm[1] . '/' . $mm[2];
        $e = (isset($c['zaehler'][$k]) && is_array($c['zaehler'][$k])) ? $c['zaehler'][$k] : array('wert' => null, 'seit' => 0);
        if (!empty($erg['live'][$t]) && (string) $w !== (string) $e['wert']) {
            $e = array('wert' => (string) $w, 'seit' => (int) $jetzt);
        }
        $c['zaehler'][$k] = $e;
    }
    if (!empty($erg['live']['haus/sonne/ts']) && isset($erg['werte']['haus/sonne/ts'])
        && preg_match('/^\d{9,11}$/', (string) $erg['werte']['haus/sonne/ts'])) {
        $r = array();
        foreach ($erg['werte'] as $t => $w) {
            if (!empty($erg['live'][$t]) && is_numeric($w)
                && preg_match('#^haus/sonne/raum/([a-z0-9_\-]{1,40})/(watt_rein|watt30|wh_heute)$#', (string) $t, $mm)) {
                $r[$mm[1]][$mm[2]] = (int) round((float) $w);
            }
        }
        $c['sonne'] = array('ts' => (int) $erg['werte']['haus/sonne/ts'], 'gesehen' => (int) $jetzt, 'raeume' => $r);
    }
    return $c;
}

/**
 * Die Lesesitzung des Abrufs (bin/raumklima_abruf.php, vor dem Rechnen). Nichts eingeschaltet: die Ablage weg, keine
 * Sitzung. Eigene Sperre (.haus_lesen.lock, nicht blockierend). Rueckgabe aus | laeuft | Lage der Sitzung.
 */
function rk_haus_lesen($fenster = RK_HAUS_FENSTER)
{
    $datei = rk_haus_quellen_datei();
    $themen = rk_haus_lesethemen(rk_haus_bedarf());
    if (!$themen) {
        if (is_file($datei)) { @unlink($datei); }
        return 'aus';
    }
    $p = rk_paths();
    if (!is_dir($p['datadir'])) { return 'aus'; }
    $fh = @fopen($p['datadir'] . '/.haus_lesen.lock', 'c');
    if ($fh === false) { return 'laeuft'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return 'laeuft'; }
    $grenze = RK_HAUS_THEMEN_MAX - RK_HAUS_ZAEHLER_PLATZ;
    $weg = array_slice($themen, $grenze);
    $themen = array_slice($themen, 0, $grenze);
    $warten = in_array('haus/sonne/ts', $themen, true) ? array('haus/sonne/ts') : array();
    $erg = rk_haus_sitzung(array(), $themen, $warten, $fenster, function ($werte) {
        $l = array();
        foreach ($werte as $t => $w) {
            if (preg_match('#^haus/(klima|wetter)/[a-z0-9_\-]{1,40}/anbieter$#', (string) $t, $mm)
                && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', (string) $w)) {
                $l['haus/' . $mm[1] . '/zaehler/' . $w] = true;
            }
        }
        $l = array_keys($l);
        return array('lesen' => $l, 'warten' => $l);
    });
    $jetzt = time();
    $c = rk_haus_merken(rk_haus_quellen(), $erg, $themen, $jetzt);
    $c['sitzung'] = array('zeit' => $jetzt, 'lage' => $erg['lage'], 'themen' => (int) $erg['themen'],
                          'weggelassen' => array_values(array_merge($weg, $erg['weggelassen'])));
    if (!rk_json_schreiben($datei, $c, 0600)) {
        rk_log_gebremst('haus_ablage', 'Haus-Themen: die Ablage ' . basename($datei) . ' liess sich nicht schreiben.', 3600);
    }
    if ($erg['lage'] !== 'ok') {
        rk_log_gebremst('haus_lesen', 'Haus-Themen lesen: Sitzung am Broker gescheitert (' . $erg['lage']
            . ') - die Raeume dieser Quelle stehen ohne Werte da, bis eine Sitzung gelingt.', 3600);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg['lage'];
}

/**
 * Ist die Lesesitzung juenger als ein Takt plus 90 s? Gerechnet wird mit dem Stand der letzten Sitzung; der Knopf
 * "Jetzt abrufen" und ?aktion=abrufen lesen nicht selbst (kein Warten im Webserver) und nehmen den Stand der letzten
 * Sitzung, solange der naechste Abruf noch nicht faellig war.
 */
function rk_haus_sitzung_frisch(array $c, $jetzt)
{
    $z = isset($c['sitzung']['zeit']) ? (int) $c['sitzung']['zeit'] : 0;
    $takt = (int) rk_config()['takt'];
    return $z > 0 && $z <= (int) $jetzt + 60 && (int) $jetzt - $z <= $takt + 90;
}

/**
 * Die Gueltigkeitsfrist eines Namens in Sekunden (Regeln/07 Nr. 15, 0.11.43): unter haus/klima die retained frist des
 * Anbieters, wenn sie eine ganze Zahl von RK_HAUS_KLIMA_ALTER bis RK_HAUS_FRIST_MAX ist; fehlt sie, ist sie leer oder
 * liegt sie ausserhalb, und unter haus/wetter immer: RK_HAUS_KLIMA_ALTER. Nie eine laengere Frist als angegeben.
 */
function rk_haus_frist($roh, $bereich)
{
    if ($bereich !== 'klima' || !is_scalar($roh)) { return RK_HAUS_KLIMA_ALTER; }
    $s = trim((string) $roh);
    if (!preg_match('/^[0-9]{1,6}$/', $s)) { return RK_HAUS_KLIMA_ALTER; }
    $f = (int) $s;
    return ($f >= RK_HAUS_KLIMA_ALTER && $f <= RK_HAUS_FRIST_MAX) ? $f : RK_HAUS_KLIMA_ALTER;
}

/**
 * Die Werte eines Namens unter haus/klima bzw. haus/wetter. Rueckgabe array('lage' => frisch | nie | kein_broker |
 * kein_anbieter | schweigt | alt | ohne, 't', 'rf', 'co2', 'zeit', 'anbieter', 'frist'). Nur 'frisch' traegt Werte; ein
 * schweigender Anbieter, eine alte Meldung (aelter als die Frist, rk_haus_frist()) oder eine Aussage ohne Wert (-999,
 * -1) liefern keine - nie alte Werte als frische.
 */
function rk_haus_wert(array $c, $bereich, $name, $jetzt)
{
    $aus = array('lage' => 'nie', 't' => null, 'rf' => null, 'co2' => null, 'zeit' => 0, 'anbieter' => '',
                 'frist' => RK_HAUS_KLIMA_ALTER);
    if (!isset($c['sitzung']) || !is_array($c['sitzung'])) { return $aus; }
    if (!rk_haus_sitzung_frisch($c, $jetzt)) { $aus['lage'] = 'schweigt'; return $aus; }
    $b = 'haus/' . $bereich . '/' . $name . '/';
    $w = (isset($c['werte']) && is_array($c['werte'])) ? $c['werte'] : array();
    if (!array_key_exists($b . 'anbieter', $w)) {
        $aus['lage'] = (isset($c['sitzung']['lage']) && $c['sitzung']['lage'] !== 'ok') ? 'kein_broker' : 'nie';
        return $aus;
    }
    $an = (string) $w[$b . 'anbieter'];
    $aus['anbieter'] = $an;
    if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $an)) { $aus['lage'] = 'kein_anbieter'; return $aus; }
    $z = (isset($c['zaehler'][$bereich . '/' . $an]) && is_array($c['zaehler'][$bereich . '/' . $an]))
        ? $c['zaehler'][$bereich . '/' . $an] : array('seit' => 0);
    $seit = (int) $z['seit'];
    $sz = (int) $c['sitzung']['zeit'];
    if (!($seit > 0 && $seit <= $sz && $sz - $seit <= RK_HAUS_FRIST)) { $aus['lage'] = 'schweigt'; return $aus; }
    $zeit = isset($w[$b . 'zeit']) && is_numeric($w[$b . 'zeit']) ? (int) $w[$b . 'zeit'] : -1;
    $aus['zeit'] = $zeit;
    $aus['frist'] = rk_haus_frist(isset($w[$b . 'frist']) ? $w[$b . 'frist'] : null, $bereich);
    if ($zeit <= 0 || $zeit > (int) $jetzt + 60 || (int) $jetzt - $zeit > $aus['frist']) {
        $aus['lage'] = 'alt';
        return $aus;
    }
    $t = isset($w[$b . 'temperatur']) ? trim((string) $w[$b . 'temperatur']) : '';
    $rf = isset($w[$b . 'feuchte']) ? trim((string) $w[$b . 'feuchte']) : '';
    $co2 = isset($w[$b . 'co2']) ? trim((string) $w[$b . 'co2']) : '';
    if (is_numeric($t) && (float) $t > -900.0) { $aus['t'] = (float) $t; }
    if (is_numeric($rf) && (float) $rf >= 0.0) { $aus['rf'] = (float) $rf; }
    if (is_numeric($co2) && (float) $co2 >= 0.0) { $aus['co2'] = (float) $co2; }
    $aus['lage'] = ($aus['t'] === null && $aus['rf'] === null) ? 'ohne' : 'frisch';
    return $aus;
}

/**
 * Die Sonnenlast eines Raums aus haus/sonne (Fensterbilanz 0.12.37): array('lage' => nie | schweigt | ohne_raum |
 * frisch, 'watt_rein', 'watt30', 'wh_heute', 'ts'). Gueltig, solange ts juenger als 15 Minuten ist; watt30 -1 heisst
 * "ohne Vorausschau".
 */
function rk_haus_sonne(array $c, $raum, $jetzt)
{
    $aus = array('lage' => 'nie', 'watt_rein' => null, 'watt30' => null, 'wh_heute' => null, 'ts' => 0);
    if (!isset($c['sonne']) || !is_array($c['sonne']) || empty($c['sonne']['ts'])) { return $aus; }
    $ts = (int) $c['sonne']['ts'];
    $aus['ts'] = $ts;
    if ($ts > (int) $jetzt + 60 || (int) $jetzt - $ts > RK_HAUS_SONNE_ALTER) { $aus['lage'] = 'schweigt'; return $aus; }
    $r = (isset($c['sonne']['raeume'][$raum]) && is_array($c['sonne']['raeume'][$raum])) ? $c['sonne']['raeume'][$raum] : array();
    if (!isset($r['watt_rein'])) { $aus['lage'] = 'ohne_raum'; return $aus; }
    $aus['watt_rein'] = (int) $r['watt_rein'];
    $aus['watt30'] = isset($r['watt30']) ? (int) $r['watt30'] : -1;
    $aus['wh_heute'] = isset($r['wh_heute']) ? (int) $r['wh_heute'] : -1;
    $aus['lage'] = 'frisch';
    return $aus;
}

/** Der <name> nach der Regel bis 0.11.40 (jedes Zeichen einzeln zu _, am Rand nichts entfernt) - nur fuer
 *  rk_haus_altthemen(), um nach dem Update die Themen unter dem alten Namen einmal abzuraeumen. */
function rk_haus_name_alt($text)
{
    $t = strtr((string) $text, array('Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'));
    $t = preg_replace('/[^a-z0-9_\-]/u', '_', strtolower($t));
    if (!is_string($t)) { return ''; }
    $t = substr($t, 0, 40);
    return rk_haus_name_ok($t, 'klima') ? $t : '';
}

/**
 * 22.11.2026 (gemeinsame Namensregel): die Raumthemen, unter denen dieses Plugin bis 0.11.40 gesendet haben kann - je
 * Raum, dessen alter Name anders lautet; ohne die Themen, die jetzt gelten ($w). Gebraucht nur ohne Merker (er liegt
 * im Datenordner und faellt beim Update weg).
 */
function rk_haus_altthemen(array $w)
{
    $kopf = 'haus/raumklima/raum/<name>/';
    $felder = array();
    foreach (array_keys(rk_haus_anbieter_vertrag()) as $t) {
        if (strpos($t, $kopf) === 0) { $felder[] = substr($t, strlen($kopf)); }
    }
    $aus = array();
    foreach (rk_raeume() as $r) {
        $a = rk_haus_name_alt($r['name']);
        if ($a === '' || $a === rk_haus_name($r['name'])) { continue; }
        foreach ($felder as $f) {
            $t = 'haus/raumklima/raum/' . $a . '/' . $f;
            if (!isset($w[$t]) && !in_array($t, $aus, true)) { $aus[] = $t; }
        }
    }
    return $aus;
}

/**
 * Der Themenvertrag des Anbieters haus/raumklima - EINE Liste fuer Senden, Reiter MQTT und README: Thema =>
 * array(Sprachschluessel, retained). <name> ist der Raumname nach der Namensregel (rk_haus_name()).
 */
function rk_haus_anbieter_vertrag()
{
    return array(
        'haus/raumklima/raum/<name>/lueften'  => array('MQTT.HV_LUEFTEN', 1),
        'haus/raumklima/raum/<name>/schimmel' => array('MQTT.HV_SCHIMMEL', 1),
        'haus/raumklima/raum/<name>/ampel'    => array('MQTT.HV_AMPEL', 1),
        'haus/raumklima/raum/<name>/taupunkt' => array('MQTT.HV_TAUPUNKT', 1),
        'haus/raumklima/raum/<name>/absolut'  => array('MQTT.HV_ABSOLUT', 1),
        'haus/raumklima/raum/<name>/grund'    => array('MQTT.HV_GRUND', 1),
        'haus/raumklima/raeume'               => array('MQTT.HV_RAEUME', 1),
        'haus/raumklima/lueften_anzahl'       => array('MQTT.HV_LUEFTEN_ANZAHL', 1),
        'haus/raumklima/schimmel_anzahl'      => array('MQTT.HV_SCHIMMEL_ANZAHL', 1),
        'haus/raumklima/kuehlfrei'            => array('MQTT.HV_KUEHLFREI', 1),
        'haus/raumklima/takt'                 => array('MQTT.HV_TAKT', 1),
        'haus/raumklima/anbieter'             => array('MQTT.HV_ANBIETER', 1),
        'haus/raumklima/zeit'                 => array('MQTT.HV_ZEIT', 1),
        'haus/raumklima/zaehler'              => array('MQTT.HV_ZAEHLER', 0),
    );
}

/**
 * Die Werte des Anbieters fuer DIESEN Stand: array(Thema => Text, retained, in Sendereihenfolge - zeit zuletzt;
 * Liste der Raumnamen, die nicht hinausgehen). Zwei Raeume mit demselben <name> gehen beide nicht hinaus (melden,
 * nicht waehlen, wie Fensterbilanz). Ohne Aussage: lueften, schimmel, ampel -1, taupunkt -999, absolut -1, grund '-'.
 * kuehlfrei: 1, wenn alle Raeume mit Aussage die Kuehlung freigeben, 0, wenn einer sperrt, -1 ohne Aussage.
 */
function rk_haus_anbieter_werte(array $stand)
{
    $cfg = rk_config();
    $quelle = array();
    $doppelt = array();
    foreach (rk_raeume() as $nr => $r) {
        $n = rk_haus_name($r['name']);
        if ($n === '') { $doppelt[(string) $r['name']] = true; continue; }
        if (isset($quelle[$n])) { $doppelt[$n] = true; continue; }
        $quelle[$n] = $nr;
    }
    foreach (array_keys($doppelt) as $d) { unset($quelle[$d]); }
    ksort($quelle);
    $raeume = (isset($stand['raeume']) && is_array($stand['raeume'])) ? $stand['raeume'] : array();
    $w = array();
    $kf = array();
    foreach ($quelle as $n => $nr) {
        $e = (isset($raeume[$nr]) && is_array($raeume[$nr])) ? $raeume[$nr] : array();
        $ok = !empty($e['ok']);
        $b = 'haus/raumklima/raum/' . $n . '/';
        $w[$b . 'lueften'] = $ok ? (!empty($e['lueften']) ? '1' : '0') : '-1';
        $w[$b . 'schimmel'] = (isset($e['schimmel']) && is_numeric($e['schimmel']) && (int) $e['schimmel'] >= 0)
            ? (string) (int) $e['schimmel'] : '-1';
        $w[$b . 'ampel'] = (isset($e['ampel']) && is_numeric($e['ampel']) && (int) $e['ampel'] >= 0)
            ? (string) (int) $e['ampel'] : '-1';
        $w[$b . 'taupunkt'] = ($ok && isset($e['taupunkt']) && is_numeric($e['taupunkt']))
            ? number_format(round((float) $e['taupunkt'], 1), 1, '.', '') : '-999';
        $w[$b . 'absolut'] = ($ok && isset($e['absolut']) && is_numeric($e['absolut']))
            ? number_format(round((float) $e['absolut'], 1), 1, '.', '') : '-1';
        $w[$b . 'grund'] = (isset($e['grund']) && is_string($e['grund']) && preg_match('/^[a-z0-9_]{1,40}$/', $e['grund']))
            ? $e['grund'] : '-';
        if (isset($e['kuehlfrei']) && is_numeric($e['kuehlfrei']) && (int) $e['kuehlfrei'] >= 0) { $kf[] = (int) $e['kuehlfrei']; }
    }
    $w['haus/raumklima/raeume'] = $quelle ? implode(',', array_keys($quelle)) : '-';
    $w['haus/raumklima/lueften_anzahl'] = (string) (isset($stand['lueften_n']) ? (int) $stand['lueften_n'] : 0);
    $w['haus/raumklima/schimmel_anzahl'] = (string) (isset($stand['schimmel_n']) ? (int) $stand['schimmel_n'] : 0);
    $w['haus/raumklima/kuehlfrei'] = !$kf ? '-1' : (in_array(0, $kf, true) ? '0' : '1');
    $w['haus/raumklima/takt'] = (string) (int) $cfg['takt'];
    $w['haus/raumklima/anbieter'] = 'raumklima';
    $w['haus/raumklima/zeit'] = (string) (isset($stand['lauf_ts']) ? (int) $stand['lauf_ts'] : 0);
    return array($w, array_keys($doppelt));
}

/** Der Merker des Anbieters (Datenordner, 0600): zuletzt gesendete Werte, Vollversand, Zaehler, Lage. */
function rk_haus_anbieter_datei()
{
    return rk_paths()['datadir'] . '/haus_anbieter.json';
}

/**
 * Die eigenen retained Themen abraeumen: leere retained Nutzlast ueber die Haus-Sitzung, danach Ruecklesen ueber
 * rk_mqtt_behalten_liste(), hoechstens $runden Runden. Nur die uebergebenen (eigenen) Themen, nie haus/#.
 * Rueckgabe nichts | geleert | rest | nicht_nachgelesen | kein_broker.
 */
function rk_haus_abraeumen(array $themen, $runden = 3)
{
    $themen = array_values(array_unique(array_map('strval', $themen)));
    if (!$themen) { return 'nichts'; }
    $f = rk_mqtt_behalten_liste($themen);
    if ($f['lage'] === 'ok' && !$f['belegt']) { return 'nichts'; }
    $offen = ($f['lage'] === 'ok') ? array_keys($f['belegt']) : $themen;
    for ($r = 1; $r <= max(1, (int) $runden); $r++) {
        $leer = array();
        foreach ($offen as $t) { $leer[$t] = array('', true); }
        $e = rk_haus_sitzung($leer, array(), array(), 0);
        if ($e['lage'] !== 'ok') { return 'kein_broker'; }
        $f = rk_mqtt_behalten_liste($offen);
        if ($f['lage'] !== 'ok') { return 'nicht_nachgelesen'; }
        if (!$f['belegt']) { return 'geleert'; }
        $offen = array_keys($f['belegt']);
    }
    return 'rest';
}

/**
 * Der Anbieter haus/raumklima im Abruf (nach dem Rechnen). Nur mit haus_raumklima_ein UND mqtt_ein; sonst raeumt er
 * ab, was der Merker als gesendet kennt (mit Ruecklesen). Retained bei Aenderung gegen den Merker, voll nach dem
 * Einschalten, ohne Merker (nach einem Update) und alle 30 Minuten; haus/raumklima/zaehler 0...999 in jedem Lauf, nie
 * retained. Themen eines entfernten oder umbenannten Raums bekommen eine leere retained Nutzlast und werden
 * nachgelesen. Der Merker entsteht nur nach einer Sitzung mit Lage 'ok'. Rueckgabe: Lage.
 */
function rk_haus_anbieter(array $stand)
{
    $cfg = rk_config();
    $mf = rk_haus_anbieter_datei();
    list($m, $ml) = rk_json_lage($mf);
    $m = ($ml === 'ok' && is_array($m)) ? $m : array();
    $alt = (isset($m['werte']) && is_array($m['werte'])) ? $m['werte'] : array();
    if (empty($cfg['haus_raumklima_ein']) || empty($cfg['mqtt_ein'])) {
        if (!$alt) {
            if (is_file($mf)) { @unlink($mf); }
            return 'aus';
        }
        $erg = rk_haus_abraeumen(array_keys($alt));
        if ($erg === 'geleert' || $erg === 'nichts') {
            @unlink($mf);
            rk_log('Haus-Themen haus/raumklima: ausgeschaltet, ' . count($alt) . ' Themen am Broker abgeraeumt ('
                . $erg . ').');
        } else {
            rk_log_gebremst('haus_abraeumen', 'Haus-Themen haus/raumklima: Abraeumen nicht belegt (' . $erg
                . ') - der naechste Lauf versucht es erneut.', 3600);
        }
        return $erg;
    }
    list($w, $doppelt) = rk_haus_anbieter_werte($stand);
    $jetzt = time();
    $voll = !isset($m['voll']) || (int) $m['voll'] > $jetzt || $jetzt - (int) $m['voll'] >= 1800;
    $n = isset($m['zaehler']) ? (((int) $m['zaehler']) + 1) % 1000 : 0;
    $weg = array_values(array_diff(array_keys($alt), array_keys($w)));
    /* 22.11.2026 (gemeinsame Namensregel): ohne Merker einmal die Raumthemen unter dem Namen bis 0.11.40 leeren. */
    if (!isset($m['werte'])) {
        foreach (rk_haus_altthemen($w) as $t) { if (!in_array($t, $weg, true)) { $weg[] = $t; } }
    }
    $senden = array();
    foreach ($weg as $t) { $senden[$t] = array('', true); }
    foreach ($w as $t => $v) {
        if ($voll || !array_key_exists($t, $alt) || (string) $alt[$t] !== (string) $v) { $senden[$t] = array((string) $v, true); }
    }
    $senden['haus/raumklima/zaehler'] = array((string) $n, false);
    $erg = rk_haus_sitzung($senden, array(), array(), 0);
    if ($erg['lage'] === 'ok') {
        $neu = array('voll' => $voll ? $jetzt : (int) $m['voll'], 'zaehler' => $n, 'werte' => $w, 'zeit' => $jetzt,
                     'lage' => 'ok', 'gesendet' => (int) $erg['gesendet'], 'doppelt' => $doppelt);
        if ($weg) {
            /* Was nach dem Leeren noch dasteht, bleibt im Merker (Wert '') und wird im naechsten Lauf wieder geleert. */
            $f = rk_mqtt_behalten_liste($weg);
            $rest = ($f['lage'] === 'ok') ? array_keys($f['belegt']) : $weg;
            foreach ($rest as $t) { $neu['werte'][$t] = ''; }
            rk_log('Haus-Themen haus/raumklima: ' . count($weg) . ' Themen eines entfernten oder umbenannten Raums '
                . 'geleert' . ($rest ? ', ' . count($rest) . ' stehen noch da' : '') . '.');
        }
        if (!isset($m['werte'])) {
            rk_log('Haus-Themen haus/raumklima: ' . count($w) . ' Themen gesendet (Vollversand).');
        }
        if (!rk_json_schreiben($mf, $neu, 0600)) {
            rk_log_gebremst('haus_merker', 'Haus-Themen haus/raumklima: der Merker liess sich nicht schreiben; jeder Lauf '
                . 'sendet deshalb den vollen Satz.', 3600);
        }
    } else {
        $m['lage'] = $erg['lage'];
        $m['zeit_fehl'] = $jetzt;
        if ($m) { rk_json_schreiben($mf, $m, 0600); }
        rk_log_gebremst('haus_anbieter', 'Haus-Themen haus/raumklima: Sitzung am Broker gescheitert (' . $erg['lage']
            . ') - naechster Versuch im naechsten Lauf.', 3600);
    }
    return $erg['lage'];
}

/**
 * Fuer die Deinstallation (rk_mqtt_leeren()): alle Themen, die der Anbieter gesendet haben kann - der Merker und die
 * Themen des geltenden Stands (der Merker faellt bei einem Update weg) - abraeumen. Rueckgabe wie rk_haus_abraeumen().
 */
function rk_haus_anbieter_deinstallation()
{
    list($m, $ml) = rk_json_lage(rk_haus_anbieter_datei());
    $themen = ($ml === 'ok' && isset($m['werte']) && is_array($m['werte'])) ? array_keys($m['werte']) : array();
    list($w, ) = rk_haus_anbieter_werte(rk_stand());
    $themen = array_merge($themen, array_keys($w));
    return rk_haus_abraeumen($themen);
}

/** Der Hinweis zur Sonnenlast eines Raums (Stand mit sonne_w), roh - maskiert wird bei der Ausgabe; '' ohne Werte. */
function rk_haus_sonne_text(array $e)
{
    if (!isset($e['sonne_w']) || $e['sonne_w'] === null) { return ''; }
    $w30 = (isset($e['sonne_w30']) && (int) $e['sonne_w30'] >= 0)
        ? sprintf(rk_t('TAB.SONNE_IN30'), (int) $e['sonne_w30']) : rk_t('TAB.SONNE_OHNE30');
    return sprintf(rk_t('TAB.SONNE_HINWEIS'), (int) $e['sonne_w'], $w30);
}

/** Lage eines Haus-Werts als kurzer Text (Reiter Test). */
function rk_haus_lage_text($lage)
{
    $t = rk_t('PRUEFTEXT.HL_' . strtoupper((string) $lage));
    return $t === 'PRUEFTEXT.HL_' . strtoupper((string) $lage) ? (string) $lage : $t;
}

/* ==================================================================
 * Reiter Test: die Haus-Themen (0.11.40). Je eine Zeile mit der WIRKUNG: gelesen wird die Ablage der letzten
 * Lesesitzung des Abrufs (rk_haus_lesen()) bzw. - beim Anbieter - der Broker selbst. Rueckgabe array(ok, Text) mit
 * ok 1 Haken (frisch), 0 Kreuz (schweigt, nie, alt, nicht pruefbar), 2 Strich (aus).
 * ================================================================== */

/** Raumwerte aus haus/klima: je Raum mit der Quellenart "haus/klima" die Lage. */
function rk_pruefe_haus_klima()
{
    $raeume = array();
    foreach (rk_raeume() as $r) {
        if ($r['quelle_art'] === 'haus' && $r['haus_name'] !== '') { $raeume[] = $r; }
    }
    if (!$raeume) { return array(2, rk_t('PRUEFTEXT.HK_AUS')); }
    $c = rk_haus_quellen();
    if (!isset($c['sitzung'])) { return array(0, rk_t('PRUEFTEXT.HK_NIE')); }
    $jetzt = time();
    $teile = array();
    $alle = true;
    foreach ($raeume as $r) {
        $hw = rk_haus_wert($c, 'klima', $r['haus_name'], $jetzt);
        if ($hw['lage'] !== 'frisch') { $alle = false; }
        $teile[] = sprintf(rk_t('PRUEFTEXT.HK_RAUM'), (string) $r['name'], (string) $r['haus_name'], rk_haus_lage_text($hw['lage']),
                           $hw['anbieter'] !== '' ? $hw['anbieter'] : '-');
    }
    $text = sprintf(rk_t('PRUEFTEXT.HK_LISTE'), max(0, $jetzt - (int) $c['sitzung']['zeit']), implode('; ', $teile));
    if (!empty($c['sitzung']['weggelassen'])) {
        $text .= ' ' . sprintf(rk_t('PRUEFTEXT.HK_WEG'), implode(', ', array_slice((array) $c['sitzung']['weggelassen'], 0, 6)));
    }
    return array($alle ? 1 : 0, $text);
}

/** Aussenwerte aus haus/wetter. */
function rk_pruefe_haus_wetter()
{
    $cfg = rk_config();
    if ($cfg['aussen_art'] !== 'haus') { return array(2, rk_t('PRUEFTEXT.HW_AUS')); }
    /* 0.11.44: ein ungueltiger gespeicherter Name wird nicht gelesen - das sagt die Zeile, statt "nie gesehen". */
    if (rk_aussen_haus_name($cfg) !== (string) $cfg['aussen_haus_name']) {
        return array(0, sprintf(rk_t('PRUEFTEXT.HW_UNGUELTIG'), (string) $cfg['aussen_haus_name']));
    }
    $c = rk_haus_quellen();
    if (!isset($c['sitzung'])) { return array(0, rk_t('PRUEFTEXT.HK_NIE')); }
    $hw = rk_haus_wert($c, 'wetter', (string) $cfg['aussen_haus_name'], time());
    if ($hw['lage'] === 'frisch') {
        return array(1, sprintf(rk_t('PRUEFTEXT.HW_FRISCH'), (string) $cfg['aussen_haus_name'], $hw['anbieter'],
            $hw['t'] !== null ? number_format((float) $hw['t'], 1, rk_sprache() === 'de' ? ',' : '.', '') : '-',
            $hw['rf'] !== null ? (string) round((float) $hw['rf']) : '-'));
    }
    return array(0, sprintf(rk_t('PRUEFTEXT.HW_NICHT'), (string) $cfg['aussen_haus_name'], rk_haus_lage_text($hw['lage'])));
}

/** Sonne der Fensterbilanz (haus/sonne): ts und die Raumwerte. */
function rk_pruefe_haus_sonne()
{
    $cfg = rk_config();
    if (empty($cfg['sonne_ein'])) { return array(2, rk_t('PRUEFTEXT.HS_AUS')); }
    $raeume = array();
    foreach (rk_raeume() as $r) {
        if ($r['sonne_raum'] !== '') { $raeume[] = $r; }
    }
    if (!$raeume) { return array(0, rk_t('PRUEFTEXT.HS_KEIN_RAUM')); }
    $c = rk_haus_quellen();
    if (!isset($c['sonne']) || !is_array($c['sonne'])) { return array(0, rk_t('PRUEFTEXT.HS_NIE')); }
    $jetzt = time();
    $teile = array();
    $alle = true;
    foreach ($raeume as $r) {
        $so = rk_haus_sonne($c, $r['sonne_raum'], $jetzt);
        if ($so['lage'] !== 'frisch') { $alle = false; }
        $teile[] = sprintf(rk_t('PRUEFTEXT.HS_RAUM'), (string) $r['name'], (string) $r['sonne_raum'],
                           $so['lage'] === 'frisch' ? sprintf(rk_t('PRUEFTEXT.HS_WATT'), (int) $so['watt_rein']) : rk_haus_lage_text($so['lage']));
    }
    return array($alle ? 1 : 0, sprintf(rk_t('PRUEFTEXT.HS_LISTE'), max(0, $jetzt - (int) $c['sonne']['ts']), implode('; ', $teile)));
}

/** Anbieter haus/raumklima: am Broker nachgelesen (zeit und anbieter, retained). */
function rk_pruefe_haus_anbieter()
{
    $cfg = rk_config();
    list($m, $ml) = rk_json_lage(rk_haus_anbieter_datei());
    if (empty($cfg['haus_raumklima_ein'])) {
        $n = ($ml === 'ok' && isset($m['werte']) && is_array($m['werte'])) ? count($m['werte']) : 0;
        return array(2, $n > 0 ? sprintf(rk_t('PRUEFTEXT.HA_AUS_REST'), $n) : rk_t('PRUEFTEXT.HA_AUS'));
    }
    if (empty($cfg['mqtt_ein'])) { return array(0, rk_t('PRUEFTEXT.HA_OHNE_MQTT')); }
    $f = rk_mqtt_behalten_liste(array('haus/raumklima/zeit', 'haus/raumklima/anbieter'));
    if ($f['lage'] !== 'ok') { return array(0, rk_t('PRUEFTEXT.HA_UNBEKANNT')); }
    $z = isset($f['werte']['haus/raumklima/zeit']) && is_numeric($f['werte']['haus/raumklima/zeit'])
        ? (int) $f['werte']['haus/raumklima/zeit'] : 0;
    if ($z <= 0) { return array(0, rk_t('PRUEFTEXT.HA_NIE')); }
    $alter = time() - $z;
    if ($alter < -60 || $alter > 2 * (int) $cfg['takt'] + 60) {
        return array(0, sprintf(rk_t('PRUEFTEXT.HA_ALT'), rk_dauer_text(max(0, $alter))));
    }
    $text = sprintf(rk_t('PRUEFTEXT.HA_FRISCH'), max(0, $alter),
        ($ml === 'ok' && isset($m['werte']['haus/raumklima/raeume'])) ? (string) $m['werte']['haus/raumklima/raeume'] : '-');
    if ($ml === 'ok' && !empty($m['doppelt'])) {
        $text .= ' ' . sprintf(rk_t('PRUEFTEXT.HA_DOPPELT'), implode(', ', (array) $m['doppelt']));
    }
    return array(1, $text);
}

/* ==================================================================
 * Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.11.15)
 * ==================================================================
 *
 * Raumklima spricht selbst ueber die gemeinsame Sprachausgabe
 * (sprachausgabe.php neben dieser Datei). Ab Werk ist die Ausgabe aus.
 *
 * Zwei Anlaesse je Raum, je mit eigenem Haken: "Lueften empfohlen" (lueften
 * geht von 0 auf 1) und "Schimmelgefahr" (schimmel geht auf 1). Gesprochen
 * wird beim EINTRITT, nicht in jedem Lauf: eine anhaltende Empfehlung sagt
 * sich einmal an; erst wenn sie endet und wieder eintritt, kommt die naechste.
 * Ein Raum ohne Aussage (stummer Fuehler, SCHIMMEL -1) aendert den gemerkten
 * Zustand nicht - ein Funkaussetzer loest keine zweite Ansage aus.
 *
 * Erkannt wird im Cron-Lauf (bin/raumklima_abruf.php), nach rk_abrufen() -
 * gegen den gemerkten Zustand in data/plugins/<ordner>/ansage_zustand.json,
 * nicht gegen das vorige Abbild. So zaehlt auch ein Eintritt, den ein Knopf
 * der Oberflaeche oder ?aktion=abrufen berechnet hat, und keiner zweimal.
 * Die Oberflaeche und der Endpunkt sprechen nie.
 *
 * Bestehende Meldewege (MQTT, Endpunkt, Vorlage) bleiben unberuehrt.
 */

/** Erlaubte Ausgabearten: alle des Moduls ausser 'audioserver' (kein Antwortweg zu Loxone).
 *  Seit 0.11.22 (Nachtwelle N9, Modul 1.2.0, Pflegewelle 22) dazu Sonos4Lox und - nur ab Modul 1.1.4, damit
 *  eine zuerst geladene aeltere Abschrift nichts anbietet, was sie nicht kann - SonoX (ungemessen, kein Sonos im
 *  Haus; das Modul prueft Installation und Zone bzw. Raum). Weitere Ausgabeziele (Tabelle, 'ziele') seit 0.11.22
 *  mit Stamm 1.2.1 - rk_mit_zielen() unten; ohne Tabelle wie 1.1.4. */
function rk_ansage_modi()
{
    $m = array('aus', 'musicserver', 'ms4h', 'custom', 'alexang', 'cc4lox', 'sonos4lox');
    if (defined('ANSAGE_FASSUNG') && version_compare(ANSAGE_FASSUNG, '1.1.4', '>=')) {
        $m[] = 'sonox';
    }
    return $m;
}

/** Optionen fuer Formular-Baustein und Formular-Lesen. */
function rk_ansage_opt()
{
    return array('modi' => rk_ansage_modi());
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function rk_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (0.11.22), X-2: die Felder der Tabelle als name[N] (N = 2..6) - nur, wenn die Linie die Tabelle
 *  anbietet. rk_eingabe_felder('einst') nimmt sie auf; rk_post_wert() liest name[N] schon (wie die Raumspalten), und die
 *  Markierung trifft name[N] direkt. */
function rk_ziele_x2_felder()
{
    $aus = array();
    if (!rk_mit_zielen()) { return $aus; }
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        for ($i = 2; $i <= 6; $i++) { $aus[] = $n . '[' . $i . ']'; }
    }
    return $aus;
}

/** Welle Mehrfach-Ziele (0.11.22), X-2: aus den zurueckgereisten Eingaben (Schluessel name[N]) wieder das POST der Tabelle
 *  (ziele_post); null, wenn die Tabelle nicht darin steht (die gespeicherten Ziele bleiben sichtbar). */
function rk_ziele_x2_post(array $werte)
{
    $p = array();
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        for ($i = 2; $i <= 6; $i++) {
            $k = $n . '[' . $i . ']';
            if (isset($werte[$k]) && is_string($werte[$k])) { $p[$n][$i] = $werte[$k]; }
        }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Die Ansageanlaesse: Kennung => Haken in der Konfiguration. */
function rk_ansage_anlaesse()
{
    return array('lueften' => 'ansage_lueften', 'schimmel' => 'ansage_schimmel');
}

/** Der Block tts, vervollstaendigt (ab Werk 'aus'). */
/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.11.23, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('RK_ANSAGE_HOECHSTALTER')) { define('RK_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function rk_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    /* Bis 0.11.22 hatte die Linie eine eigene Ruhezeit (HH:MM oder leer): gesetzte Werte gelten weiter, bis der Block gespeichert wird. Leer war nie gesetzt: Vorgabe. */
    if (!empty($cfg['ansage_ruhe_von']) && !empty($cfg['ansage_ruhe_bis'])) {
        $r['von'] = (string) $cfg['ansage_ruhe_von'];
        $r['bis'] = (string) $cfg['ansage_ruhe_bis'];
    }
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function rk_ansage_warte($fn)
{
    $d = rk_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function rk_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    rk_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; rk_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function rk_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    list($neu, $her2, $g) = ansage_token_abgleich(rk_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), rk_ansage_k());
    if (!$g) { return false; }
    /* 0.11.40 (A10): unter der Konfigurationssperre neu lesen und neu abgleichen - sonst schriebe der Takt einen
     * Block tts zurueck, der vor einer gleichzeitig gespeicherten Aenderung gelesen wurde. */
    $sp = rk_config_sperre();
    $cfg = rk_config();
    list($neu, $her2, $g) = ansage_token_abgleich(rk_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), rk_ansage_k());
    $ok = false;
    if ($g) {
        $cfg['tts'] = $neu;
        $cfg['ansage_token_herkunft'] = $her2;
        $ok = rk_config_speichern($cfg);
    }
    rk_config_freigeben($sp);
    if (!$ok) { return false; }
    rk_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function rk_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(rk_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), rk_ansage_k()), rk_ansage_regeln($cfg), rk_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function rk_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $t = rk_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(rk_ansage_vor_ort($cfg), rk_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function rk_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $k = rk_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(rk_tts($cfg), rk_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function rk_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function rk_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = rk_config();
    $k = rk_ansage_k();
    $t = $tts === null ? rk_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, rk_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function rk_ansage_senden($jetzt = null, $noch = 20)
{
    $d = rk_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = rk_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= RK_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = rk_config();
        rk_ansage_token_pflegen($conf);
        $conf = rk_config();
        rk_meld_senden($frisch, $conf);     // 0.11.45: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = rk_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, rk_tts($conf), rk_ansage_regeln($conf), rk_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { rk_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            rk_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && rk_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { rk_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

function rk_tts($c = null)
{
    if ($c === null) { $c = rk_config(); }
    list($t) = ansage_unbekannte_verwerfen(isset($c['tts']) && is_array($c['tts']) ? $c['tts'] : array());
    return ansage_block_oder_aus($t, rk_ansage_modi());
}

/** Ist die Sprachausgabe eingeschaltet? */
function rk_ansage_an()
{
    $t = rk_tts();
    return is_string($t['mode']) && $t['mode'] !== 'aus' && in_array($t['mode'], rk_ansage_modi(), true);
}

/** Der Kontext des Moduls: Webport, Kopfzeile, Ordner fuer <art>_letzte.json, Texte aus der Sprachdatei. */
function rk_ansage_k()
{
    $p = rk_paths();
    return array(
        'werk' => ansage_werk_modus(),
        'port'   => ansage_webport(($p['home'] !== '' ? $p['home'] : dirname(dirname(__DIR__)))
                                   . '/config/system/general.json'),
        'kopf'   => array('User-Agent: LoxBerry Raumklima'),
        'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : '',
        't'      => function ($s) { return rk_t($s); },
        /* K_TTS_EINTRAG und K_KEIN_FELD: die Saetze bringt das Modul seit 1.1.2 selbst mit (wortgleich
         * mit den bisherigen EINST.SICH_TTS_EINTRAG/SICH_TTS_KEIN_FELD); die Umlenkungen sind seit
         * 0.11.17 gestrichen (X-10). Ab Werk an: 'werk' = ansage_werk_modus() (0.11.23). */
    );
}

/**
 * Zustand eines Anlasses in einem Raum: 1 an, 0 aus, null "keine Aussage" -
 * dann bleibt der gemerkte Zustand stehen.
 */
function rk_ansage_zustand_raum($anlass, $e)
{
    if (!is_array($e)) { return null; }
    if ($anlass === 'lueften') {
        /* Ohne Messwert traegt nur der Nachlauf die Empfehlung - das ist keine
         * neue Aussage, also auch kein Eintritt und kein Ende. */
        if (empty($e['ok'])) { return null; }
        return !empty($e['lueften']) ? 1 : 0;
    }
    if ($anlass === 'schimmel') {
        /* === 1, nicht "wahr": -1 heisst "keine Aussage moeglich". */
        if (!isset($e['schimmel']) || !is_numeric($e['schimmel']) || (int) $e['schimmel'] < 0) { return null; }
        return (int) $e['schimmel'] === 1 ? 1 : 0;
    }
    return null;
}

/**
 * Taugt die Ruhezeit der Ansagen? '' = ja (beide leer oder beide HH:MM und
 * verschieden), sonst der Fehlerschluessel. Eine einzelne Uhrzeit wird
 * beanstandet, nicht still als "keine Ruhezeit" gelesen (Nr. 19).
 */
function rk_ansage_ruhe_grund($von, $bis)
{
    $von = is_string($von) ? trim($von) : '';
    $bis = is_string($bis) ? trim($bis) : '';
    if ($von === '' && $bis === '') { return ''; }
    if ($von === '' || $bis === '' || $von === $bis) { return 'FEHLER.ANSAGE_RUHE'; }
    return '';
}

/**
 * Der Satz nennt den Raum IMMER (0.11.40, B1): ein Raum "im Raum <Name>", mehrere "in den Raeumen <A>, <B> und <C>".
 * Bis 0.11.39 nannte er den Raum nur, wenn mehr als ein Raum eingerichtet war; mit einem einzigen Raum - am Geraet
 * gemessen 21.11.2026: eine Wetterstation als einziger Raum - klang "Raumklima: Lueften wird empfohlen." aus jedem
 * Lautsprecher, und wer im Bad oder in der Kueche stand, bezog es auf diesen Raum.
 */
function rk_ansage_satz($anlass, array $namen)
{
    $s = 'EINST.SAG_' . strtoupper($anlass);
    $namen = array_values(array_map('strval', $namen));
    if (count($namen) <= 1) {
        return sprintf(rk_t($s . '_EINER'), $namen ? $namen[0] : '');
    }
    $letzter = array_pop($namen);
    return sprintf(rk_t($s . '_RAEUME'), implode(', ', $namen) . ' ' . rk_t('EINST.SAG_UND') . ' ' . $letzter);
}

/** 0.11.40 (B2): unter dieser Temperatur der letzten Messung gilt ein Raum als unbeheizt (Hinweis, keine Sperre). */
if (!defined('RK_UNBEHEIZT_T')) { define('RK_UNBEHEIZT_T', 15.0); }

/**
 * 0.11.40 (B2, am Geraet gemessen 21.11.2026): Welche eingerichteten Raeume wirken unbeheizt? Die Ansagen klingen an
 * allen Ausgabezielen des Hauses, nicht im Raum; ist ein "Raum" in Wahrheit ein Fuehler draussen, im Keller oder in
 * einer Wetterstation, sagt das Plugin auch fuer ihn "Lueften" an. Das wird GEMELDET (Einstellungen und Reiter Test),
 * nicht abgeschaltet: geaendert wird nichts. Rueckgabe: Liste array(Name, Temperatur in Grad Celsius) der Raeume,
 * deren letzte gelungene Messung unter RK_UNBEHEIZT_T lag; ohne Messung kein Eintrag.
 */
function rk_ansage_unbeheizt($stand = null)
{
    if ($stand === null) { $stand = rk_stand(); }
    $werte = (is_array($stand) && isset($stand['raeume']) && is_array($stand['raeume'])) ? $stand['raeume'] : array();
    $aus = array();
    foreach (rk_raeume() as $nr => $r) {
        if (empty($r['ansage'])) { continue; }     // 0.11.40 (R1): Raum ohne Ansage - der Hinweis entfaellt
        $e = (isset($werte[$nr]) && is_array($werte[$nr])) ? $werte[$nr] : null;
        if (!$e || empty($e['ok']) || !isset($e['t']) || !is_numeric($e['t'])) { continue; }
        if ((float) $e['t'] < RK_UNBEHEIZT_T) { $aus[] = array((string) $r['name'], (float) $e['t']); }
    }
    return $aus;
}

/** Die Liste aus rk_ansage_unbeheizt() als Text: „Name“ (9,4 °C), ... - roh, maskiert wird bei der Ausgabe. */
function rk_ansage_unbeheizt_text(array $liste)
{
    $t = array();
    foreach ($liste as $x) {
        $t[] = '„' . $x[0] . '“ (' . number_format((float) $x[1], 1, rk_sprache() === 'de' ? ',' : '.', '') . ' °C)';
    }
    return implode(', ', $t);
}

/** Der Schluessel einer Lage, deren Merker noch keinen traegt: alle Raeume, die zur selben Zeit angesagt wurden. */
function rk_ansage_schluessel($anlass, array $raeume, array $v)
{
    $t = isset($v['gesprochen']) ? $v['gesprochen'] : 0;
    return $anlass . '|' . implode(',', array_keys(array_filter($raeume, function ($x) use ($t) { return isset($x['gesprochen']) && $x['gesprochen'] === $t; })));
}

/** Woran ein Raum wiedererkannt wird, wenn er auf einen anderen Platz kommt: seine Messwertquelle. */
function rk_ansage_quelle(array $r)
{
    $haus = isset($r['quelle_art']) && $r['quelle_art'] === 'haus';
    return substr(md5(implode('|', $haus ? array('haus', $r['haus_name']) : array($r['quelle'], $r['pfad_t'], $r['pfad_rf']))), 0, 8);
}

/**
 * Die Ansagen dieses Laufs - aus dem Cron-Skript, nach rk_abrufen().
 *
 * Wiederholsperre je Anlass und Raum: gemerkt werden Zustand, Beginn,
 * Zeitpunkt der letzten Ansage, die Quelle des Raums und der Schluessel, unter dem sie gelegt wurde
 * (ansage_zustand.json, 0600, ohne Text und ohne Namen).
 * Mehrere Raeume mit demselben Eintritt kommen in EINEN Satz.
 * Ist die Ausgabe aus, wird nichts gemerkt (und ein alter Zustand entfernt):
 * wer sie einschaltet, hoert einen anhaltenden Zustand einmal. Dasselbe gilt
 * je Anlass fuer seinen Haken. Ins Protokoll kommt nur die Kurzform des
 * Ergebnisses (ansage_kurz()) mit den Raumnummern - nie der Text.
 * Rueckgabe: Zahl der gesendeten Ansagen.
 */
function rk_ansage_lauf($stand)
{
    $p = rk_paths();
    if ($p['home'] === '') { return 0; }
    $datei = $p['datadir'] . '/ansage_zustand.json';
    if (!rk_ansage_an() && !rk_meld_aktiv()) {     // 0.11.45: auch fuer die Meldung an SignalBot
        meld_merker_schreiben($datei, '');
        return 0;
    }
    if (!is_dir($p['datadir'])) { return 0; }
    /* Zwei gleichzeitige Laeufe duerfen nicht beide denselben Eintritt sehen. */
    $sperre = @fopen(meld_ort($p['datadir'] . '/.ansage.lock'), 'c');
    if ($sperre === false) { return 0; }
    if (!flock($sperre, LOCK_EX | LOCK_NB)) { fclose($sperre); return 0; }
    $cfg = rk_config();
    $gemerkt = meld_merker_lesen($datei);
    $alt = json_decode($gemerkt, true);
    $raeume = rk_raeume();
    $werte = (is_array($stand) && isset($stand['raeume']) && is_array($stand['raeume'])) ? $stand['raeume'] : array();
    $jetzt = time();
    $neu = array();
    $lagen = array();     // Schluessel => array(Anlass, 2 tritt ein | 1 haelt an | null ohne Aussage, Raumnamen)
    foreach (rk_ansage_anlaesse() as $anlass => $haken) {
        $will = rk_meld_will($anlass, $cfg);     // 0.11.45: Ansage oder Meldung an SignalBot (der Raum-Haken gilt fuer beide)
        if (!$will && empty($alt[$anlass])) { continue; }
        $neu[$anlass] = array();
        $namen = array();
        $nummern = array();
        foreach ($raeume as $nr => $r) {
            /* 0.11.40 (R1): ein Raum ohne Haken "Ansage fuer diesen Raum" wird nicht genannt und nicht gemerkt - wer
             * den Haken setzt, hoert einen anhaltenden Zustand einmal (wie beim Einschalten der Ausgabe). */
            if (empty($r['ansage'])) { continue; }
            $v = (isset($alt[$anlass][$nr]) && is_array($alt[$anlass][$nr])) ? $alt[$anlass][$nr] : array();
            $q = rk_ansage_quelle($r);
            if (!$v || (isset($v['q']) && $v['q'] !== $q)) {     // hier steht jetzt ein anderer Raum; was gemeldet ist, geht mit der Quelle an den neuen Platz
                $v = array();
                foreach (isset($alt[$anlass]) ? (array) $alt[$anlass] : array() as $x) { if (isset($x['q']) && $x['q'] === $q) { $v = $x; } }
            }
            $war = !empty($v['an']);
            if ($war && !isset($v['k'])) { $v['k'] = rk_ansage_schluessel($anlass, $alt[$anlass], $v); }
            /* Schon angesagt, aber gerade hoert niemand (Tablet zu): bleibt gemerkt, sonst spraeche dieselbe Lage beim naechsten Oeffnen neu. */
            if (!$will && !($war && rk_ansage_anlass_sprache($anlass, $cfg) && ansage_gesprochen($v['k'], isset($v['seit']) ? $v['seit'] : 0, rk_tts($cfg), rk_ansage_k()))) { continue; }
            $e = array('an' => $war ? 1 : 0,
                       'seit' => isset($v['seit']) ? (int) $v['seit'] : 0,
                       'gesprochen' => isset($v['gesprochen']) ? (int) $v['gesprochen'] : 0);
            $z = rk_ansage_zustand_raum($anlass, isset($werte[$nr]) ? $werte[$nr] : null);
            $e['q'] = $q;
            if ($z === 1 && !$war) {
                $e = array('an' => 1, 'seit' => $jetzt, 'gesprochen' => $jetzt, 'q' => $q);
                $namen[] = (string) $r['name'];
                $nummern[] = (int) $nr;
            } elseif ($z === 0 && $war) {
                $e['an'] = 0;
                $e['seit'] = $jetzt;
            } elseif ($war) {
                $k = $e['k'] = (string) $v['k'];
                if (!isset($lagen[$k])) { $lagen[$k] = array($anlass, null, array()); }
                if ($z === 1) { $lagen[$k][1] = 1; $lagen[$k][2][] = (string) $r['name']; }
            }
            $neu[$anlass][(string) $nr] = $e;
        }
        if (!$neu[$anlass]) { unset($neu[$anlass]); }
        if ($namen) {
            $k = $anlass . '|' . implode(',', $nummern);
            while (isset($lagen[$k])) { $k .= '+'; }     // gehoert noch einem Raum, der umgezogen ist
            foreach ($nummern as $nr) { $neu[$anlass][(string) $nr]['k'] = $k; }
            $lagen[$k] = array($anlass, 2, $namen);
        }
    }
    foreach (is_array($alt) ? $alt : array() as $anlass => $x) {
        foreach (is_array($x) ? $x : array() as $v) {
            if (!empty($v['an']) && isset($v['k']) && !isset($lagen[$v['k']])) { $lagen[$v['k']] = array($anlass, 0, array()); }
        }
    }
    $text = (string) json_encode($neu);
    if ($text !== $gemerkt && meld_merker_schreiben($datei, $text, 0600) === '') {
        rk_log_gebremst('ansage_zustand', 'Sprachausgabe: der Zustand liess sich nicht schreiben ('
            . basename($datei) . ') - ohne ihn wird nicht angesagt.', 3600);
        $lagen = array();
    }
    /* 0.11.23: Nachtruhe, Sperre und Schalter stehen im Stamm; was in die Nachtruhe faellt, wird nicht nachgeholt. Gesprochen wird in einem eigenen Vorgang. */
    rk_ansage_token_pflegen($cfg);
    $legen = array();
    foreach ($lagen as $k => $x) {
        if ($x[1] === null) { continue; }
        $weg = rk_meld_nachholen($k, $x[1], $jetzt);
        if ($x[1] !== 2 && $weg === '') { continue; }
        $legen[] = array('schluessel' => (string) $k, 'text' => rk_ansage_satz($x[0], $x[2])) + ($weg !== '' ? array('weg' => $weg) : array());
    }
    rk_ansage_legen($legen, $jetzt);
    flock($sperre, LOCK_UN);
    fclose($sperre);
    return count($legen);
}

/**
 * Die Zeile im Reiter Test. Rueckgabe array(ok, Text) mit ok 1 Haken, 0 Kreuz,
 * 2 Strich (aus oder Hinweis). Alexa-NG/Chromecast werden mit selftest=1
 * gefragt (spricht nicht), der Music Server nie.
 */
function rk_pruefe_ansage($offen = true)
{
    $k = rk_ansage_k();
    $k['e'] = function ($s) { return (string) $s; };   // die Tabelle maskiert selbst (rk_e)
    list($st, $text) = ansage_pruefzeile(rk_ansage_pruefblock(), (bool) $offen, $k);
    if (rk_ansage_an()) {
        $cfg = rk_config();
        $an = array();
        foreach (rk_ansage_anlaesse() as $anlass => $haken) {
            if (!empty($cfg[$haken])) { $an[] = rk_t('EINST.ANSAGE_' . strtoupper($anlass)); }
        }
        $text = rtrim($text);
        if ($text !== '' && substr($text, -1) !== '.') { $text .= '.'; }
        $text .= ' ' . ($an ? sprintf(rk_t('PRUEFTEXT.ANSAGE_ANLAESSE'), implode(', ', $an))
                            : rk_t('PRUEFTEXT.ANSAGE_KEIN_ANLASS'));
        /* 0.11.40 (B2): ein Raum, der unbeheizt wirkt, wird genannt - der Stand der Zeile bleibt. */
        $ub = $an ? rk_ansage_unbeheizt() : array();
        if ($ub) { $text .= ' ' . sprintf(rk_t('PRUEFTEXT.ANSAGE_UNBEHEIZT'), rk_ansage_unbeheizt_text($ub)); }
        /* 0.11.40 (R1): die Raeume ohne Haken "Ansage fuer diesen Raum" werden genannt. */
        $rk_oa = array();
        foreach (rk_raeume() as $rk_r1) { if (empty($rk_r1['ansage'])) { $rk_oa[] = (string) $rk_r1['name']; } }
        if ($rk_oa) { $text .= ' ' . sprintf(rk_t('PRUEFTEXT.ANSAGE_OHNE_RAEUME'), implode(', ', $rk_oa)); }
        if (!$an && $st === 1) { $st = -1; }
        /* 0.11.40 (fremder Pruefer A5): die Nachtruhe aus den Regeln "Wann gesprochen wird" (ansage_regeln, seit
         * 0.11.23) - dieselben, nach denen der Sender spricht. Bis 0.11.39 nannte die Zeile die alten Felder
         * ansage_ruhe_von/bis, die seit 0.11.23 nur noch gelten, solange ansage_regeln fehlt. */
        $rg = rk_ansage_regeln($cfg);
        $text .= ' ' . (!empty($rg['nachtruhe'])
            ? sprintf(rk_t('PRUEFTEXT.ANSAGE_RUHE'), $rg['von'], $rg['bis'])
            : rk_t('PRUEFTEXT.ANSAGE_OHNE_RUHE'));
    }
    return array($st === 1 ? 1 : ($st === 0 ? 0 : 2), $text);
}

/* ==================================================================
 * MQTT
 * ================================================================== */

/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt.
 */
/**
 * Eine Zeitspanne so, wie ein Mensch sie liest.
 *
 * "vor 1788652628 Sekunden" ist keine Auskunft, und "vor 5400 Sekunden"
 * auch nicht. Die Zahl bleibt in der Antwortzeile und ueber MQTT roh -
 * dort rechnet Loxone damit -, nur die Oberflaeche schreibt sie aus.
 * Gerundet wird nach unten, damit nie mehr behauptet wird, als vergangen
 * ist.
 */
function rk_dauer_text($sekunden)
{
    $s = (int) $sekunden;
    if ($s < 0)   { return rk_t('ALLG.NIE'); }
    if ($s < 5)   { return rk_t('DAUER.GERADE'); }
    if ($s < 90)  { return sprintf(rk_t('DAUER.SEKUNDEN'), $s); }
    if ($s < 5400) {
        $m = (int) floor($s / 60);
        return sprintf(rk_t($m === 1 ? 'DAUER.MINUTE' : 'DAUER.MINUTEN'), $m);
    }
    if ($s < 172800) {
        $h = (int) floor($s / 3600);
        return sprintf(rk_t($h === 1 ? 'DAUER.STUNDE' : 'DAUER.STUNDEN'), $h);
    }
    $t = (int) floor($s / 86400);
    return sprintf(rk_t($t === 1 ? 'DAUER.TAG' : 'DAUER.TAGE'), $t);
}

function rk_mqtt_wert_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t"), ' ', (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

function rk_mqtt_zustand()
{
    $p = rk_paths();
    /* fassung 0 heisst NICHT LESBAR und nicht "Fassung 1". Die Oberflaeche
     * behandelt beides verschieden: bei 0 stehen beide Saetze da, weil einen
     * davon zu behaupten fuer die Haelfte der Anlagen falsch waere. */
    $leer = array('gefunden' => 0, 'autostart' => 0, 'udpport' => 0,
                  'broker' => '', 'brokerport' => '', 'fassung' => 0);
    if ($p['home'] === '') { return $leer; }
    $gen = rk_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $leer; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) { return $m[$gross]; }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    return array(
        'gefunden'   => 1,
        'autostart'  => gesund_autostart($hol('Gatewayautostart', 'gatewayautostart')) ? 1 : 0,
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
    );
}

/**
 * Ueber den UDP-Eingang des Gateways veroeffentlichen. Bewusst nicht mit
 * einem eigenen MQTT-Client: so muss das Plugin keine Broker-Zugangsdaten
 * kennen. Datenstroeme statt socket_* - die Erweiterung 'sockets' ist nicht
 * garantiert geladen, und ein Aufruf ohne sie ist ein Fatal error.
 */
function rk_mqtt_senden($stand, $alt_stand = null, $voll_erzwingen = false)
{
    $cfg = rk_config();
    $praefix = trim((string) $cfg['mqtt_topic'], '/');
    rk_praefix_haus_melden($cfg);   // 0.11.45: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    $p = rk_paths();
    /* M5 (Durchgang 01.10.2026): die Abodatei folgt dem Praefix - in jedem
     * Lauf nachgesehen, geschrieben nur, wenn sie abweicht. */
    rk_abo_datei($praefix, true);
    /* M3/M4: Altwerte neben dem eigenen Versand (altes Praefix, MQTT aus). */
    rk_mqtt_nebenwege($cfg);
    if (empty($cfg['mqtt_ein'])) { return false; }
    $z = rk_mqtt_zustand();
    if (!$z['udpport']) {
        rk_log_gebremst('mqtt_kein_port',
            'MQTT: kein UDP-Eingangsport in der general.json - nichts gesendet.');
        return false;
    }
    if (!$z['autostart']) {
        rk_log_gebremst('mqtt_aus', 'MQTT: das Gateway steht nicht auf Autostart '
            . '(System, MQTT Gateway). Es wird gesendet, aber vermutlich hoert niemand zu.');
    }
    $paare = rk_mqtt_werte($stand);
    /* Die Altwerte: Themen, die bis 0.11.10 retained hinausgingen und jetzt
     * fluechtig gehen (rk_mqtt_altlast()). Welche noch stehen, sagt der Broker
     * (rk_mqtt_altlast_pruefen()); jedes davon bekommt eine leere
     * retain-Nutzlast UNMITTELBAR vor seinem gueltigen Wert, als Nachbarzeile
     * im selben Lauf - auch wenn der Wert sich nicht geaendert hat (M7). Eine
     * leere Nachricht ohne Wert dahinter kaeme am Miniserver als leerer Wert an
     * (Regeln/07). */
    $alt = array();
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') { continue; }
        if (rk_mqtt_altlast($k)) { $alt[] = (string) $k; }
    }
    $nr = 0; $txt = '';
    $s = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $nr, $txt, 2);
    if (!$s) {
        rk_log_gebremst('mqtt_socket', 'MQTT: UDP-Eingang nicht erreichbar: ' . trim($txt));
        return false;
    }
    $weg = array_flip(rk_mqtt_altlast_pruefen($praefix, $alt)['themen']);
    /* M2: ausgetragene Raumplaetze bekommen einmal "-" retained. */
    $striche = rk_mqtt_ausgetragen($praefix, $paare, $alt_stand);

    /* M7: Aenderungsversand. Der Merker haelt je Thema die zuletzt gesendete
     * Form (Befehlswort und Wert). Voll gesendet wird alle RK_MQTT_VOLLSATZ_S,
     * nach einem Update (purge_installation raeumt den Merker mit ab), nach
     * einem Praefixwechsel, nach dem Wiedereinschalten (rk_mqtt_nebenwege()
     * loescht ihn, solange MQTT aus ist) und auf Knopfdruck im Reiter Test.
     * Das Lebenszeichen und ok gehen in jedem Lauf (rk_mqtt_immer()). */
    $merk_pfad = $p['datadir'] . '/mqtt_gesendet.json';
    list($merk, $mlage) = rk_json_lage($merk_pfad);
    $jetzt = time();
    $voll_ts = ($mlage === 'ok' && isset($merk['voll_ts'])) ? (int) $merk['voll_ts'] : 0;
    $voll = $voll_erzwingen || $mlage !== 'ok'
        || !isset($merk['praefix']) || (string) $merk['praefix'] !== $praefix
        || !isset($merk['werte']) || !is_array($merk['werte'])
        || $voll_ts <= 0 || ($jetzt - $voll_ts) >= RK_MQTT_VOLLSATZ_S || ($jetzt - $voll_ts) < 0;
    $vorher = $voll ? array() : $merk['werte'];
    $neu = array();
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') { continue; }   // lieber nichts als eine erfundene 0
        $verb = rk_mqtt_behalten($k, $v, $paare) ? 'retain ' : 'publish ';
        $wert = rk_mqtt_wert_saeubern($v);
        $neu[$k] = $verb . $wert;
        if (!$voll && !isset($weg[$k]) && !rk_mqtt_immer($k)
            && isset($vorher[$k]) && $vorher[$k] === $neu[$k]) {
            continue;
        }
        if (isset($weg[$k])) {
            /* Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: genau
             * die Form, die das Gateway als Loeschung liest (Regeln/07,
             * Nachtrag 19.09.2026). */
            @fwrite($s, 'retain ' . $praefix . '/' . $k . ' ');
            usleep(RK_UDP_PAUSE_US);
        }
        @fwrite($s, $verb . $praefix . '/' . $k . ' ' . $wert);
        /* Siehe RK_UDP_PAUSE_US: ohne Pause verwirft der Eingang stumm,
         * und fwrite() meldet trotzdem Erfolg. */
        usleep(RK_UDP_PAUSE_US);
    }
    foreach ($striche as $t) {
        /* Entscheidung Nr. 5/8: "-" retained, nie eine leere Nutzlast. */
        @fwrite($s, 'retain ' . $praefix . '/' . $t . ' -');
        usleep(RK_UDP_PAUSE_US);
    }
    fclose($s);
    if (!rk_json_schreiben($merk_pfad, array('praefix' => $praefix,
            'voll_ts' => $voll ? $jetzt : $voll_ts, 'werte' => $neu))) {
        /* Ohne Merker sendet der naechste Lauf voll - das ist die sichere Richtung. */
        rk_log_gebremst('mqtt_merker', 'MQTT: der Merker ' . basename($merk_pfad) . ' liess sich nicht '
            . 'schreiben; jeder Lauf sendet deshalb den vollen Satz.', 3600);
    }
    return true;
}

/* ==================================================================
 * Gruppe 3 / MQTT (0.11.21, Entwurf Musterprojekt/entwurf_gruppe3_rk.txt, ENTSCHEIDUNGEN_GRUPPE3_MQTT.md):
 * Platzhalter fuer fehlende Werte, die Zuordnung Feld -> Thema, der Gateway-Name und die Namenstabelle -
 * je an EINER Stelle, gelesen von rk_mqtt_werte(), rk_zeile(), rk_bausteine() und dem Reiter
 * "Einbindung in Loxone".
 * ================================================================== */

/**
 * Der Platzhalter fuer einen FEHLENDEN Wert, je Thema (raumN/ ohne Raumteil, aussen/ mit).
 *
 * -1 bei Groessen ohne Vorzeichen - dort ist -1 kein moeglicher Messwert. -999 bei Groessen mit Vorzeichen
 * (Temperaturen, Taupunkte, Abstaende, Trends): -1 waere dort ein gewoehnlicher Wert (-1 Grad), -999 kommt
 * nicht vor (Entscheidung Gruppe 3 vom 19.10.2026, Vorbild Robonect temperatur/wlan, Ecowitt, Fensterbilanz).
 * Dieselbe Liste gilt ueber MQTT und in der HTTP-Antwortzeile. Bis 0.11.20 ging ein fehlender Wert ueber MQTT
 * gar nicht hinaus und stand in der Antwortzeile als "-"; der Eingang in Loxone behielt den letzten Wert.
 * Die Musterseiten fangen -999 mit "< -90" ab, -1 mit "< 0".
 */
function rk_feld_fehlt()
{
    static $f = null;
    if ($f === null) {
        $f = array();
        foreach (array('rf', 'absolut', 'ober_rf', 'co2', 'co2_erwartet', 'co2_lw', 'wrg', 'trockenrest',
                       'aussen/rf', 'aussen/absolut') as $k) {
            $f[$k] = -1;
        }
        foreach (array('t', 'taupunkt', 'ober_t', 'spread', 'vlmin', 'enth', 'gewinn', 'kuehlgewinn', 'trend',
                       'trocknen', 'zuluft', 'fortluft', 'co2_anstieg',
                       'aussen/t', 'aussen/taupunkt', 'aussen/mittel') as $k) {
            $f[$k] = RK_FEHLT_VORZEICHEN;
        }
    }
    return $f;
}

/**
 * Ein ECHTER Wert darf nie wie der Platzhalter aussehen. trocknen (Wasseraustrag, negativ, wenn es draussen
 * feuchter ist) und co2_anstieg (beim Lueften stark fallend) koennen real unter -998 liegen; sie werden auf
 * -998 begrenzt - so bleibt -999 eindeutig "kein Wert", und der Wert liegt ueber MinVal -999 der Eingaenge
 * (Hauptsitzung 20.10.2026, offene Frage 2 des Gruppe-3-Baus). Die uebrigen Felder mit -999 erreichen diesen
 * Bereich nicht (Temperaturen ab -60, Abstaende, Trends). Gilt fuer MQTT und die Antwortzeile.
 */
function rk_feld_begrenzt($feld, $v)
{
    if (($feld === 'trocknen' || $feld === 'co2_anstieg') && is_numeric($v)
        && (float) $v < RK_FEHLT_VORZEICHEN + 1) {
        return RK_FEHLT_VORZEICHEN + 1;
    }
    return $v;
}

/**
 * Feld der Antwortzeile (je Raum, ohne R<n>) -> Thema unter raum<n>/. Reihenfolge = Antwortzeile; bis 0.11.20
 * stand die Liste in rk_zeile(). Lesen: rk_zeile(), rk_bausteine(), rk_mqtt_namen().
 */
function rk_feld_thema()
{
    return array('T' => 't', 'RF' => 'rf', 'TAU' => 'taupunkt', 'ABS' => 'absolut',
                 'OBERT' => 'ober_t', 'OBERRF' => 'ober_rf', 'LUEFTEN' => 'lueften',
                 'GEWINN' => 'gewinn', 'SCHIMMEL' => 'schimmel', 'FEUCHT' => 'feucht',
                 'TROCKEN' => 'trocken', 'BESTIN' => 'best_in', 'BESTSTD' => 'best_std',
                 'SPREAD' => 'spread', 'VLMIN' => 'vlmin', 'RALTER' => 'alter',
                 'STEHT' => 'steht', 'ENTH' => 'enth', 'AMPEL' => 'ampel',
                 'NASS24' => 'nass24', 'NASS7T' => 'nass7t',
                 'KUEHLEN' => 'kuehlen', 'KUEHLG' => 'kuehlgewinn',
                 'DAUER' => 'dauer', 'KOSTEN' => 'kosten',
                 'ERFOLG' => 'erfolg', 'EINTRAG' => 'eintrag',
                 'CO2' => 'co2', 'CO2HOCH' => 'co2_hoch',
                 'FENSTER' => 'fenster', 'FENSTERZU' => 'fenster_zu',
                 /* ---- neu in 0.11.0, hinten angehaengt ---- */
                 'SCHWUEL' => 'schwuel', 'TROCKNEN' => 'trocknen',
                 'TROCKENREST' => 'trockenrest', 'ZULUFT' => 'zuluft',
                 'WRG' => 'wrg', 'FORTLUFT' => 'fortluft',
                 'VEREIST' => 'vereist', 'RUHE' => 'ruhe',
                 'ZWANG' => 'zwang', 'TREND' => 'trend',
                 'DUSCHE' => 'dusche', 'KUEHLFREI' => 'kuehlfrei',
                 'KBESTIN' => 'kbest_in', 'KBESTSTD' => 'kbest_std',
                 'SPERRE' => 'sperre',
                 'CO2ANSTIEG' => 'co2_anstieg',
                 'CO2ERWARTET' => 'co2_erwartet',
                 'CO2VOLL' => 'co2_voll', 'CO2LW' => 'co2_lw');
}

/**
 * Sammelfeld der Antwortzeile -> Thema (rk_felder_global()). OK und ZAEHLER zeigen auf das Lebenszeichen in
 * Hausform; die alten Themen ok und zaehler tragen denselben Wert und bleiben fuer bestehende Anlagen.
 */
function rk_feld_thema_global()
{
    return array('AT' => 'aussen/t', 'ARF' => 'aussen/rf', 'ATAU' => 'aussen/taupunkt', 'AABS' => 'aussen/absolut',
                 'NLUEFT' => 'lueften', 'NSCHIMMEL' => 'schimmel', 'ALTER' => 'alter', 'OK' => 'status/ok',
                 'NOHNE' => 'ohne', 'NSTEHT' => 'steht', 'NKUEHL' => 'kuehlen', 'NCO2' => 'co2',
                 'NFENSTER' => 'fenster', 'NFEUCHT' => 'feucht', 'NTROCKEN' => 'trocken',
                 'ZAEHLER' => 'status/zaehler', 'TS' => 'ts', 'LAUFTS' => 'lauf_ts', 'NAMPELLOS' => 'ampellos',
                 'NSCHWUEL' => 'schwuel', 'NZWANG' => 'zwang', 'NSPERRE' => 'sperre', 'NVEREIST' => 'vereist',
                 'HEIZFALL' => 'heizfall', 'AMITTEL' => 'aussen/mittel');
}

/** Die Aussenwerte des Abbilds, fehlend = null - eine Rechnung fuer MQTT und die Antwortzeile. */
function rk_aussen_werte($stand)
{
    $t = (isset($stand['aussen']['t']) && is_numeric($stand['aussen']['t'])) ? $stand['aussen']['t'] : null;
    $rf = (isset($stand['aussen']['rf']) && is_numeric($stand['aussen']['rf'])) ? $stand['aussen']['rf'] : null;
    return array('t' => $t, 'rf' => $rf,
                 'taupunkt' => $t !== null ? rk_taupunkt($t, $rf) : null,
                 'absolut' => $t !== null ? rk_absolut($t, $rf) : null);
}

/**
 * Der Name, den das MQTT-Gateway dem Virtuellen Eingang gibt: Praefix/Thema, jedes "/", Leerzeichen und "%"
 * wird "_" (am Geraet gemessen 18.10.2026, Midea2Lox 4.5.17). Ohne Praefix gilt das eingestellte.
 */
function rk_mqtt_gateway_name($thema, $praefix = null)
{
    if ($praefix === null) {
        $c = rk_config(false);
        $praefix = isset($c['mqtt_topic']) ? (string) $c['mqtt_topic'] : 'raumklima';
    }
    return str_replace(array('/', ' ', '%'), '_', trim((string) $praefix, '/') . '/' . (string) $thema);
}

/** Einheit und Bereich eines Themas fuer die Namenstabelle - aus rk_felder() bzw. rk_felder_global(). */
function rk_mqtt_bereich($thema)
{
    static $karte = null;
    if ($karte === null) {
        $karte = array();
        $rf = rk_felder();
        foreach (rk_feld_thema() as $kurz => $f) {
            if (isset($rf[$kurz])) { $karte['raumN/' . $f] = $rf[$kurz]; }
        }
        $gf = rk_felder_global();
        foreach (rk_feld_thema_global() as $kurz => $t) {
            if (isset($gf[$kurz])) { $karte[$t] = $gf[$kurz]; }
        }
        $karte['ok'] = $gf['OK'];
        $karte['zaehler'] = $gf['ZAEHLER'];
        $karte['status/ts'] = $gf['LAUFTS'];
        $karte['raeume'] = array('', 0, RK_RAEUME, '', '');
        $karte['raumN/ok'] = array('', 0, 1, '', '');
    }
    $n = preg_replace('#^raum[0-9]+/#', 'raumN/', (string) $thema);
    if (!isset($karte[$n])) { return rk_t('LOX.BE_STRICH'); }
    $i = $karte[$n];
    $einheit = trim(preg_replace('/<v(\.\d+)?>/', '', (string) $i[4]));
    if ($einheit === '') { $einheit = (string) $i[0]; }
    return $einheit !== '' ? sprintf(rk_t('LOX.NT_BEREICH_EINHEIT'), $einheit, $i[1], $i[2])
                           : sprintf(rk_t('LOX.NT_BEREICH'), $i[1], $i[2]);
}

/**
 * Die Namenstabelle und die V2-Hakenliste aus EINER Quelle (Nachtrag 2 Gruppe 1: keine Importvorlage fuer
 * Werte, statt dessen Virtuelle Eingaenge mit dem Namen, den das Gateway vergibt).
 *
 * Je Zeile: thema, name (Gateway-Name), bedeutung (Sprachschluessel aus rk_mqtt_themen()), bereich, art
 * ('zahl'|'text'), retain, fehlt (Platzhalter oder null), muster (Eingang auf den Musterseiten), gruppe
 * ('global'|'raum'|'bestand'), haken (gehoert in die Hakenliste), noncached (seit 0.11.22, Nachtwelle N9: aus
 * rk_mqtt_noncached(), nur bei Haken).
 * Reihenfolge: 24 globale Themen, je Raum raum<n>/ok, die 50 Felder der Antwortzeile und raum<n>/name;
 * ohne eingerichteten Raum raum1 als Beispiel. Bei einem Raum 76 Haken, davon 70 auf den Musterseiten
 * (nicht: raeume, schwuel, zwang, sperre, raum1/ok, raum1/name). Danach "bestand": ok, zaehler, ts, lauf_ts,
 * status/ts - gesendet fuer bestehende Anlagen, nicht in der Hakenliste.
 */
function rk_mqtt_namen()
{
    $cfg = rk_config(false);
    $praefix = trim(isset($cfg['mqtt_topic']) ? (string) $cfg['mqtt_topic'] : 'raumklima', '/');
    $themen = rk_mqtt_themen();
    $fehlt = rk_feld_fehlt();
    $zeile = function ($thema, $gruppe, $muster) use ($praefix, $themen, $fehlt) {
        $n = preg_replace('#^raum[0-9]+/#', 'raumN/', $thema);
        if ($n !== $thema) { $fk = substr($n, 6); }
        elseif (strpos($thema, 'aussen/') === 0) { $fk = $thema; }
        else { $fk = ''; }
        return array(
            'thema'     => $thema,
            'name'      => rk_mqtt_gateway_name($thema, $praefix),
            'bedeutung' => isset($themen[$n]) ? $themen[$n] : '',
            'bereich'   => rk_mqtt_bereich($n),
            'art'       => $n === 'raumN/name' ? 'text' : 'zahl',
            'retain'    => rk_mqtt_retain($thema),
            'fehlt'     => ($fk !== '' && isset($fehlt[$fk])) ? $fehlt[$fk] : null,
            'muster'    => $muster,
            'gruppe'    => $gruppe,
            'haken'     => $gruppe !== 'bestand',
            'noncached' => $gruppe !== 'bestand' && in_array($thema, rk_mqtt_noncached(), true),
        );
    };
    $aus = array();
    $nicht_muster = array('raeume', 'schwuel', 'zwang', 'sperre');
    foreach (array('status/ok', 'status/zaehler', 'alter', 'ohne', 'steht', 'ampellos', 'raeume', 'lueften',
                   'schimmel', 'feucht', 'trocken', 'kuehlen', 'co2', 'fenster', 'schwuel', 'zwang', 'sperre',
                   'vereist', 'heizfall', 'aussen/t', 'aussen/rf', 'aussen/taupunkt', 'aussen/absolut',
                   'aussen/mittel') as $t) {
        $aus[] = $zeile($t, 'global', !in_array($t, $nicht_muster, true));
    }
    $nummern = array_keys(rk_raeume());
    if (!$nummern) { $nummern = array(1); }
    $erster = (int) reset($nummern);
    foreach ($nummern as $nr) {
        $z = 'raum' . (int) $nr . '/';
        $aus[] = $zeile($z . 'ok', 'raum', false);
        foreach (rk_feld_thema() as $f) {
            $aus[] = $zeile($z . $f, 'raum', (int) $nr === $erster);
        }
        $aus[] = $zeile($z . 'name', 'raum', false);
    }
    foreach (array('ok', 'zaehler', 'ts', 'lauf_ts', 'status/ts') as $t) {
        $aus[] = $zeile($t, 'bestand', false);
    }
    return $aus;
}

/* ---------------- Gateway V2: Selbsttest der Haken (Nachtwelle N9, 0.11.22) ---------------- */

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function rk_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Soll gegen Ist (gesund.php): array(1|0, fehlt, noncached_fehlt, noncached_zu_viel, angehakt, soll). */
function rk_v2_haken_abgleich(array $soll, array $abo)
{
    return gesund_haken_abgleich($soll, $abo);
}

/**
 * Das Soll fuer den Selbsttest: die Eintraege der Namenstabelle mit Haken (rk_mqtt_namen() - DIESELBE Liste wie die
 * Hakenliste im Reiter Einbindung in Loxone, Regeln/07; 24 + 52 je Raum, mit dem Textthema raum<n>/name, fuer das
 * die Einbindung einen Virtuellen Texteingang vorsieht). Thema voll mit dem Praefix wie in rk_mqtt_namen().
 * Noncached aus rk_mqtt_noncached(): status/ok.
 */
function rk_v2_haken_soll()
{
    $cfg = rk_config(false);
    $p = trim(isset($cfg['mqtt_topic']) ? (string) $cfg['mqtt_topic'] : 'raumklima', '/');
    $aus = array();
    foreach (rk_mqtt_namen() as $z) {
        if (empty($z['haken'])) {
            continue;
        }
        $aus[] = array('thema' => $p . '/' . $z['thema'], 'name' => $z['name'], 'noncached' => !empty($z['noncached']));
    }
    return $aus;
}

/**
 * Selbsttestzeile "Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?" (Nachtwelle N9, Vorschrift Punkt 4):
 * array(1|0|2, Text ohne Markup). 1 alle Haken da und Noncached wie in der Hakenliste; 0 es fehlt ein Haken oder
 * Noncached stimmt nicht (mit Namen); 2 trifft nicht zu (MQTT dieses Plugins aus, Gateway V1) oder nicht
 * feststellbar (Fassung 0, keine Wurzel, subscriptions.json nicht lesbar). Liest nur.
 */
function rk_v2_haken_lage()
{
    $cfg = rk_config(false);
    if (empty($cfg['mqtt_ein'])) {
        return array(2, rk_t('PRUEFTEXT.V2_AUS'));
    }
    $m = rk_mqtt_zustand();
    $fassung = (int) $m['fassung'];
    $home = (string) rk_paths()['home'];
    if ($fassung === 0 || $home === '') {
        return array(2, rk_t('PRUEFTEXT.V2_UNKLAR'));
    }
    if ($fassung < 2) {
        return array(2, rk_t('PRUEFTEXT.V2_V1'));
    }
    $abo = rk_v2_abos(@json_decode((string) @file_get_contents($home . '/config/system/subscriptions.json'), true));
    if ($abo === null) {
        return array(2, rk_t('PRUEFTEXT.V2_UNKLAR'));
    }
    $liste = rk_v2_haken_soll();
    if (!$liste) {
        return array(2, rk_t('PRUEFTEXT.V2_LEER'));   // leere Hakenliste: kein Urteil (Hausform wie N7)
    }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $soll) = rk_v2_haken_abgleich($liste, $abo);
    $txt = sprintf(rk_t('PRUEFTEXT.V2_ZAHL'), $da, $soll);
    if ($fehlt) {
        $txt .= ' ' . sprintf(rk_t('PRUEFTEXT.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
            . (count($fehlt) > 12 ? ' …' : ''));
    }
    if ($nc_fehlt) {
        $txt .= ' ' . sprintf(rk_t('PRUEFTEXT.V2_NC_FEHLT'), implode(', ', $nc_fehlt));
    }
    if ($nc_zuviel) {
        $txt .= ' ' . sprintf(rk_t('PRUEFTEXT.V2_NC_ZUVIEL'), implode(', ', $nc_zuviel));
    }
    return array($ok, $txt);
}

/** Die Fakten fuer den Healthcheck (gesund.php); schreibt nichts, solange rk_nur_lesen() gilt. */
function rk_gesund_lage()
{
    $cfg = rk_config(false);
    $raeume = rk_raeume();
    $stand = rk_stand();
    $jetzt = time();
    $seit = function ($ts) use ($jetzt) { return (int) $ts > 0 ? max(0, $jetzt - (int) $ts) : -1; };
    $alter = $seit(isset($stand['ts']) ? $stand['ts'] : 0);
    $b = array($raeume ? null : gesund_b_einrichten(rk_t('ALLG.RAEUME')));
    if ($raeume) {
        $fehlt = array();
        if ($cfg['aussen_art'] === 'meteo') {
            foreach (array('breite' => 'EINST.BREITE', 'laenge' => 'EINST.LAENGE') as $k => $t) {
                if ($cfg[$k] === '') { $fehlt[] = rk_t($t); }
            }
        } elseif ($cfg['aussen_art'] === 'eigen' && trim((string) $cfg['aussen_quelle']) === '') {
            $fehlt[] = rk_t('EINST.AUSSEN_QUELLE');
        }
        $aussen_da = !$fehlt;
        foreach ($raeume as $r) {
            if ($r['quelle_art'] !== 'haus' && trim($r['quelle']) === '' && trim((string) $cfg['quelle']) === '') {
                $fehlt[] = rk_t('EINST.QUELLE');
            }
        }
        $b[] = gesund_b_fehlt($fehlt);
        $frist = max(900, 3 * (int) $cfg['takt']);
        $lauf = gesund_b_alter('LAUF', $seit(isset($stand['lauf_ts']) ? $stand['lauf_ts'] : 0), $frist);
        $werte = $lauf !== null ? $lauf : gesund_b_alter('WERTE', $alter, max(3600, 2 * $frist), $frist);
        $b[] = $werte;
        if ($werte === null) {
            $stumm = array();
            $noch = array();
            foreach ($raeume as $nr => $r) {
                if (!isset($stand['raeume'][$nr]) || !is_array($stand['raeume'][$nr])) { continue; }
                $e = $stand['raeume'][$nr];
                $x = gesund_b_alter('WERTE', $seit(isset($e['letzt_ts']) ? $e['letzt_ts'] : 0), $frist);
                if ($x === null) { continue; }
                if ($x[0] === 6) { $noch[] = $r['name']; } else { $stumm[] = $r['name']; }
            }
            $b[] = gesund_b_stumm($stumm);
            $b[] = $noch ? array(6, gesund_t('STUMM', gesund_aufzaehlung($noch))) : null;
        }
        if ($lauf === null && $aussen_da && empty($stand['aussen'])) {
            /* Bei der eigenen Station ist nur der letzte Versuch bekannt. */
            $b[] = array($cfg['aussen_art'] === 'eigen' ? 6 : 4, rk_t('GESUND.AUSSEN'));
        }
    }
    $mqtt = !empty($cfg['mqtt_ein']);
    return array('bereit' => (bool) $raeume, 'befunde' => $b, 'gut' => gesund_gut('WERTE', $alter),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt && $raeume ? rk_v2_haken_soll() : null);
}

/**
 * Nachtwelle N9 (0.11.22): die Themen, die unter MQTT-Gateway V2 "Noncached" brauchen - EINE Quelle fuer die
 * Namenstabelle (rk_mqtt_namen(), Feld 'noncached'), die Spalte Noncached der Hakenliste und den Selbsttest gegen
 * subscriptions.json. status/ok (das Lebenszeichen-ok in Hausform) kommt mit jedem Abruf meist mit gleichem Wert;
 * Gateway V2 unterdrueckt einen gleichen Wert (Dedup) - ohne "Noncached" fehlte es nach einem Neustart des
 * Miniservers (Vorschrift Nachtwelle, Nachtrag 29.10.). Eine Befehlsbruecke (status/befehle) hat die Linie nicht.
 */
function rk_mqtt_noncached()
{
    return array('status/ok');
}

/** Geht dieses Thema in JEDEM Lauf hinaus? Das Lebenszeichen und ok (M7). */
function rk_mqtt_immer($thema)
{
    $t = preg_replace('#^raum[0-9]+/#', 'raumN/', (string) $thema);
    /* Gruppe 3 / MQTT (0.11.21): dazu das Lebenszeichen in Hausform (status/ok, status/ts, status/zaehler),
     * in jedem Lauf und nie retained; die alten Themen ok, ts, lauf_ts, zaehler bleiben fuer bestehende Anlagen. */
    return in_array($t, array('ok', 'ts', 'lauf_ts', 'zaehler', 'alter', 'raumN/ok', 'raumN/alter',
                              'status/ok', 'status/ts', 'status/zaehler'), true);
}

/** Alle Werte flach, so wie sie veroeffentlicht werden. */
function rk_mqtt_werte($stand)
{
    $w = array(
        'ok'         => isset($stand['ok']) ? (int) $stand['ok'] : 0,
        'raeume'     => isset($stand['raeume']) ? count($stand['raeume']) : 0,
        'lueften'    => isset($stand['lueften_n']) ? (int) $stand['lueften_n'] : 0,
        'schimmel'   => isset($stand['schimmel_n']) ? (int) $stand['schimmel_n'] : 0,
        'feucht'     => isset($stand['feucht_n']) ? (int) $stand['feucht_n'] : 0,
        'trocken'    => isset($stand['trocken_n']) ? (int) $stand['trocken_n'] : 0,
        'ohne'       => isset($stand['ohne_n']) ? (int) $stand['ohne_n'] : 0,
        'steht'      => isset($stand['steht_n']) ? (int) $stand['steht_n'] : 0,
        'kuehlen'    => isset($stand['kuehl_n']) ? (int) $stand['kuehl_n'] : 0,
        'co2'        => isset($stand['co2_n']) ? (int) $stand['co2_n'] : 0,
        'fenster'    => isset($stand['fenster_n']) ? (int) $stand['fenster_n'] : 0,
        'alter'      => (!empty($stand['ts'])) ? max(0, time() - (int) $stand['ts']) : -1,
        /* ---- Das Lebenszeichen, neu in 0.11.0 ----
         * 'alter' rechnet das Plugin in JEDEM Lauf selbst (rk_mqtt_immer()): es waechst, solange der Abruf
         * laeuft, aber keine Quelle antwortet; steht der Abruf, friert es ein. Einen toten Abruf meldet in
         * Loxone die Analogwertvalidierung am Zaehler (status/zaehler, Tmc fuenf Abruftakte). Eine
         * Altersrechnung in Loxone aus ts (Systemzeit minus ts) ist NICHT der Weg: Loxone rechnet in
         * Ortszeit, ts ist UTC - das Alter laege um die Zeitzone daneben (Gruppe 3 / MQTT, 0.11.21; bis
         * 0.11.20 empfahl dieser Kommentar die Formel). 'zaehler' beantwortet, was ein Zeitstempel nicht
         * kann: eine Uhr, die beim ersten Zeitabgleich springt, macht jedes Alter unbrauchbar, eine
         * umlaufende Zahl nicht. */
        'ts'         => isset($stand['ts']) ? (int) $stand['ts'] : 0,
        'lauf_ts'    => isset($stand['lauf_ts']) ? (int) $stand['lauf_ts'] : 0,
        'zaehler'    => isset($stand['zaehler']) ? (int) $stand['zaehler'] : 0,
        'ampellos'   => isset($stand['ampellos_n']) ? (int) $stand['ampellos_n'] : 0,
        'schwuel'    => isset($stand['schwuel_n']) ? (int) $stand['schwuel_n'] : 0,
        'zwang'      => isset($stand['zwang_n']) ? (int) $stand['zwang_n'] : 0,
        'sperre'     => isset($stand['sperre_n']) ? (int) $stand['sperre_n'] : 0,
        'vereist'    => isset($stand['vereist_n']) ? (int) $stand['vereist_n'] : 0,
        'heizfall'   => isset($stand['heizfall']) ? (int) $stand['heizfall'] : -1,
    );
    /* Gruppe 3 / MQTT (0.11.21): das Lebenszeichen in Hausform (Regeln/07), in jedem Lauf, nie retained -
     * aus denselben Abbildfeldern wie ok, lauf_ts und zaehler, keine zweite Rechnung. Die alten Themen
     * bleiben fuer bestehende Anlagen. */
    $w['status/ok'] = $w['ok'];
    $w['status/ts'] = $w['lauf_ts'];
    $w['status/zaehler'] = $w['zaehler'];
    /* Gruppe 3 / MQTT (0.11.21): ein FEHLENDER Wert geht nicht mehr weg, sondern mit Platzhalter hinaus -
     * -1 bei Groessen ohne Vorzeichen, -999 bei Temperaturen, Taupunkten, Abstaenden und Trends
     * (rk_feld_fehlt(), dieselbe Liste wie rk_zeile()). Bis 0.11.20 ging ein fehlender Wert gar nicht
     * hinaus, und der Eingang in Loxone behielt den letzten - die Musterseiten erwarteten aber -1. Keiner
     * der Platzhalter steht in rk_mqtt_retain(): sie gehen fluechtig. */
    $fehlt = rk_feld_fehlt();
    $w['aussen/mittel'] = (isset($stand['aussen_mittel']) && $stand['aussen_mittel'] !== null)
        ? round((float) $stand['aussen_mittel'], 2) : $fehlt['aussen/mittel'];
    $a = rk_aussen_werte($stand);
    $w['aussen/t'] = $a['t'] !== null ? round((float) $a['t'], 2) : $fehlt['aussen/t'];
    $w['aussen/rf'] = $a['rf'] !== null ? round((float) $a['rf'], 1) : $fehlt['aussen/rf'];
    $w['aussen/taupunkt'] = $a['taupunkt'] !== null ? $a['taupunkt'] : $fehlt['aussen/taupunkt'];
    $w['aussen/absolut'] = $a['absolut'] !== null ? $a['absolut'] : $fehlt['aussen/absolut'];
    foreach ((array) (isset($stand['raeume']) ? $stand['raeume'] : array()) as $nr => $e) {
        $z = 'raum' . (int) $nr . '/';
        $w[$z . 'name'] = $e['name'];
        $w[$z . 'ok'] = (int) $e['ok'];
        /* gewinn und kuehlgewinn stehen seit 0.11.3 in dieser Liste: sie
         * duerfen keinen fehlenden Wert als 0 veroeffentlichen. Seit 0.11.21
         * steht fuer den fehlenden Wert der Platzhalter da (rk_feld_fehlt()). */
        foreach (array('t', 'rf', 'taupunkt', 'absolut', 'ober_t', 'ober_rf',
                       'spread', 'vlmin', 'enth', 'co2', 'gewinn',
                       'kuehlgewinn') as $f) {
            if (isset($e[$f]) && $e[$f] !== null) { $w[$z . $f] = $e[$f]; }
            elseif (isset($fehlt[$f])) { $w[$z . $f] = $fehlt[$f]; }
        }
        $w[$z . 'lueften'] = (int) $e['lueften'];
        $w[$z . 'schimmel'] = (int) $e['schimmel'];
        $w[$z . 'feucht'] = (int) $e['feucht'];
        $w[$z . 'trocken'] = (int) $e['trocken'];
        $w[$z . 'best_in'] = (int) $e['best_in'];
        $w[$z . 'best_std'] = (int) $e['best_std'];
        $w[$z . 'alter'] = isset($e['alter']) ? (int) $e['alter'] : -1;
        $w[$z . 'steht'] = isset($e['steht']) ? (int) $e['steht'] : 0;
        foreach (array('ampel', 'nass24', 'nass7t', 'kuehlen', 'kuehlgewinn',
                       'dauer', 'kosten', 'erfolg', 'eintrag', 'co2_hoch',
                       'fenster', 'fenster_zu',
                       /* ---- neu in 0.11.0, hinten angehaengt ---- */
                       'schwuel', 'trocknen', 'trockenrest', 'zuluft', 'wrg',
                       'fortluft', 'vereist', 'ruhe', 'zwang', 'trend',
                       'dusche', 'kuehlfrei', 'kbest_in', 'kbest_std',
                       'sperre', 'co2_anstieg', 'co2_erwartet', 'co2_voll',
                       'co2_lw') as $f) {
            if (isset($e[$f]) && $e[$f] !== null) { $w[$z . $f] = rk_feld_begrenzt($f, $e[$f]); }
            elseif (isset($fehlt[$f])) { $w[$z . $f] = $fehlt[$f]; }
        }
    }
    return $w;
}

/** Die Themen mit ihrer Bedeutung - fuer den Reiter MQTT. */
/**
 * Wird dieses Thema mit Retain veroeffentlicht?
 *
 * Hausstandard seit 03.09.2026 (Regeln/07): **Zustaende** retained, damit
 * Loxone nach einem Neustart des Miniservers oder des Gateways sofort den
 * Stand hat; **Messwerte mit Zeitbezug** nicht, damit nach einem Ausfall
 * kein alter Wert als aktuell erscheint; das **Lebenszeichen** nie.
 *
 * Bis 0.11.4 schickte rk_mqtt_senden() ausnahmslos 'publish'. Am
 * laufenden Broker gemessen (06.09.2026): 26 Themen im Verkehr, **0**
 * retained - waehrend README und Hilfe dem Anwender ausdruecklich sagten,
 * die Werte gingen "ueber MQTT mit Retain" hinaus. Dass der Weg traegt,
 * ist an derselben Anlage belegt: Intercom 2.2.7 schickt ueber denselben
 * UDP-Eingang 'retain ' und hat vier retained Themen im Broker.
 *
 * Seit 0.11.11 gehen fluechtig (Regeln/07, Abschnitt 3, Entscheidungen vom
 * 18., 19. und 24.09.2026), weil sie nach dem Ende des Abrufs zurueckbehalten
 * als Falschaussage stehen blieben:
 *   ok, raumN/ok        "Messwerte liegen vor" - der Erfolg des EIGENEN
 *                       Abrufs; ok ist nie retained.
 *   ohne                Zahl der Raeume ohne Werte, also der Ausfaelle.
 *   ampellos            Zahl der Raeume ohne Aussage zur Schimmelgefahr - sie
 *                       entsteht aus fehlenden Werten (stummer Fuehler,
 *                       fehlende Aussenwerte), also aus dem eigenen Abruf.
 *   steht, raumN/steht  "der Wert bewegt sich seit steht_min nicht mehr" -
 *                       gerechnet aus der Uhr des Abrufs; eine
 *                       zurueckbehaltene 0 wird allein durch die Zeit falsch.
 *   raumN/ruhe          Ruhezeit jetzt aktiv - haengt nur an der Uhr.
 *   zwang, raumN/zwang  Zwangslueftung nach N Stunden ohne Empfehlung -
 *                       schaltet ebenfalls allein durch die Zeit.
 * Die Altwerte raeumt rk_mqtt_senden() ab, solange der Broker sie meldet
 * (rk_mqtt_altlast_pruefen()); die Deinstallation leert jedes Thema, das
 * eine Fassung je retained gesendet hat (rk_mqtt_leeren()).
 *
 * Die Liste ist eine POSITIVLISTE. Ein Thema, das hier nicht steht, geht
 * ohne Retain hinaus - die sichere Richtung: ein nicht retained Zustand
 * ist unbequem, ein retained Messwert eine Falschaussage. Wer ein Thema
 * ergaenzt, entscheidet hier mit; der Reiter Test zaehlt beide Mengen.
 */
function rk_mqtt_retain($thema)
{
    static $zustand = null;
    if ($zustand === null) {
        $zustand = array_flip(array(
            /* Sammelzustaende */
            'raeume', 'lueften', 'schimmel', 'feucht', 'trocken',
            'kuehlen', 'co2', 'fenster',
            'schwuel', 'sperre', 'vereist', 'heizfall',
            /* Zustaende je Raum */
            'raumN/name', 'raumN/lueften', 'raumN/schimmel',
            'raumN/feucht', 'raumN/trocken', 'raumN/ampel',
            'raumN/kuehlen', 'raumN/co2_hoch', 'raumN/fenster',
            'raumN/fenster_zu', 'raumN/schwuel', 'raumN/vereist',
            'raumN/dusche', 'raumN/kuehlfrei',
            'raumN/sperre',
        ));
    }
    $t = preg_replace('#^raum[0-9]+/#', 'raumN/', (string) $thema);
    return isset($zustand[$t]);
}

/**
 * Geht DIESER Wert retained hinaus? Die Tabelle rk_mqtt_retain() entscheidet je
 * Thema; bei raumN/ampel und raumN/schimmel entscheidet zusaetzlich der Wert.
 *
 * -1 heisst dort "keine Aussage" - der Fuehler schweigt oder die Aussenwerte
 * fehlen, also eine Aussage des Abrufs ueber sich selbst. Bis 0.11.10 ging sie
 * retained hinaus und ueberschrieb im Broker den zuletzt gemessenen Stand (in
 * WSL gemessen, Pruefung-Raumklima-0.11.11, Faelle R16 bis R18). Jetzt geht
 * der Platzhalter FLUECHTIG hinaus: Loxone sieht -1 wie bisher, und im Broker
 * bleibt der letzte echte Wert (Entscheidung des Hausherrn vom 25.09.2026,
 * Bauart Robonect 1.1.12 und KODI-NG 1.2.10). Themen und Werte bleiben gleich.
 */
function rk_mqtt_behalten($thema, $wert, $paare = null)
{
    if (!rk_mqtt_retain($thema)) { return false; }
    $t = preg_replace('#^raum[0-9]+/#', 'raumN/', (string) $thema);
    if (($t === 'raumN/ampel' || $t === 'raumN/schimmel') && is_numeric($wert) && (float) $wert < 0) {
        return false;
    }
    if (!is_array($paare)) { return true; }
    /* M1 (Durchgang 01.10.2026, Entscheidungen Nr. 8 und 26): schweigt der
     * Fuehler eines Raums (raumN/ok = 0), gehen seine Zustaende FLUECHTIG
     * hinaus - Loxone sieht sie wie bisher, im Broker bleibt der letzte
     * gemessene Stand. Bis 0.11.13 ueberschrieb der Ausfallzweig retained
     * feucht/kuehlen mit 0 und schwuel/kuehlfrei mit -1 (gemessen, Bericht
     * mqtt M1). Ausnahmen: der Name (kein Messwert) und kuehlfrei = -1 - die
     * gesperrte Kuehlfreigabe ist die sichere Richtung und bleibt retained. */
    if (preg_match('#^(raum[0-9]+)/#', (string) $thema, $m)) {
        if ($t !== 'raumN/name' && isset($paare[$m[1] . '/ok']) && (int) $paare[$m[1] . '/ok'] === 0) {
            return ($t === 'raumN/kuehlfrei' && is_numeric($wert) && (int) $wert === -1);
        }
        return true;
    }
    /* Die Summen nur retained, wenn kein Raum ohne Aussage ist - sonst sagte
     * der Broker nach einem Neustart "0 Raeume feucht" neben raum1/feucht 1. */
    if (in_array($t, array('lueften', 'schimmel', 'feucht', 'trocken', 'kuehlen', 'co2', 'fenster',
                           'schwuel', 'sperre', 'vereist'), true)
        && isset($paare['ohne']) && (int) $paare['ohne'] > 0) {
        return false;
    }
    return true;
}

/**
 * Ging dieses Thema in einer veroeffentlichten Fassung retained hinaus und
 * geht jetzt fluechtig? Dann kann im Broker ein Altwert stehen.
 *
 * Die Retain-Tabelle ist in den Archiven 0.11.5 bis 0.11.10 wortgleich
 * (gemessen am 25.09.2026 an allen sechs); vor 0.11.5 ging nichts retained.
 */
function rk_mqtt_altlast($thema)
{
    static $alt = null;
    if ($alt === null) {
        $alt = array_flip(array('ok', 'ohne', 'steht', 'ampellos', 'zwang',
            'raumN/ok', 'raumN/steht', 'raumN/ruhe', 'raumN/zwang'));
    }
    $t = preg_replace('#^raum[0-9]+/#', 'raumN/', (string) $thema);
    return isset($alt[$t]);
}

/**
 * Den Broker fragen, welche der Themen $themen er zurueckbehaelt - in EINER
 * Verbindung, ein SUBSCRIBE mit allen Filtern.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => true)).
 * 'ok' heisst: der Broker hat die Anmeldung (CONNACK 0) und JEDEN Filter
 * (SUBACK-Rueckgabe unter 0x80) bestaetigt; was dann nicht unter 'belegt'
 * steht, ist leer. 'unbekannt': er war nicht zu fragen (keine Wurzel, keine
 * general.json, keine Verbindung, Anmeldung abgewiesen, Filter abgelehnt,
 * keine Antwort) - das heisst nie "nichts belegt" und traegt nie einen
 * Merker (Muster 11 der Nachlese).
 *
 * Warum ueberhaupt fragen: das Abraeumen laeuft ueber den UDP-Eingang des
 * Gateways, und dort meldet fwrite() auch fuer ein verworfenes Datagramm
 * Erfolg (Regeln/07, "Ein Absender merkt nichts davon", Nachtrag vom
 * 19.09.2026). Belegt ist das Abraeumen erst, wenn der Broker selbst sagt,
 * dass nichts mehr dasteht.
 *
 * MQTT 3.1.1 von Hand, nur CONNECT, SUBSCRIBE (QoS 0) und DISCONNECT - ohne
 * fremde Bibliothek; Bauart bw_mqtt_behalten_liste() (Beschattungswaechter
 * 0.9.21), dort aus tb_mqtt_behalten_liste() (Spotpreis-Tibber 0.9.19).
 * Belegt ist ein Thema nur am EMPFANGENEN Paket mit Retain-Merkmal und nicht
 * leerer Nutzlast. Die Anmeldung nimmt Brokeruser/Brokerpass aus der
 * general.json (Regeln/07, Abschnitt 2); das Kennwort steht nur im
 * CONNECT-Paket, nie in einem Protokoll und nie auf einer Kommandozeile.
 */
function rk_mqtt_behalten_liste(array $themen)
{
    $aus = array('lage' => 'unbekannt', 'belegt' => array(), 'werte' => array());
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') { $soll[(string) $t] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $p = rk_paths();
    if ($p['home'] === '') { return $aus; }
    $gen = rk_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross]) && is_scalar($m[$gross])) { return (string) $m[$gross]; }
        return (isset($m[$klein]) && is_scalar($m[$klein])) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 0.11.22 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0;
        $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('rkrueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) !== false) {
        $ack = $paket();
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $sub = pack('n', 1);
            foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
            @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            $bestaetigt = false;
            $abgelehnt = false;
            $ende = microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Je Filter ein Rueckgabebyte hinter der Paketkennung;
                       0x80 heisst abgelehnt. */
                    $rc = (string) substr($pk[1], 2);
                    if (strlen($rc) !== count($soll)) { $abgelehnt = true; }
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) { break; }
                    $bestaetigt = true;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    $ende = min($ende, microtime(true) + 1.0);
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    // Am empfangenen Paket: nur mit gesetztem Retain-Merkmal.
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = true;
                        $aus['werte'][$t] = $wert;
                        if (count($aus['belegt']) === count($soll)) { break; }
                    }
                }
            }
            if ($bestaetigt && !$abgelehnt) {
                $aus['lage'] = 'ok';
            } else {
                $aus['belegt'] = array();
                $aus['werte'] = array();
            }
        }
        @fwrite($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Welche Altwerte muessen in diesem Lauf noch abgeraeumt werden?
 *
 * $liste: die Altthemen (ohne Praefix), die dieser Lauf mit einem Wert sendet.
 * Rueckgabe array('lage' => 'erledigt'|'belegt'|'unbekannt',
 *                 'themen' => array(<thema ohne praefix>, ...)).
 *
 * Bis der Merker liegt, wird je Lauf der Broker gefragt: keines belegt ->
 * Merker schreiben, nichts abraeumen; einige belegt -> genau diese, kein
 * Merker, der naechste Lauf fragt wieder; nicht zu fragen -> alle, KEIN
 * Merker - dann raeumt jeder Lauf ab (Grenze in der README). Der Merker
 * entsteht NUR aus der Antwort des Brokers, nie aus dem Senden (Regeln/07
 * Z. 215: am Geraet stand der Altwert nach einem gesetzten Merker weiter im
 * Broker).
 *
 * Kennung "leer-bestaetigt <praefix>: <Themenliste sortiert>" in
 * data/plugins/<ordner>/retain_altlast_bestaetigt: ein anderes Praefix oder
 * eine andere Raumzahl gilt nicht und fragt neu. Eine Vorfassung hatte keinen
 * Merker; purge_installation raeumt ihn bei jedem Update mit ab, dann wird
 * einmal nachgefragt. Bauart bw_mqtt_altlast() (Beschattungswaechter 0.9.21).
 */
function rk_mqtt_altlast_pruefen($praefix, array $liste)
{
    $praefix = (string) $praefix;
    if (!$liste) { return array('lage' => 'erledigt', 'themen' => array()); }
    $p = rk_paths();
    $merker = $p['datadir'] . '/retain_altlast_bestaetigt';
    $sortiert = $liste;
    sort($sortiert, SORT_STRING);
    $kennung = 'leer-bestaetigt ' . $praefix . ': ' . implode(' ', $sortiert);
    if (is_file($merker) && trim((string) @file_get_contents($merker)) === $kennung) {
        return array('lage' => 'erledigt', 'themen' => array());
    }
    $voll = array();
    foreach ($liste as $t) { $voll[] = $praefix . '/' . $t; }
    $f = rk_mqtt_behalten_liste($voll);
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
        if (@file_put_contents($merker, $kennung . "\n") !== false) {
            rk_log('MQTT: unter ' . $praefix . '/ steht keiner der frueher zurueckbehaltenen '
                . 'Werte mehr im Broker (' . implode(', ', $sortiert) . '; vom Broker bestaetigt).');
        }
        return array('lage' => 'erledigt', 'themen' => array());
    }
    if ($f['lage'] === 'ok') {
        $l = strlen($praefix) + 1;
        $t = array();
        foreach (array_keys($f['belegt']) as $v) { $t[] = substr($v, $l); }
        rk_log_gebremst('altlast_belegt', 'MQTT: im Broker stehen noch zurueckbehaltene Altwerte '
            . 'unter ' . $praefix . '/ (' . implode(', ', $t) . ') - sie gehen mit leerer Nutzlast '
            . 'unmittelbar vor dem gueltigen Wert hinaus; der naechste Lauf fragt wieder nach.');
        return array('lage' => 'belegt', 'themen' => $t);
    }
    /* M6 (Durchgang 01.10.2026): hoechstens EINMAL JE STUNDE. Bis 0.11.13 gingen
     * die 13 leeren retain-Nachrichten in jedem Lauf hinaus, ohne Ende - und
     * jede kommt am Miniserver als kurzer leerer Wert an (gemessen, Bericht
     * mqtt M6; Bauart Bewaesserung 0.9.35 M4). Eine Uhr, die zurueckgesprungen
     * ist (negativer Abstand), sperrt nicht. */
    $udp_am = $p['datadir'] . '/retain_udp_am';
    $zuletzt = is_file($udp_am) ? (int) trim((string) @file_get_contents($udp_am)) : 0;
    $abstand = time() - $zuletzt;
    if ($zuletzt > 0 && $abstand >= 0 && $abstand < 3600) {
        return array('lage' => 'unbekannt', 'themen' => array());
    }
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $zeit = time() . "\n";
    if (@file_put_contents($udp_am, $zeit) !== strlen($zeit)) {
        /* Ohne Zeitmerker lieber gar nicht als in jedem Lauf. */
        rk_log_gebremst('altlast_zeitmerker', 'MQTT: der Zeitmerker ' . basename($udp_am)
            . ' liess sich nicht schreiben - die frueher zurueckbehaltenen Werte werden nicht abgeraeumt.', 86400);
        return array('lage' => 'unbekannt', 'themen' => array());
    }
    rk_log_gebremst('altlast_unbekannt', 'MQTT: der Broker liess sich nicht befragen (Brokerhost, '
        . 'Brokerport und Zugangsdaten in general.json) - die frueher zurueckbehaltenen Werte '
        . 'unter ' . $praefix . '/ gehen deshalb hoechstens einmal je Stunde mit leerer Nutzlast '
        . 'unmittelbar vor dem gueltigen Wert hinaus.', 86400);
    return array('lage' => 'unbekannt', 'themen' => $liste);
}

/**
 * Die Themen, die die Deinstallation leert: jedes, das eine veroeffentlichte
 * Fassung je retained gesendet hat - die Tabelle rk_mqtt_retain() und die
 * Altwerte rk_mqtt_altlast(), je Raum fuer alle RK_RAEUME Nummern (auch ein
 * frueher eingerichteter Raum kann noch Werte im Broker haben). Was nie
 * retained ging, bleibt unberuehrt: eine leere Nachricht darauf loeschte
 * nichts, kaeme aber am Miniserver als leerer Wert an.
 */
function rk_mqtt_leer_themen()
{
    $aus = array();
    foreach (array_keys(rk_mqtt_themen()) as $k) {
        if (!rk_mqtt_retain($k) && !rk_mqtt_altlast($k)) { continue; }
        if (strpos($k, 'raumN/') === 0) {
            for ($n = 1; $n <= RK_RAEUME; $n++) {
                $aus[] = 'raum' . $n . '/' . substr($k, 6);
            }
        } else {
            $aus[] = $k;
        }
    }
    return $aus;
}

/**
 * Die zurueckbehaltenen Themen leeren - fuer uninstall/uninstall
 * (raumklima_abruf.php --mqtt-leeren). Schreibt kein Protokoll und legt
 * nichts an.
 *
 * Geloescht wird ueber den UDP-Eingang des Gateways, "retain <thema> " mit
 * leerer Nutzlast. VOR der ersten Runde und nach jeder wird der Broker
 * gefragt (rk_mqtt_behalten_liste()); hinaus geht nur, was dort noch steht,
 * hoechstens $runden Runden. Steht nichts da, geht nichts hinaus. Ist der
 * Broker nicht zu fragen, gehen alle Themen in jeder Runde hinaus, und die
 * Ausgabe sagt, dass nicht nachgelesen wurde - der Eingang verwirft unter
 * Last Datagramme (Regeln/07), ein blosses Senden ist kein Beleg. Bauart
 * bw_mqtt_leeren() (Beschattungswaechter 0.9.21), zwischen den Datagrammen
 * die Pause RK_UDP_PAUSE_US dieser Linie.
 *
 * Rueckgabe 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw.
 * der Eingang war nicht erreichbar, 2 nicht moeglich.
 */
function rk_mqtt_leeren($runden = 3, $pause_us = 1000000)
{
    $c = rk_config(false);
    $w = trim((string) $c['mqtt_topic'], '/');
    list($rc, $zeilen) = rk_mqtt_leeren_kern($w, $runden, $pause_us, false);
    foreach ($zeilen as $zl) { echo $zl, "\n"; }
    /* M3 (Durchgang 01.10.2026): auch die vorgemerkten frueheren Praefixe, die
     * noch nicht nachweislich leer sind. Bis 0.11.13 blieben unter einem alten
     * Praefix nach der Deinstallation 42 Themen stehen (gemessen, Bericht mqtt
     * M3). */
    foreach (rk_praefix_alt_liste() as $ap => $info) {
        $ap = (string) $ap;
        if ($ap === '' || $ap === $w || !empty($info['geleert'])) { continue; }
        echo '<INFO> MQTT: das frueher eingestellte Praefix ' . $ap . '/ wird ebenfalls geleert.' . "\n";
        list($rc2, $z2) = rk_mqtt_leeren_kern($ap, $runden, $pause_us, false);
        foreach ($z2 as $zl) { echo $zl, "\n"; }
        $rc = max($rc, $rc2);
    }
    /* 0.11.40 (R4): die Haus-Themen haus/raumklima - Merker und geltender Stand, mit Ruecklesen. */
    $rk_hz = rk_haus_anbieter_deinstallation();
    echo '<INFO> Haus-Themen haus/raumklima: ' . $rk_hz . "\n";
    if (in_array($rk_hz, array('rest', 'kein_broker', 'nicht_nachgelesen'), true)) { $rc = max($rc, 1); }
    return $rc;
}

/**
 * Der Kern von rk_mqtt_leeren() fuer EIN Praefix; Rueckgabe array(rc, Zeilen).
 * $nur_broker: ohne Antwort des Brokers wird nichts gesendet (rc 2) - so
 * raeumen der Lauf (altes Praefix, MQTT aus) ab, denn eine leere Nachricht
 * ohne Wert dahinter kaeme am Miniserver als leerer Wert an (Regeln/07).
 */
function rk_mqtt_leeren_kern($w, $runden = 3, $pause_us = 1000000, $nur_broker = false)
{
    $zeilen = array();
    $z = rk_mqtt_zustand();
    if (!$z['udpport']) {
        $zeilen[] = '<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - '
           . 'zurueckbehaltene Themen unter ' . $w . '/ wurden nicht geleert.';
        return array(2, $zeilen);
    }
    $alle = array();
    foreach (rk_mqtt_leer_themen() as $t) { $alle[] = $w . '/' . $t; }
    $n = count($alle);
    $f = rk_mqtt_behalten_liste($alle);
    $nachgelesen = ($f['lage'] === 'ok');
    if (!$nachgelesen && $nur_broker) {
        $zeilen[] = '<INFO> MQTT: der Broker liess sich nicht befragen - unter ' . $w . '/ wurde nichts '
           . 'geleert.';
        return array(2, $zeilen);
    }
    $offen = $nachgelesen ? array_keys($f['belegt']) : $alle;
    if ($nachgelesen && !$offen) {
        $zeilen[] = '<OK> MQTT: der Broker bestaetigt: keines der ' . $n . ' Themen unter ' . $w
           . '/ steht zurueckbehalten - nichts zu leeren.';
        return array(0, $zeilen);
    }
    $eno = 0;
    $etxt = '';
    $fp = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $eno, $etxt, 2);
    if (!$fp) {
        $zeilen[] = '<WARNING> MQTT: der UDP-Eingang des Gateways ist nicht erreichbar (Port '
           . (int) $z['udpport'] . ') - zurueckbehaltene Themen unter ' . $w
           . '/ wurden nicht geleert.';
        return array(1, $zeilen);
    }
    $zu_leeren = count($offen);
    $datagramme = 0;
    $gelaufen = 0;
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) { usleep((int) $pause_us); }
        $gelaufen = $r;
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            if (@fwrite($fp, 'retain ' . $t . ' ') !== false) { $datagramme++; }
            usleep(RK_UDP_PAUSE_US);
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = rk_mqtt_behalten_liste($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($fp);
    $zeilen[] = '<INFO> MQTT: ' . $zu_leeren . ' von ' . $n . ' Themen unter ' . $w . '/ mit leerer Nutzlast '
       . 'an den UDP-Eingang ' . (int) $z['udpport'] . ' des Gateways gesendet (' . $gelaufen
       . ' Runde(n), ' . $datagramme . ' Datagramme).';
    if ($nachgelesen && !$offen) {
        $zeilen[] = '<OK> MQTT: der Broker bestaetigt: keines der ' . $n . ' Themen steht mehr '
           . 'zurueckbehalten.';
        return array(0, $zeilen);
    }
    if ($nachgelesen) {
        $zeilen[] = '<WARNING> MQTT: ' . count($offen) . ' Themen stehen noch zurueckbehalten im Broker ('
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . '). Von Hand: mosquitto_pub -r -n -t <thema> (mit den Broker-Zugangsdaten).';
        return array(1, $zeilen);
    }
    $zeilen[] = '<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang '
       . 'verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit '
       . 'mosquitto_pub -r -n -t <thema> von Hand loeschen.';
    return array(0, $zeilen);
}

/** Die vorgemerkten frueheren Praefixe: array(praefix => array('ts', 'geleert')) (M3). */
function rk_praefix_alt_liste()
{
    $p = rk_paths();
    if ($p['home'] === '') { return array(); }
    $d = rk_json_lesen($p['datadir'] . '/mqtt_praefix_alt.json');
    return (isset($d['praefixe']) && is_array($d['praefixe'])) ? $d['praefixe'] : array();
}

/**
 * M3 (Durchgang 01.10.2026): ein gewechseltes Praefix vormerken. Der naechste
 * Lauf raeumt die zurueckbehaltenen Themen darunter ab und liest beim Broker
 * nach (rk_mqtt_nebenwege()), die Deinstallation leert es mit. Hoechstens vier
 * Eintraege; wird ein vorgemerktes Praefix wieder eingestellt, faellt es aus
 * der Liste. Bauart Bewaesserung 0.9.35 (bw_praefix_alt_merken()), hier als
 * Liste, damit zwei Wechsel vor dem naechsten Lauf keines verlieren.
 */
function rk_praefix_alt_merken($alt, $neu)
{
    $p = rk_paths();
    if ($p['home'] === '') { return false; }
    $liste = rk_praefix_alt_liste();
    unset($liste[$neu]);
    unset($liste[$alt]);
    $liste[$alt] = array('ts' => time(), 'geleert' => 0);
    while (count($liste) > 4) {
        $weg = null;
        foreach ($liste as $k => $v) {
            if (!empty($v['geleert'])) { $weg = $k; break; }
        }
        if ($weg === null) { reset($liste); $weg = key($liste); }
        unset($liste[$weg]);
    }
    if (!rk_json_schreiben($p['datadir'] . '/mqtt_praefix_alt.json', array('praefixe' => $liste))) {
        rk_log('MQTT: das alte Praefix ' . $alt . '/ liess sich nicht vormerken - seine '
            . 'zurueckbehaltenen Themen bleiben im Broker.');
        return false;
    }
    rk_log('MQTT-Praefix gewechselt: ' . $alt . '/ ist vorgemerkt; der naechste Lauf raeumt die '
        . 'zurueckbehaltenen Themen darunter ab (mit Nachlesen beim Broker).');
    return true;
}

/**
 * M3/M4 (Durchgang 01.10.2026, Entscheidung Nr. 26): Altwerte neben dem eigenen
 * Versand abraeumen - nur mit Antwort des Brokers.
 *
 * Altes Praefix: bis 0.11.13 blieben darunter nach einem Wechsel 42 retained
 * Themen stehen, auch nach der Deinstallation (gemessen, Bericht mqtt M3).
 * MQTT aus: alle 70 retained Themen blieben stehen (M4). Jetzt wird je Fall
 * EINMAL geleert und nachgelesen; der Merker haengt am Erfolg, sonst versucht
 * es der naechste Lauf wieder (eine Protokollzeile je Stunde). Solange MQTT aus
 * ist, faellt auch der Merker des Aenderungsversands weg - nach dem
 * Wiedereinschalten geht der volle Satz hinaus (M7).
 */
function rk_mqtt_nebenwege($cfg)
{
    $p = rk_paths();
    if ($p['home'] === '') { return; }
    $praefix = trim((string) $cfg['mqtt_topic'], '/');
    $liste = rk_praefix_alt_liste();
    $geaendert = false;
    foreach ($liste as $ap => $info) {
        $ap = (string) $ap;
        if ($ap === '' || $ap === $praefix || !empty($info['geleert'])) { continue; }
        list($rc, $zeilen) = rk_mqtt_leeren_kern($ap, 3, 1000000, true);
        if ($rc === 0) {
            $liste[$ap]['geleert'] = 1;
            $liste[$ap]['geleert_ts'] = time();
            $geaendert = true;
            rk_log('MQTT: altes Praefix ' . $ap . '/ abgeraeumt - ' . strip_tags(end($zeilen)));
        } else {
            rk_log_gebremst('praefix_alt_' . substr(md5($ap), 0, 8), 'MQTT: altes Praefix ' . $ap
                . '/ noch nicht abgeraeumt - ' . strip_tags(end($zeilen))
                . ' Neuer Versuch im naechsten Lauf.', 3600);
        }
    }
    if ($geaendert && !rk_json_schreiben($p['datadir'] . '/mqtt_praefix_alt.json', array('praefixe' => $liste))) {
        rk_log_gebremst('praefix_alt_merker', 'MQTT: der Merker mqtt_praefix_alt.json liess sich nicht '
            . 'fortschreiben.', 3600);
    }
    $aus_datei = $p['datadir'] . '/mqtt_aus_geleert';
    if (empty($cfg['mqtt_ein'])) {
        @unlink($p['datadir'] . '/mqtt_gesendet.json');
        $kennung = 'aus|' . $praefix;
        if (!is_file($aus_datei) || trim((string) @file_get_contents($aus_datei)) !== $kennung) {
            list($rc, $zeilen) = rk_mqtt_leeren_kern($praefix, 3, 1000000, true);
            if ($rc === 0) {
                if (@file_put_contents($aus_datei, $kennung . "\n") === strlen($kennung) + 1) {
                    rk_log('MQTT ist ausgeschaltet: ' . strip_tags(end($zeilen)));
                } else {
                    rk_log_gebremst('mqtt_aus_merker', 'MQTT ist ausgeschaltet und abgeraeumt; der Merker '
                        . basename($aus_datei) . ' liess sich nicht schreiben.', 3600);
                }
            } else {
                rk_log_gebremst('mqtt_aus_leeren', 'MQTT ist ausgeschaltet, die zurueckbehaltenen Themen '
                    . 'unter ' . $praefix . '/ sind noch nicht abgeraeumt - ' . strip_tags(end($zeilen))
                    . ' Neuer Versuch im naechsten Lauf.', 3600);
            }
        }
    } elseif (is_file($aus_datei)) {
        @unlink($aus_datei);
    }
}

/**
 * M2 (Durchgang 01.10.2026, Entscheidungen Nr. 8 und 16): welche retained
 * Themen ausgetragener Raumplaetze bekommen in diesem Lauf "-"?
 *
 * Bis 0.11.13 wurde nur ueber eingetragene Raeume gesendet; die 15 retained
 * Themen eines entfernten Raums (darunter lueften 1, schimmel 1) blieben im
 * Broker und kamen nach jedem Neustart wieder (gemessen, Bericht mqtt M2).
 * Gefragt wird der Broker; was dort mit einem anderen Wert als "-" steht,
 * bekommt "-" retained. Steht nichts mehr (oder nur "-"), entsteht der Merker
 * - nur aus der Antwort des Brokers, mit Praefix und Plaetzen in der Kennung
 * (Bauart rk_mqtt_altlast_pruefen()). Ist der Broker nicht zu fragen, gilt nur
 * der Uebergang: ein Raum, der beim letzten Lauf noch da war.
 * Rueckgabe: Themen ohne Praefix.
 */
function rk_mqtt_ausgetragen($praefix, array $paare, $alt_stand = null)
{
    $frei = array();
    for ($n = 1; $n <= RK_RAEUME; $n++) {
        if (!isset($paare['raum' . $n . '/name'])) { $frei[] = $n; }
    }
    if (!$frei) { return array(); }
    $p = rk_paths();
    $merker = $p['datadir'] . '/retain_ausgetragen_bestaetigt';
    $kennung = 'strich-bestaetigt ' . $praefix . ': ' . implode(',', $frei);
    if (is_file($merker) && trim((string) @file_get_contents($merker)) === $kennung) { return array(); }
    $felder = array();
    foreach (array_keys(rk_mqtt_themen()) as $k) {
        if (strpos($k, 'raumN/') === 0 && rk_mqtt_retain($k)) { $felder[] = substr($k, 6); }
    }
    $voll = array();
    foreach ($frei as $n) {
        foreach ($felder as $f) { $voll[] = $praefix . '/raum' . $n . '/' . $f; }
    }
    $antwort = rk_mqtt_behalten_liste($voll);
    $l = strlen($praefix) + 1;
    if ($antwort['lage'] === 'ok') {
        $zu = array();
        foreach ($antwort['werte'] as $t => $w) {
            if ($w !== '-') { $zu[] = substr($t, $l); }
        }
        if (!$zu) {
            if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
            if (@file_put_contents($merker, $kennung . "\n") !== false) {
                rk_log('MQTT: fuer die freien Raumplaetze (' . implode(',', $frei) . ') unter ' . $praefix
                    . '/ steht im Broker nichts mehr ausser "-" (vom Broker bestaetigt).');
            }
            return array();
        }
        rk_log_gebremst('ausgetragen_strich', 'MQTT: ' . count($zu) . ' zurueckbehaltene Themen '
            . 'ausgetragener Raumplaetze (' . implode(', ', array_slice($zu, 0, 4))
            . (count($zu) > 4 ? ', ...' : '') . ') bekommen "-" retained.', 3600);
        return $zu;
    }
    $zu = array();
    if (is_array($alt_stand) && isset($alt_stand['raeume']) && is_array($alt_stand['raeume'])) {
        foreach (array_keys($alt_stand['raeume']) as $nr) {
            if (!in_array((int) $nr, $frei, true)) { continue; }
            foreach ($felder as $f) { $zu[] = 'raum' . (int) $nr . '/' . $f; }
        }
    }
    if ($zu) {
        rk_log_gebremst('ausgetragen_ohne_broker', 'MQTT: ein Raum wurde ausgetragen; der Broker liess '
            . 'sich nicht befragen - seine zurueckbehaltenen Themen bekommen einmal "-" retained.', 3600);
    }
    return $zu;
}

/**
 * Die Abodatei des MQTT-Gateways (Durchgang 01.10.2026, M5).
 *
 * config/plugins/<ordner>/mqtt_subscriptions.cfg mit '<praefix>/#'. Das Plugin
 * liefert sie mit ('raumklima/#'); beim Speichern und in jedem Lauf wird sie
 * auf das geltende Praefix nachgefuehrt, nur wenn sie abweicht, und das steht
 * im Protokoll. Bis 0.11.13 gab es sie nicht, und unter Gateway V1 kam ohne
 * Handeintrag nichts am Miniserver an - die Oberflaeche nannte das selbst "die
 * haeufigste Fehlerursache ueberhaupt" (Bericht mqtt M5; Regeln/07, das
 * Gateway liest die Plugin-Datei). Bauart bw_abo_datei() (Bewaesserung 0.9.35).
 * Rueckgabe array(Pfad, traegt die Datei das Abo).
 */
function rk_abo_datei($praefix, $schreiben = false)
{
    $p = rk_paths();
    $pfad = $p['configdir'] . '/mqtt_subscriptions.cfg';
    $soll = trim((string) $praefix, '/') . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $p['home'] !== '' && $soll !== '/#' && $roh !== $soll . "\n" && is_dir($p['configdir'])) {
        if (@file_put_contents($pfad, $soll . "\n") === strlen($soll) + 1) {
            @chmod($pfad, 0644);
            rk_log('MQTT: Gateway-Abo gesetzt: ' . $soll . ' (' . basename($pfad) . ').');
            $da = true;
        } else {
            rk_log_gebremst('abo_datei', 'MQTT: die Abodatei ' . basename($pfad) . ' liess sich nicht '
                . 'schreiben - das Abo ' . $soll . ' bitte von Hand im Gateway eintragen.', 3600);
        }
    }
    return array($pfad, $da);
}

function rk_mqtt_themen()
{
    return array(
        'ok'                 => 'MQTT.OK',
        'raeume'             => 'MQTT.RAEUME',
        'lueften'            => 'MQTT.LUEFTEN',
        'schimmel'           => 'MQTT.SCHIMMEL',
        'feucht'             => 'MQTT.FEUCHT',
        'trocken'            => 'MQTT.TROCKEN',
        'ohne'               => 'MQTT.OHNE',
        'steht'              => 'MQTT.STEHT',
        'kuehlen'            => 'MQTT.KUEHLEN',
        'co2'                => 'MQTT.CO2',
        'fenster'            => 'MQTT.FENSTER',
        'alter'              => 'MQTT.ALTER',
        'aussen/t'           => 'MQTT.A_T',
        'aussen/rf'          => 'MQTT.A_RF',
        'aussen/taupunkt'    => 'MQTT.A_TAU',
        'aussen/absolut'     => 'MQTT.A_ABS',
        'raumN/name'         => 'MQTT.R_NAME',
        'raumN/ok'           => 'MQTT.R_OK',
        'raumN/t'            => 'MQTT.R_T',
        'raumN/rf'           => 'MQTT.R_RF',
        'raumN/taupunkt'     => 'MQTT.R_TAU',
        'raumN/absolut'      => 'MQTT.R_ABS',
        'raumN/ober_t'       => 'MQTT.R_OBER_T',
        'raumN/ober_rf'      => 'MQTT.R_OBER_RF',
        'raumN/lueften'      => 'MQTT.R_LUEFTEN',
        'raumN/gewinn'       => 'MQTT.R_GEWINN',
        'raumN/schimmel'     => 'MQTT.R_SCHIMMEL',
        'raumN/feucht'       => 'MQTT.R_FEUCHT',
        'raumN/trocken'      => 'MQTT.R_TROCKEN',
        'raumN/best_in'      => 'MQTT.R_BEST_IN',
        'raumN/best_std'     => 'MQTT.R_BEST_STD',
        'raumN/spread'       => 'MQTT.R_SPREAD',
        'raumN/vlmin'        => 'MQTT.R_VLMIN',
        'raumN/alter'        => 'MQTT.R_ALTER',
        'raumN/steht'        => 'MQTT.R_STEHT',
        'raumN/enth'         => 'MQTT.R_ENTH',
        'raumN/ampel'        => 'MQTT.R_AMPEL',
        'raumN/nass24'       => 'MQTT.R_NASS24',
        'raumN/nass7t'       => 'MQTT.R_NASS7T',
        'raumN/kuehlen'      => 'MQTT.R_KUEHLEN',
        'raumN/kuehlgewinn'  => 'MQTT.R_KUEHLG',
        'raumN/dauer'        => 'MQTT.R_DAUER',
        'raumN/kosten'       => 'MQTT.R_KOSTEN',
        'raumN/erfolg'       => 'MQTT.R_ERFOLG',
        'raumN/eintrag'      => 'MQTT.R_EINTRAG',
        'raumN/co2'          => 'MQTT.R_CO2',
        'raumN/co2_hoch'     => 'MQTT.R_CO2HOCH',
        'raumN/fenster'      => 'MQTT.R_FENSTER',
        'raumN/fenster_zu'   => 'MQTT.R_FENSTERZU',
        /* ---- neu in 0.11.0 ---- */
        'ts'                 => 'MQTT.TS',
        'lauf_ts'            => 'MQTT.LAUF_TS',
        'zaehler'            => 'MQTT.ZAEHLER',
        'ampellos'           => 'MQTT.AMPELLOS',
        'schwuel'            => 'MQTT.SCHWUEL',
        'zwang'              => 'MQTT.ZWANG',
        'sperre'             => 'MQTT.SPERRE',
        'vereist'            => 'MQTT.VEREIST',
        'heizfall'           => 'MQTT.HEIZFALL',
        'aussen/mittel'      => 'MQTT.A_MITTEL',
        'raumN/schwuel'      => 'MQTT.R_SCHWUEL',
        'raumN/trocknen'     => 'MQTT.R_TROCKNEN',
        'raumN/trockenrest'  => 'MQTT.R_TROCKENREST',
        'raumN/zuluft'       => 'MQTT.R_ZULUFT',
        'raumN/wrg'          => 'MQTT.R_WRG',
        'raumN/fortluft'     => 'MQTT.R_FORTLUFT',
        'raumN/vereist'      => 'MQTT.R_VEREIST',
        'raumN/ruhe'         => 'MQTT.R_RUHE',
        'raumN/zwang'        => 'MQTT.R_ZWANG',
        'raumN/trend'        => 'MQTT.R_TREND',
        'raumN/dusche'       => 'MQTT.R_DUSCHE',
        'raumN/kuehlfrei'    => 'MQTT.R_KUEHLFREI',
        'raumN/kbest_in'     => 'MQTT.R_KBESTIN',
        'raumN/kbest_std'    => 'MQTT.R_KBESTSTD',
        'raumN/sperre'       => 'MQTT.R_SPERRE',
        'raumN/co2_anstieg'  => 'MQTT.R_CO2ANSTIEG',
        'raumN/co2_erwartet' => 'MQTT.R_CO2ERWARTET',
        'raumN/co2_voll'     => 'MQTT.R_CO2VOLL',
        'raumN/co2_lw'       => 'MQTT.R_CO2LW',
        /* ---- Gruppe 3 / MQTT (0.11.21): das Lebenszeichen in Hausform ---- */
        'status/ok'          => 'MQTT.S_OK',
        'status/ts'          => 'MQTT.S_TS',
        'status/zaehler'     => 'MQTT.S_ZAEHLER',
    );
}

/**
 * Der Abo-Hinweis in der Fassung, die zum Gateway passt - an EINER Stelle.
 *
 * Der Befund vom 28.08.2026: die Verzweigung nach Gatewayversion war
 * richtig gebaut, aber der Satz MQTT.ABO_HILFE stand DARUEBER und
 * unbedingt. Gemessen an der gerenderten Seite, drei Laeufe, beide
 * PHP-Fassungen:
 *
 *     Fassung    V1-Satz   V2-Satz   ABO_HILFE
 *     1          ja        nein      ja
 *     2          nein      ja        ja        <- der Widerspruch
 *     fehlt      ja        ja        ja
 *
 * Unter Gateway V2 gibt es den Eintrag nicht, den ABO_HILFE beschreibt -
 * der Kern schaltet die Knoepfe auf der Abonnement-Seite ab. Das ist
 * woertlich der Fall, den MGiSmart am 25.08.2026 gefunden hat: an einer
 * Stelle verzweigt, an der zweiten weiter unbedingt behauptet.
 *
 * Und der Satz nennt jetzt die GEMESSENE Fassung. Ist sie nicht lesbar,
 * stehen beide Faelle da und es wird gesagt, dass sie nicht feststellbar
 * war - ein Strich ist kein Haken, muss aber als Strich erkennbar sein.
 */
function rk_abo_text()
{
    $z = rk_mqtt_zustand();
    $f = (int) $z['fassung'];
    if ($f >= 2) {
        return rk_t('MQTT.ABO_V2') . ' '
             . sprintf(rk_t('MQTT.ABO_GEMESSEN'), $f);
    }
    /* M5 (Durchgang 01.10.2026): traegt die Abodatei das Abo, ist kein
     * Handeintrag noetig, und es steht keine Pflicht da (X-6). */
    if (rk_abo_da()) {
        $c = rk_config(false);
        $abo = sprintf(rk_t('MQTT.ABO_DATEI'), 'mqtt_subscriptions.cfg',
                       rk_e(trim((string) $c['mqtt_topic'], '/') . '/#'));
        return $f === 1 ? $abo . ' ' . sprintf(rk_t('MQTT.ABO_GEMESSEN'), $f)
                        : rk_t('MQTT.ABO_UNBEKANNT') . ' ' . $abo . ' ' . rk_t('MQTT.ABO_V2');
    }
    if ($f === 1) {
        return rk_t('MQTT.ABO_PFLICHT') . ' ' . rk_t('MQTT.ABO_HILFE') . ' '
             . sprintf(rk_t('MQTT.ABO_GEMESSEN'), $f);
    }
    return rk_t('MQTT.ABO_UNBEKANNT') . ' ' . rk_t('MQTT.ABO_PFLICHT') . ' '
         . rk_t('MQTT.ABO_HILFE') . ' ' . rk_t('MQTT.ABO_V2');
}

/** Traegt die Abodatei das Abo des geltenden Praefixes? (M5) */
function rk_abo_da()
{
    $c = rk_config(false);
    list($pfad, $da) = rk_abo_datei(trim((string) $c['mqtt_topic'], '/'));
    return $da;
}

/* ==================================================================
 * Loxone-Vorlage
 *
 * Geprueefter PHP-Nachbau des LoxoneTemplateBuilder - Attributreihenfolge,
 * CRLF und der Tabulator vor den Kindelementen entsprechen dem Original.
 * Uebernommen aus LoxBerry-Plugin-APC-UPS, nur das Kuerzel getauscht.
 * ================================================================== */

function rk_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function rk_xml_virtual_in_http($kopf, $cmds)
{
    /* Gemessen am 24.08.2026 gegen die beiden massgeblichen Ausfuhren
     * (VI_Marstek Speicher und VI_Rasenmaeher, beide vom 12.08.2026). Drei
     * Dinge fehlten und sind jetzt da: die Bytefolge am Anfang, das
     * Attribut HintText - im Original steht es VOR Title - und das
     * Kindelement <Info>. Dazu die Einheit je Befehl. */
    $crlf = "\r\n";
    $o = "\xEF\xBB\xBF";
    $o .= '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . rk_x($kopf['title']) . '" ';
    $o .= 'Comment="' . rk_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . rk_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . rk_x(isset($kopf['polling']) ? $kopf['polling'] : '300') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . rk_x($c['title']) . '" ';
        $o .= 'Comment="' . rk_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . rk_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="true" ';
        $o .= 'Analog="true" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="1" ';
        $o .= 'DestValHigh="1" ';
        $o .= 'DefVal="0" ';
        $o .= 'MinVal="' . rk_x(isset($c['min']) ? $c['min'] : '-100') . '" ';
        $o .= 'MaxVal="' . rk_x(isset($c['max']) ? $c['max'] : '100') . '" ';
        /* Eine leere Einheit gibt es in keiner Ausfuhr von Loxone Config:
         * VI_Rasenmaeher 17 von 17 und VI_Marstek 7 von 7 Befehlen tragen
         * eine, auch einheitenlose Werte ('<v.0>'). Bis 0.11.7 trugen 34 von
         * 75 Befehlen Unit="". Die Feldtabelle bleibt unberuehrt - dort ist
         * die leere Spalte fuer die Oberflaeche richtig. */
        $rk_unit = isset($c['unit']) ? (string) $c['unit'] : '';
        if ($rk_unit === '') { $rk_unit = '<v.0>'; }
        $o .= 'Unit="' . rk_x($rk_unit) . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Die Felder je Raum: Kuerzel, Einheit, Grenzen, Sprachschluessel, und die
 * Einheit in der Schreibweise von Loxone.
 *
 * MinVal/MaxVal realistisch - Loxone zieht daraus die Reglergrenzen und die
 * Plausibilitaetspruefung. Die letzte Spalte wird als Attribut 'Unit' in die
 * Vorlage geschrieben; Config legt sie beim Speichern an ein
 * <Display>-Kindelement um, angekommen ist sie trotzdem.
 *
 * NEUE FELDER GEHOEREN ANS ENDE. Weiter oben eingefuegt verschoeben sie die
 * Reihenfolge in der Statuszeile.
 *
 * MaxVal ist in Loxone Config eine VALIDIERUNGSGRENZE, keine Anzeigeskala:
 * ein Wert darueber wird zum Standardwert 0 (Regeln/07, gemessen an der
 * Bewaesserung 06.09.2026). Jede Grenze wird deshalb gegen das gehalten,
 * was das Plugin RECHNEN kann. Bis 0.11.7 zu eng: RALTER 86400 (ein Raum,
 * der laenger als einen Tag schweigt, stand dann als 'eben gemessen' da),
 * TROCKENREST 240 h (Wasser / Leistung ist ungedeckelt), KOSTEN 5000 Wh
 * (Volumen bis 2000 m3, rund 26 800 Wh bei 40 K), EINTRAG 2000 g/h und
 * TROCKNEN 5000 g/h (beide wachsen mit dem Volumen).
 *
 * Durchgang 01.10.2026 (C4): auch die Temperatur- und Feuchtefelder waren
 * enger als das Rechenbare (RK_T_MIN..RK_T_MAX = -60..80 Grad). Dachboden
 * 45 Grad/60 % ergab ENTH 141,95 (Grenze 120), Bad 40/85 % ABS 43,33 (40),
 * -35 Grad lag unter T/OBERT -30, Sauna 70 Grad ueber 60 (gemessen, Bericht
 * code Nr. 4) - in Loxone jeweils 0. Jetzt: Temperaturen -60..80, VLMIN bis
 * 90 (Taupunkt plus vl_zuschlag bis 10), Abstaende -140..140, absolute
 * Feuchte 0..300, Enthalpie -70..1600 kJ/kg. Wer die Vorlage vor dem Update
 * importiert hat, importiert sie neu.
 *
 * Gruppe 3 / MQTT (0.11.21): ein FEHLENDER Wert kommt jetzt als Platzhalter (rk_feld_fehlt()) - -1 bei
 * Groessen ohne Vorzeichen (RF, ABS, OBERRF, CO2ERWARTET, CO2LW; CO2, WRG, TROCKENREST trugen schon -1),
 * -999 bei Temperaturen, Taupunkten, Abstaenden und Trends. MinVal deshalb -1 bzw. -999, wie die
 * Virtuellen Eingaenge im Musterprojekt; mit einer hoeheren Untergrenze machte Loxone aus dem Platzhalter
 * den Standardwert 0. Die Obergrenzen bleiben. Folge: ein ECHTER Wert unter -999 (TROCKNEN, CO2ANSTIEG)
 * liegt jetzt unter der Grenze - bis 0.11.20 reichten sie bis -99999 bzw. -5000.
 */
function rk_felder()
{
    return array(
        'T'        => array('C',   -999,  80, 'RK_FELD.T',        '<v.1> °C'),
        'RF'       => array('%',     -1, 100, 'RK_FELD.RF',       '<v.0> %'),
        'TAU'      => array('C',   -999,  80, 'RK_FELD.TAU',      '<v.1> °C'),
        'ABS'      => array('g/m3',  -1, 300, 'RK_FELD.ABS',      '<v.2> g/m³'),
        'OBERT'    => array('C',   -999,  80, 'RK_FELD.OBERT',    '<v.1> °C'),
        'OBERRF'   => array('%',     -1, 100, 'RK_FELD.OBERRF',   '<v.0> %'),
        'LUEFTEN'  => array('',       0,   1, 'RK_FELD.LUEFTEN',  ''),
        'GEWINN'   => array('g/m3', -999, 300, 'RK_FELD.GEWINN',  '<v.2> g/m³'),
        /* -1 heisst "keine Aussage moeglich", wie bei AMPEL. MinVal muss
         * deshalb -1 sein: mit 0 schneidet Loxone die -1 ab und zeigt
         * genau die 0, die hier vermieden werden soll. */
        'SCHIMMEL' => array('',      -1,   1, 'RK_FELD.SCHIMMEL', ''),
        'FEUCHT'   => array('',       0,   1, 'RK_FELD.FEUCHT',   ''),
        'TROCKEN'  => array('',       0,   1, 'RK_FELD.TROCKEN',  ''),
        'BESTIN'   => array('min',   -1, 2880, 'RK_FELD.BESTIN',  '<v.0> min'),
        'BESTSTD'  => array('h',     -1,  23, 'RK_FELD.BESTSTD',  '<v.0> h'),
        'SPREAD'   => array('K',   -999, 140, 'RK_FELD.SPREAD',   '<v.1> K'),
        'VLMIN'    => array('C',   -999,  90, 'RK_FELD.VLMIN',    '<v.1> °C'),
        'RALTER'   => array('s',     -1, 8640000, 'RK_FELD.RALTER', '<v.0> s'),
        'STEHT'    => array('',       0,   1, 'RK_FELD.STEHT',    ''),
        'ENTH'     => array('kJ/kg', -999, 1600, 'RK_FELD.ENTH',   '<v.1> kJ/kg'),
        /* -1 heisst "keine Aussage moeglich" - siehe rk_ampel(). MinVal
         * musste dafuer von 0 auf -1 wandern; Loxone zieht daraus die
         * Plausibilitaetsgrenze, und eine -1 unter einer Untergrenze 0
         * kaeme dort nicht an. */
        'AMPEL'    => array('',      -1,   3, 'RK_FELD.AMPEL',    ''),
        'NASS24'   => array('h',     -1,  24, 'RK_FELD.NASS24',   '<v.1> h'),
        'NASS7T'   => array('h',     -1, 168, 'RK_FELD.NASS7T',   '<v.1> h'),
        'KUEHLEN'  => array('',       0,   1, 'RK_FELD.KUEHLEN',  ''),
        'KUEHLG'   => array('K',   -999, 140, 'RK_FELD.KUEHLG',   '<v.1> K'),
        'DAUER'    => array('min',   -1,  60, 'RK_FELD.DAUER',    '<v.0> min'),
        'KOSTEN'   => array('Wh',    -1, 99999, 'RK_FELD.KOSTEN', '<v.0> Wh'),
        'ERFOLG'   => array('%',     -1, 100, 'RK_FELD.ERFOLG',   '<v.0> %'),
        'EINTRAG'  => array('g/h',   -1, 99999, 'RK_FELD.EINTRAG', '<v.0> g/h'),
        'CO2'      => array('ppm',   -1, 5000, 'RK_FELD.CO2',     '<v.0> ppm'),
        'CO2HOCH'  => array('',       0,   1, 'RK_FELD.CO2HOCH',  ''),
        'FENSTER'  => array('',      -1,   1, 'RK_FELD.FENSTER',  ''),
        'FENSTERZU' => array('',      0,   1, 'RK_FELD.FENSTERZU', ''),
        /* ---- Neu in 0.11.0. Hinten angehaengt - siehe der Satz oben. ---- */
        'SCHWUEL'  => array('',      -1,   1, 'RK_FELD.SCHWUEL',  ''),
        'TROCKNEN' => array('g/h',  -999, 99999, 'RK_FELD.TROCKNEN', '<v.0> g/h'),
        'TROCKENREST' => array('h',  -1, 99999, 'RK_FELD.TROCKENREST', '<v.1> h'),
        'ZULUFT'   => array('C',   -999,  80, 'RK_FELD.ZULUFT',   '<v.1> °C'),
        'WRG'      => array('%',     -1, 100, 'RK_FELD.WRG',      '<v.0> %'),
        'FORTLUFT' => array('C',   -999,  80, 'RK_FELD.FORTLUFT', '<v.1> °C'),
        'VEREIST'  => array('',       0,   1, 'RK_FELD.VEREIST',  ''),
        'RUHE'     => array('',      -1,   1, 'RK_FELD.RUHE',     ''),
        'ZWANG'    => array('',       0,   1, 'RK_FELD.ZWANG',    ''),
        'TREND'    => array('g/m3h', -999, 300, 'RK_FELD.TREND',  '<v.2> g/m³h'),
        'DUSCHE'   => array('',       0,   1, 'RK_FELD.DUSCHE',   ''),
        'KUEHLFREI' => array('',     -1,   1, 'RK_FELD.KUEHLFREI', ''),
        'KBESTIN'  => array('min',   -1, 2880, 'RK_FELD.KBESTIN', '<v.0> min'),
        'KBESTSTD' => array('h',     -1,  23, 'RK_FELD.KBESTSTD', '<v.0> h'),
        'SPERRE'   => array('',       0,   1, 'RK_FELD.SPERRE',   ''),
        /* ---- CO2 mit Personenzahl, 28.08.2026 ---- */
        'CO2ANSTIEG'  => array('ppm/h', -999, 5000, 'RK_FELD.CO2ANSTIEG', '<v.0> ppm/h'),
        'CO2ERWARTET' => array('ppm/h', -1, 5000, 'RK_FELD.CO2ERWARTET', '<v.0> ppm/h'),
        'CO2VOLL'  => array('min',   -1, 2880, 'RK_FELD.CO2VOLL',  '<v.0> min'),
        'CO2LW'    => array('1/h',   -1,  50, 'RK_FELD.CO2LW',     '<v.2> 1/h'),
    );
}

/**
 * Die Sammelfelder der Antwortzeile (Aussenwerte, Zaehlungen, Lebenszeichen) - Kuerzel, Einheit, Grenzen,
 * Sprachschluessel, Einheit in der Schreibweise von Loxone; Form wie rk_felder().
 *
 * Gruppe 3 / MQTT (0.11.21): bis 0.11.20 stand die Tabelle in rk_vorlage(); jetzt liest sie auch die
 * Namenstabelle (rk_mqtt_namen()). MinVal -1 an ARF/AABS und -999 an AT/ATAU/AMITTEL fuer die
 * Platzhalter eines fehlenden Werts (rk_feld_fehlt()), wie die Virtuellen Eingaenge im Musterprojekt.
 */
function rk_felder_global()
{
    return array(
        'AT'   => array('C',  -999, 80, 'RK_FELD.AT',   '<v.1> °C'),
        'ARF'  => array('%',    -1, 100, 'RK_FELD.ARF', '<v.0> %'),
        'ATAU' => array('C',  -999, 80, 'RK_FELD.ATAU', '<v.1> °C'),
        'AABS' => array('g/m3', -1, 300, 'RK_FELD.AABS', '<v.2> g/m³'),
        'NLUEFT' => array('',    0, 99, 'RK_FELD.NLUEFT', ''),
        'NSCHIMMEL' => array('', 0, 99, 'RK_FELD.NSCHIMMEL', ''),
        /* MinVal -1, nicht 0: rk_zeile() liefert -1, solange nie eine
         * Messung gelang, und Loxone schnitte das an der Untergrenze ab -
         * dort staende dann 0, also "gerade eben gemessen". Genau die
         * stille Falschaussage, fuer die 0.11.0 bei AMPEL und SCHIMMEL
         * MinVal -1 eingefuehrt hat. Und die Obergrenze deckelte das
         * Wachstum bei 24 Stunden, waehrend die README sagt, es wachse -
         * 100 Tage sind die ehrlichere Schranke. */
        'ALTER' => array('s',   -1, 8640000, 'RK_FELD.ALTER', '<v.0> s'),
        'OK'   => array('',      0, 1, 'RK_FELD.OK', ''),
        'NOHNE' => array('',     0, 99, 'RK_FELD.NOHNE', ''),
        'NSTEHT' => array('',    0, 99, 'RK_FELD.NSTEHT', ''),
        'NKUEHL' => array('',    0, 99, 'RK_FELD.NKUEHL', ''),
        'NCO2'  => array('',     0, 99, 'RK_FELD.NCO2', ''),
        'NFENSTER' => array('',  0, 99, 'RK_FELD.NFENSTER', ''),
        /* NFEUCHT und NTROCKEN standen seit jeher in der Antwortzeile und
         * gingen ueber MQTT hinaus - nur hier fehlten sie, und wer die
         * erzeugte Importdatei einlas, bekam sie deshalb nicht. Gemessen
         * am 28.08.2026 durch einen Mengenvergleich zwischen rk_zeile()
         * und dieser Liste. */
        'NFEUCHT' => array('',   0, 99, 'RK_FELD.NFEUCHT', ''),
        'NTROCKEN' => array('',  0, 99, 'RK_FELD.NTROCKEN', ''),
        /* ---- Neu in 0.11.0 ---- */
        'ZAEHLER' => array('',   0, 999, 'RK_FELD.ZAEHLER', ''),
        'TS'      => array('s',  0, 2147483647, 'RK_FELD.TS', '<v.0>'),
        'LAUFTS'  => array('s',  0, 2147483647, 'RK_FELD.LAUFTS', '<v.0>'),
        'NAMPELLOS' => array('', 0, 99, 'RK_FELD.NAMPELLOS', ''),
        'NSCHWUEL' => array('',  0, 99, 'RK_FELD.NSCHWUEL', ''),
        'NZWANG'  => array('',   0, 99, 'RK_FELD.NZWANG', ''),
        'NSPERRE' => array('',   0, 99, 'RK_FELD.NSPERRE', ''),
        'NVEREIST' => array('',  0, 99, 'RK_FELD.NVEREIST', ''),
        'HEIZFALL' => array('', -1,  1, 'RK_FELD.HEIZFALL', ''),
        'AMITTEL' => array('C', -999, 80, 'RK_FELD.AMITTEL', '<v.1> °C'),
    );
}

/**
 * Der Suchtext fuer einen virtuellen Eingang - an EINER Stelle.
 *
 * Das Semikolon gehoert dazu. Loxone nimmt die ERSTE Fundstelle, und ohne
 * Trennzeichen faende '\iR1T=' zuerst jedes laengere Feld, das auf 'R1T'
 * endet. In der heutigen Feldliste kollidiert nichts - das entscheidet aber
 * das naechste neue Feld neu, und ein falscher Treffer faellt nicht auf:
 * beide Zahlen sehen aus wie eine Temperatur. Vor jedem Feldnamen der
 * Antwortzeile steht ein Semikolon, auch vor dem ersten.
 */
function rk_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/**
 * Der Kachelname eines Vorlagenbefehls: Vorsatz und KURZER Name.
 *
 * Der Comment einer Vorlage wird in Loxone Config zum Anzeigenamen der
 * Kachel (Regeln/07, an dieser Anlage gegengeprueft). Bis 0.11.7 stand dort
 * der lange Erklaertext samt Einheit in Klammern - am Erzeugnis gemessen
 * 06.09.2026: 51 von 75 Kommentaren ueber 40 Zeichen, der laengste 127.
 * Jetzt eine eigene Liste [RK_KACHEL] mit einem Namen je Feld; der lange
 * Text bleibt in den Tabellen der Oberflaeche ([RK_FELD]). Die Einheit
 * haengt Loxone selbst an. Fehlt ein Kurzname, gilt der lange Text - lieber
 * ein langer Name als ein Sprachschluessel in der App.
 */
function rk_kachelname($vorsatz, $feldschluessel)
{
    $k = str_replace('RK_FELD.', 'RK_KACHEL.', (string) $feldschluessel);
    $kurz = rk_klartext($k);
    if ($kurz === '' || $kurz === $k) { $kurz = rk_klartext($feldschluessel); }
    /* U15 (Durchgang 01.10.2026): hoechstens 40 Zeichen (Klasse 9). Mit dem
     * Raumnamen "Schlafzimmer Eltern Nord" hatten 8 von 125 Kommentaren mehr,
     * der laengste 45 (gemessen, Bericht oberflaeche Nr. 17). Gekuerzt wird der
     * Raumteil, mit einem Auslassungszeichen; gezaehlt wird in Zeichen, nicht
     * in Byte. */
    $vorsatz = trim((string) $vorsatz);
    $platz = 40 - rk_zeichen($kurz) - 1;
    if ($vorsatz !== '' && rk_zeichen($vorsatz) > $platz) {
        $vorsatz = rtrim(rk_zeichen_kuerzen($vorsatz, max(1, $platz - 1))) . "\xE2\x80\xA6";
    }
    return trim($vorsatz . ' ' . $kurz);
}

/** Zeichen einer UTF-8-Zeichenkette - ohne mbstring. */
function rk_zeichen($s)
{
    $n = preg_match_all('/./us', (string) $s);
    return $n === false ? strlen((string) $s) : (int) $n;
}

/** Die ersten $n Zeichen einer UTF-8-Zeichenkette - ohne mbstring. */
function rk_zeichen_kuerzen($s, $n)
{
    if (preg_match('/^.{0,' . max(0, (int) $n) . '}/us', (string) $s, $m)) { return $m[0]; }
    return substr((string) $s, 0, max(0, (int) $n));
}

function rk_klartext($schluessel)
{
    return trim(strip_tags(html_entity_decode(rk_t($schluessel), ENT_QUOTES, 'UTF-8')));
}

function rk_endpunkt()
{
    $p = rk_paths();
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
    /* Eine Rueckschleife ist fuer den Miniserver keine Adresse - er fragte
     * damit sich selbst. Gemessen 06.09.2026: ueber 127.0.0.1 geoeffnet,
     * trugen Vorlage und Adresstabelle http://127.0.0.1/... Dann gilt der
     * Rechnername; ob der Miniserver ihn aufloest, sagt der Hinweis im
     * Reiter Einbindung. */
    $rk_nur_host = strtolower(preg_replace('/:\d+$/', '', trim($host, '[]')));
    if ($host === '' || $rk_nur_host === 'localhost' || $rk_nur_host === '::1'
        || strpos($rk_nur_host, '127.') === 0) {
        $host = gethostname() ?: 'loxberry';
    }
    return 'http://' . $host . '/plugins/' . $p['plugin'] . '/index.php';
}

/** Vorlage fuer den Import. Rueckgabe: array(name, inhalt) */
function rk_vorlage()
{
    $cmds = array();
    /* Die Kurznamen muessen EINDEUTIG sein. Bis 0.11.2 wurde nach zwoelf
     * Zeichen abgeschnitten, ohne nachzusehen: "Kinderzimmer Nord" und
     * "Kinderzimmer Sued" ergaben beide KINDERZIMMER, und die erzeugte
     * Vorlage trug 50 Titel doppelt. Die Werte blieben richtig - die
     * Befehlserkennung unterscheidet ;R1T= von ;R3T= -, aber in Loxone
     * Config waren die Eingaenge nicht mehr auseinanderzuhalten, und
     * beide Zahlen sehen aus wie eine Temperatur. Gemessen am 05.09.2026
     * an der erzeugten Datei: 226 Befehle, 176 verschiedene Titel.
     * Bei Gleichheit haengt die Raumnummer an - sie ist ohnehin die
     * Nummer, unter der der Raum in der Antwortzeile steht. */
    $vergeben = array();
    foreach (rk_raeume() as $nr => $r) {
        $kurz = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $r['name']));
        if ($kurz === '') { $kurz = 'RAUM' . $nr; }
        $kurz = substr($kurz, 0, 12);
        if (isset($vergeben[$kurz])) { $kurz = substr($kurz, 0, 9) . '_' . $nr; }
        $vergeben[$kurz] = true;
        foreach (rk_felder() as $feld => $info) {
            $cmds[] = array(
                'title'   => 'RK_' . $kurz . '_' . $feld,
                'comment' => rk_kachelname($r['name'], $info[3]),
                'check'   => rk_check('R' . $nr . $feld),
                'min'     => $info[1],
                'max'     => $info[2],
                'unit'    => isset($info[4]) ? $info[4] : '',
            );
        }
    }
    /* Aussen und Zusammenfassung - Gruppe 3 / MQTT (0.11.21): die Tabelle steht in rk_felder_global(),
     * dieselbe Quelle fuer die Namenstabelle. */
    foreach (rk_felder_global() as $feld => $info) {
        $cmds[] = array(
            'title'   => 'RK_' . $feld,
            'comment' => rk_kachelname('Raumklima', $info[3]),
            'check'   => rk_check($feld),
            'min'     => $info[1],
            'max'     => $info[2],
            'unit'    => isset($info[4]) ? $info[4] : '',
        );
    }
    $adresse = rk_endpunkt() . '?token=' . rk_token() . '&aktion=status';
    return array('VI_RAUMKLIMA.xml', rk_xml_virtual_in_http(array(
        'title'   => 'Raumklima',
        'address' => $adresse,
        'polling' => '300',
        'comment' => sprintf(rk_klartext('RK_XML.KOPF'), date('d.m.Y')),
    ), $cmds));
}

/**
 * Die Baustein-Liste fuer den Reiter "Einbindung in Loxone".
 *
 * Zuerst die Felder - je eines je Zeile -, danach die Bausteine. Die
 * Verweise darin ("Ausgang von #17") werden GERECHNET, nicht getippt: kommt
 * ein Feld dazu, verschoebe sich sonst jeder Verweis um eins, lautlos, denn
 * eine Zahl sieht immer richtig aus.
 *
 * Gebaut wird die Liste fuer den ERSTEN eingerichteten Raum. Fuer jeden
 * weiteren sind es dieselben Bausteine mit seiner Nummer davor - alles
 * zwoelfmal auszuschreiben hilft niemandem.
 *
 * X-10 (0.11.17): die Spalte "Eingaenge verbinden mit" in der Schreibweise von
 * Werkzeuge/leitungen_setzen.py 1.1 - "Ausgang von RK_ALTER (#2)", "I1 = #18, I2 = #19",
 * "Ausgang von #25"; bis 0.11.16 stand dort "#2 RK_ALTER", "Eingang 1: ..., Eingang 2: ...".
 *
 * Welle Bild 2 (0.11.18, Entscheidung A): so, wie das Musterprojekt die Liste in
 * Loxone Config gebaut hat - Begrenzer mit VLMIN an Min (der Baustein hat Input, Min,
 * Max, AQ; VLMIN ist die untere Grenze, nicht der Eingangswert), Abruf-Waechter als
 * Analogwertvalidierung mit der Konstante 1 an En als eigener, letzter Zeile.
 *
 * Gruppe 3 / MQTT (0.11.21, Musterprojekt/baustein_listen.txt Stand 19.10.2026): die Feldzeilen sind Virtuelle
 * Eingaenge mit dem Namen, den das MQTT-Gateway vergibt (raumklima_raum1_t ...), OK und ZAEHLER das
 * Lebenszeichen in Hausform (status_ok, status_zaehler); die Analogwertvalidierung heisst "Lebenszeichen fehlt
 * (Raumklima)" und wartet 1500 s. Neue Statuszeilen fuer -1/-999 ("< 0", "< -90").
 *
 * Welle Bild 15 (0.11.20, Hausherr 11.10.2026: Vollausstattung, ein absoluter Laie soll das Maximum leicht
 * uebernehmen koennen; Entwurf Welle 15 rk, Entscheidungen 1-13 wie empfohlen, 17.10.2026): DREI Seiten
 * wie im LoxBerry-Plugins Musterprojekt (Musterprojekt/baustein_listen.txt, Abschnitte "Raumklima" 39,
 * "Raumklima Werte" 39, "Raumklima Lueften und Kuehlen" 34 Zeilen), je mit Schritten, "Zu #" und
 * Hinweisen. Die Zeilen sind deutsch wortgleich mit der Liste; Bausteinnamen in beiden Sprachen deutsch.
 * Rueckgabe: array('seiten' => array(array('seite', 'bild', 'zeilen', 'schritte', 'zu', 'hinweise'), ...),
 * 'raum', 'nr', 'kurz'); Zeile: array(Nr, Typ, Name, Parameter, Eingaenge, Feldzeile?). Die Zellen sind
 * Klartext (index.php maskiert), Schritte, "Zu #" und Hinweise freigegebenes HTML aus der Sprachdatei.
 */
function rk_bausteine()
{
    $raeume = rk_raeume();
    $erster = $raeume ? reset($raeume) : null;
    $rn = $erster ? (int) $erster['nr'] : 1;
    $rname = $erster ? $erster['name'] : rk_t('LOX.B_RAUM_PLATZHALTER');
    $kurz = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $rname));
    if ($kurz === '') { $kurz = 'RAUM' . $rn; }
    $kurz = substr($kurz, 0, 12);

    /* Welle Bild 15 (0.11.20): {RAUM} in einem Text ist der Raumname. Kein sprintf - viele dieser
     * Texte tragen ein Prozentzeichen ("80 % Feuchte"), und sprintf laese es als Umwandlung. */
    $r = function ($s) use ($rname) { return str_replace('{RAUM}', $rname, (string) $s); };
    $t = function ($k) use ($r) { return $r(rk_t('LOX.' . $k)); };
    /* Dasselbe fuer Saetze, die die Oberflaeche ROH ausgibt (Schritte, Hinweise): der Raumname kommt
     * maskiert hinein - er stammt aus den Einstellungen. Die Tabellenzellen maskiert erst index.php. */
    $rh = function ($s) use ($rname) { return str_replace('{RAUM}', rk_e($rname), (string) $s); };
    $th = function ($k) use ($rh) { return $rh(rk_t('LOX.' . $k)); };

    /* Eine Seite: $ordnung zaehlt die Zeilen, danach erst entstehen die Zellen - so duerfen Verweise
     * auch nach vorn zeigen (Seite 1: #21 -> #38, #26 -> #34, #28 -> #39). Felder heissen wie in der
     * Antwortzeile (OK, LUEFTEN ...), Bausteine klein (sws_alt ...). */
    $platz = array();
    $titel = array();
    /* Gruppe 3 / MQTT (0.11.21): die Feldzeilen heissen wie der Virtuelle Eingang, den das MQTT-Gateway
     * vergibt (rk_mqtt_gateway_name(), Praefix aus den Einstellungen, Raum = erster eingerichteter Raum,
     * ohne Raum raum1) - bis 0.11.20 der Titel der HTTP-Vorlage RK_<RAUM>_<FELD>. OK und ZAEHLER sind
     * das Lebenszeichen in Hausform (status/ok, status/zaehler). */
    $ft = rk_feld_thema();
    $gt = rk_feld_thema_global();
    $neu_seite = function (array $ordnung, array $raumfelder) use (&$platz, &$titel, $rn, $ft, $gt) {
        $platz = array();
        $titel = array();
        foreach (array_values($ordnung) as $i => $id) {
            $platz[$id] = $i + 1;
            if (strtoupper($id) === $id) {
                $titel[$id] = in_array($id, $raumfelder, true)
                    ? rk_mqtt_gateway_name('raum' . $rn . '/' . $ft[$id]) : rk_mqtt_gateway_name($gt[$id]);
            }
        }
    };
    /* Verweise - gerechnet, nie getippt: '#n', "Ausgang von RK_... (#n)", "Ausgang E von #n". */
    $n = function ($id) use (&$platz) { return '#' . $platz[$id]; };
    $z = function ($id) use (&$platz) { return (int) $platz[$id]; };
    $vf = function ($id) use (&$platz, &$titel) {
        return sprintf(rk_t('LOX.BE_AUSGANG_VON'), $titel[$id], '#' . $platz[$id]);
    };
    $ve = function ($id) use (&$platz) { return sprintf(rk_t('LOX.BE_AUSGANG_E'), '#' . $platz[$id]); };
    $ein = function ($x) { return sprintf(rk_t('LOX.BE_EINGANG'), $x); };
    $i12 = function ($a, $b) { return sprintf(rk_t('LOX.BE_STOERUNG'), $a, $b); };
    $v = function (array $quellen) {
        $teile = array();
        foreach (array_values($quellen) as $i => $q) { $teile[] = sprintf(rk_t('LOX.BE_V'), $i + 1, $q); }
        return implode(', ', $teile);
    };
    /* Feldzeile: Typ "Virtueller Eingang (Name wie das MQTT-Gateway ihn vergibt, Plugin Raumklima)", Spalte
     * "Eingaenge" "—" - wie in Musterprojekt/baustein_listen.txt (Stand 19.10.2026, Gruppe 3 / MQTT). Bis
     * 0.11.20 "Virtueller HTTP-Eingang (Vorlage ...)", bis 0.11.19 "virtueller Eingang (aus der Vorlage)". */
    $feld = function ($id, $param) use (&$platz, &$titel) {
        return array($platz[$id], rk_t('LOX.B_FELD_MQTT'), $titel[$id], $param, rk_t('LOX.BE_STRICH'), true);
    };
    $bs = function ($id, $typ, $name, $param, $eing) use (&$platz) {
        return array($platz[$id], $typ, $name, $param, $eing, false);
    };
    $seiten = array();

    /* ================= Seite 1 "Raumklima" (40 Zeilen) =================
     * Bis 0.11.19 die einzige Liste (32 Zeilen, Nummern wie heute). Welle Bild 15 (Entwurf Welle 15 rk,
     * Entscheidungen 2-7): #21 haengt am Schwellwertschalter #38 statt direkt an SCHIMMEL, die
     * Benachrichtigung #26 an der Einschaltverzoegerung #34 (ODER #33 mit der bisher toten
     * Analogwertvalidierung #31), der Begrenzer #28 bekommt den Eingang #39 und Max 25; neu #33-#39. */
    $neu_seite(array('OK', 'ALTER', 'NOHNE', 'NSTEHT', 'LUEFTEN', 'SCHIMMEL', 'SPREAD', 'VLMIN', 'RALTER',
                     'STEHT', 'BESTIN', 'BESTSTD', 'ZAEHLER', 'NAMPELLOS', 'AMPEL', 'SPERRE', 'RUHE',
                     'sws_alt', 'sws_stumm', 'nicht_ok', 'evz_schimmel', 'oder1', 'oder2', 'oder3', 'oder4',
                     'benachr', 'merker', 'begrenzer', 'nicht_sperre', 'und', 'valid', 'konst', 'oder_gesamt',
                     'evz_stoerung', 'st_zustand', 'st_ampel', 'st_gelegenheit', 'sws_schimmel', 've_kuehl', 'evz_steht'),
               array('LUEFTEN', 'SCHIMMEL', 'SPREAD', 'VLMIN', 'RALTER', 'STEHT', 'BESTIN', 'BESTSTD',
                     'AMPEL', 'SPERRE', 'RUHE'));
    $zeilen = array(
        $feld('OK', rk_t('LOX.BF_OK')),
        $feld('ALTER', rk_t('LOX.BF_ALTER')),
        $feld('NOHNE', rk_t('LOX.BF_NOHNE')),
        $feld('NSTEHT', rk_t('LOX.BF_NSTEHT')),
        $feld('LUEFTEN', rk_t('LOX.BF_LUEFTEN')),
        $feld('SCHIMMEL', rk_t('RK_FELD.SCHIMMEL')),
        $feld('SPREAD', rk_t('LOX.BF_SPREAD')),
        $feld('VLMIN', rk_t('LOX.BF_VLMIN')),
        $feld('RALTER', rk_t('LOX.BF_RALTER')),
        $feld('STEHT', rk_t('LOX.BF_STEHT')),
        $feld('BESTIN', rk_t('LOX.BF_BESTIN')),
        $feld('BESTSTD', rk_t('LOX.BF_BESTSTD')),
        $feld('ZAEHLER', rk_t('LOX.BF_ZAEHLER')),
        $feld('NAMPELLOS', rk_t('LOX.BF_NAMPELLOS')),
        $feld('AMPEL', rk_t('LOX.BF_AMPEL')),
        $feld('SPERRE', rk_t('LOX.BF_SPERRE')),
        $feld('RUHE', rk_t('LOX.BF_RUHE')),
        $bs('sws_alt', rk_t('LOX.B_SCHWELL'), rk_t('LOX.BN_ABRUF_ALT'), rk_t('LOX.BP_ABRUF_ALT'), $vf('ALTER')),
        $bs('sws_stumm', rk_t('LOX.B_SCHWELL'), sprintf(rk_t('LOX.BN_RAUM_STUMM'), $rname),
            rk_t('LOX.BP_RAUM_STUMM'), $vf('RALTER')),
        $bs('nicht_ok', rk_t('LOX.B_NICHT'), rk_t('LOX.BN_KEINE_WERTE'), rk_t('LOX.BP_KEINE'), $vf('OK')),
        $bs('evz_schimmel', rk_t('LOX.B_EINVERZ'), sprintf(rk_t('LOX.BN_SCHIMMEL'), $rname),
            rk_t('LOX.BP_SCHIMMEL'), $ein($n('sws_schimmel'))),
        /* Regel A4 (Nachzug G2, 02.10.2026): ein ODER belegt hoechstens zwei Eingaenge; jede Zeile der
         * Kette verweist nur auf kleinere Nummern. */
        $bs('oder1', rk_t('LOX.B_ODER'), sprintf(rk_t('LOX.BN_STOERUNG_TEIL'), 1), rk_t('LOX.BP_KEINE'),
            $i12($n('sws_alt'), $n('sws_stumm'))),
        $bs('oder2', rk_t('LOX.B_ODER'), sprintf(rk_t('LOX.BN_STOERUNG_TEIL'), 2), rk_t('LOX.BP_KEINE'),
            $i12($n('oder1'), $n('nicht_ok'))),
        $bs('oder3', rk_t('LOX.B_ODER'), sprintf(rk_t('LOX.BN_STOERUNG_TEIL'), 3), rk_t('LOX.BP_KEINE'),
            $i12($n('oder2'), $n('evz_schimmel'))),
        $bs('oder4', rk_t('LOX.B_ODER'), rk_t('LOX.BN_STOERUNG'), rk_t('LOX.BP_KEINE'),
            $i12($n('oder3'), $n('evz_steht'))),     // 0.11.26: ueber die Einschaltverzoegerung, siehe evz_steht
        $bs('benachr', rk_t('LOX.B_BENACHR'), rk_t('LOX.BN_MELDUNG'), $t('BP_BENACHR'), $ein($n('evz_stoerung'))),
        $bs('merker', rk_t('LOX.B_MERKER'), sprintf(rk_t('LOX.BN_LUEFTEN'), $rname), rk_t('LOX.BP_KEINE'),
            $vf('LUEFTEN')),
        $bs('begrenzer', rk_t('LOX.B_BEGRENZER'), sprintf(rk_t('LOX.BN_VLMIN'), $rname), rk_t('LOX.BP_VLMIN'),
            sprintf(rk_t('LOX.BE_BEGRENZER'), $n('ve_kuehl'), $vf('VLMIN'))),
        $bs('nicht_sperre', rk_t('LOX.B_NICHT'), sprintf(rk_t('LOX.BN_SPERRE'), $rname), rk_t('LOX.BP_KEINE'),
            $vf('SPERRE')),
        $bs('und', rk_t('LOX.B_UND'), sprintf(rk_t('LOX.BN_FREIGABE'), $rname), rk_t('LOX.BP_FREIGABE'),
            sprintf(rk_t('LOX.BE_FREIGABE'), $vf('LUEFTEN'), $n('nicht_sperre'))),
        $bs('valid', rk_t('LOX.B_VALIDIERUNG'), rk_t('LOX.BN_ZAEHLER_STEHT'), rk_t('LOX.BP_ZAEHLER'),
            sprintf(rk_t('LOX.BE_VALIDIERUNG'), $vf('ZAEHLER'), $n('konst'))),
        /* neu in 0.11.18: die Konstante 1 an En von "Abruf steht" */
        $bs('konst', rk_t('LOX.B_KONSTANTE'), rk_t('LOX.BN_KONSTANTE'), rk_t('LOX.BP_KONSTANTE'), '–'),
        /* ---- neu in 0.11.20 (Welle Bild 15) ---- */
        $bs('oder_gesamt', rk_t('LOX.B_ODER'), rk_t('LOX.BN_STOERUNG_GESAMT'),
            sprintf(rk_t('LOX.BP_STOERUNG_GESAMT'), $n('oder4'), $n('valid')), $i12($n('oder4'), $ve('valid'))),
        $bs('evz_stoerung', rk_t('LOX.B_EINVERZ'), rk_t('LOX.BN_STOERUNG_BEST'),
            rk_t('LOX.BP_STOERUNG_BEST'), $ein($n('oder_gesamt'))),
        $bs('st_zustand', rk_t('LOX.B_STATUS'), $t('BN_ZUSTAND'), $t('BP_ZUSTAND'),
            $v(array($n('OK'), $n('ALTER'), $n('NOHNE'), $n('NSTEHT'), $ve('valid'), $n('RALTER'), $n('STEHT'),
                     $n('NAMPELLOS')))),
        $bs('st_ampel', rk_t('LOX.B_STATUS'), $t('BN_AMPEL'), sprintf(rk_t('LOX.BP_AMPEL'), '%'),
            $v(array($n('AMPEL'), $n('SPREAD'), $n('evz_schimmel')))),
        $bs('st_gelegenheit', rk_t('LOX.B_STATUS'), $t('BN_GELEGENHEIT'), $t('BP_GELEGENHEIT'),
            $v(array($n('LUEFTEN'), $n('SPERRE'), $n('RUHE'), $n('BESTIN'), $n('BESTSTD')))),
        $bs('sws_schimmel', rk_t('LOX.B_SCHWELL'), $t('BN_SCHIMMEL_ERKANNT'), $t('BP_SCHIMMEL_ERKANNT'),
            $ein($n('SCHIMMEL'))),
        $bs('ve_kuehl', rk_t('LOX.B_SCHIEBER'), $t('BN_KUEHLVORLAUF'),
            sprintf(rk_t('LOX.BP_KUEHLVORLAUF'), $n('begrenzer')), rk_t('LOX.BE_STRICH')),
        /* 0.11.26: eine Stunde gleiche Werte ist im ruhigen Haus normal; erst 24 Stunden gehen an die Stoerung (wie Hauswelle 11, OnDelay 86400 s). */
        $bs('evz_steht', rk_t('LOX.B_EINVERZ'), sprintf(rk_t('LOX.BN_STEHT_LANGE'), $rname), rk_t('LOX.BP_STEHT_LANGE'), $ein($vf('STEHT'))),
    );
    $seiten[] = array(
        'seite' => 'Raumklima', 'bild' => 'einbindung_loxone.png', 'zeilen' => $zeilen,
        /* Im Musterprojekt liegt diese Liste auf zwei Config-Seiten; das zweite Bild zeigt "Raumklima 2"
         * (Nr. 5, 8, 11, 12, 16, 17, 27-30, 37, 39). */
        'bild2' => 'einbindung_loxone_2.png', 'seite2' => 'Raumklima 2',
        'schritte' => array(
            $th('S1_SCHRITT1'), $th('S1_SCHRITT2'),
            sprintf(rk_t('LOX.S1_SCHRITT3'), $z('RUHE'), $z('konst')),
            sprintf(rk_t('LOX.S1_SCHRITT4'), $z('evz_stoerung')),
            sprintf(rk_t('LOX.S1_SCHRITT5'), $z('begrenzer'), $z('ve_kuehl')),
            $rh(sprintf(rk_t('LOX.S1_SCHRITT6'), $z('begrenzer'), $z('valid'))),
            $rh(sprintf(rk_t('LOX.S1_SCHRITT7'), rk_e($titel['ZAEHLER']))),
        ),
        'zu' => array(
            array($n('sws_alt'), rk_t('LOX.ZU_ABRUF_ALT')),
            array($n('sws_alt') . ', ' . $n('sws_stumm') . ', ' . $n('evz_stoerung'),
                  sprintf(rk_t('LOX.ZU_IMPULS'), $n('evz_stoerung'))),
            array($n('evz_schimmel'), rk_t('LOX.ZU_SCHIMMEL')),
            array($n('evz_steht'), rk_t('LOX.ZU_STEHT_LANGE')),
            array($n('oder1') . '–' . $n('oder4') . ', ' . $n('oder_gesamt'),
                  sprintf(rk_t('LOX.ZU_ODER'), $n('oder_gesamt'))),
            array($n('benachr'), sprintf(rk_t('LOX.ZU_BENACHR'), $n('evz_stoerung'))),
            array($n('merker'), rk_t('LOX.ZU_MERKER')),
            array($n('begrenzer'), sprintf(rk_t('LOX.ZU_VLMIN'), $n('ve_kuehl'))),
            array($n('und'), rk_t('LOX.ZU_FREIGABE')),
            array($n('valid'), rk_t('LOX.ZU_ZAEHLER')),
            array($n('valid') . ', ' . $n('oder_gesamt'), sprintf(rk_t('LOX.ZU_STEHT'), $n('oder_gesamt'))),
            array($n('konst'), rk_t('LOX.ZU_KONSTANTE')),
            array($n('sws_schimmel'), rk_t('LOX.ZU_MINUS1')),
        ),
        'hinweise' => array(
            rk_t('LOX.S1_H_MELDUNG'),
            sprintf(rk_t('LOX.S1_H_UMBAU'), $z('SCHIMMEL'), $z('evz_schimmel'), $z('oder4'), $z('benachr'),
                    $z('begrenzer'), $z('oder_gesamt')),
            sprintf(rk_t('LOX.WEITERE_RAEUME'), $rn),
            rk_t('LOX.S1_H_HTTP'),
            rk_t('LOX.S1_H_GRENZE'),
        ),
    );

    /* ================= Seite 2 "Raumklima Werte" (39 Zeilen) ================= */
    $neu_seite(array('T', 'RF', 'TAU', 'ABS', 'OBERT', 'OBERRF', 'ENTH', 'SCHWUEL', 'FEUCHT', 'TROCKEN', 'TREND',
                     'DUSCHE', 'NASS24', 'NASS7T', 'GEWINN', 'ERFOLG', 'EINTRAG', 'AT', 'ARF', 'ATAU', 'AABS',
                     'AMITTEL', 'HEIZFALL', 'NLUEFT', 'NSCHIMMEL', 'NFEUCHT', 'NTROCKEN', 'NCO2', 'NFENSTER',
                     'NKUEHL', 'NVEREIST', 'st_raumluft', 'st_flaeche', 'st_bilanz', 'st_aussen', 'st_haus',
                     'oder_korridor', 'evz_korridor', 'benachr_korridor'),
               array('T', 'RF', 'TAU', 'ABS', 'OBERT', 'OBERRF', 'ENTH', 'SCHWUEL', 'FEUCHT', 'TROCKEN', 'TREND',
                     'DUSCHE', 'NASS24', 'NASS7T', 'GEWINN', 'ERFOLG', 'EINTRAG'));
    $zeilen = array();
    foreach (array('T', 'RF', 'TAU', 'ABS', 'OBERT', 'OBERRF', 'ENTH', 'SCHWUEL', 'FEUCHT', 'TROCKEN', 'TREND',
                   'DUSCHE', 'NASS24', 'NASS7T', 'GEWINN', 'ERFOLG', 'EINTRAG', 'AT', 'ARF', 'ATAU', 'AABS',
                   'AMITTEL', 'HEIZFALL', 'NLUEFT', 'NSCHIMMEL', 'NFEUCHT', 'NTROCKEN', 'NCO2', 'NFENSTER',
                   'NKUEHL', 'NVEREIST') as $f) {
        $zeilen[] = $feld($f, rk_t('LOX.BF_' . $f));
    }
    $zeilen[] = $bs('st_raumluft', rk_t('LOX.B_STATUS'), $t('BN_RAUMLUFT'), $t('BP_RAUMLUFT'),
                    $v(array($n('T'), $n('RF'), $n('TAU'), $n('ABS'), $n('FEUCHT'), $n('TROCKEN'), $n('SCHWUEL'),
                             $n('ENTH'))));
    $zeilen[] = $bs('st_flaeche', rk_t('LOX.B_STATUS'), $t('BN_FLAECHE'), $t('BP_FLAECHE'),
                    $v(array($n('OBERT'), $n('OBERRF'), $n('NASS24'), $n('NASS7T'))));
    $zeilen[] = $bs('st_bilanz', rk_t('LOX.B_STATUS'), $t('BN_BILANZ'), $t('BP_BILANZ'),
                    $v(array($n('GEWINN'), $n('TREND'), $n('DUSCHE'), $n('EINTRAG'), $n('ERFOLG'))));
    $zeilen[] = $bs('st_aussen', rk_t('LOX.B_STATUS'), $t('BN_AUSSEN'), $t('BP_AUSSEN'),
                    $v(array($n('AT'), $n('ARF'), $n('ATAU'), $n('AABS'), $n('AMITTEL'), $n('HEIZFALL'))));
    $zeilen[] = $bs('st_haus', rk_t('LOX.B_STATUS'), $t('BN_HAUS'), $t('BP_HAUS'),
                    $v(array($n('NLUEFT'), $n('NSCHIMMEL'), $n('NFEUCHT'), $n('NTROCKEN'), $n('NCO2'),
                             $n('NFENSTER'), $n('NKUEHL'), $n('NVEREIST'))));
    $zeilen[] = $bs('oder_korridor', rk_t('LOX.B_ODER'), $t('BN_KORRIDOR_ODER'), $t('BP_KORRIDOR_ODER'),
                    $i12($n('FEUCHT'), $n('TROCKEN')));
    $zeilen[] = $bs('evz_korridor', rk_t('LOX.B_EINVERZ'), $t('BN_KORRIDOR_EVZ'), $t('BP_KORRIDOR_EVZ'),
                    $ein($n('oder_korridor')));
    $zeilen[] = $bs('benachr_korridor', rk_t('LOX.B_BENACHRICHTIGUNG'), $t('BN_KORRIDOR'), $t('BP_KORRIDOR'),
                    $ein($n('evz_korridor')));
    $seiten[] = array(
        'seite' => 'Raumklima Werte', 'bild' => 'einbindung_loxone_werte.png', 'zeilen' => $zeilen,
        'schritte' => array(
            $th('S2_SCHRITT1'),
            sprintf(rk_t('LOX.S2_SCHRITT2'), $z('NVEREIST'), $z('T'), $z('RF'), $z('ABS'), $z('OBERRF')),
            $th('S2_SCHRITT3'), $th('S2_SCHRITT4'), $th('S2_SCHRITT5'),
        ),
        'zu' => array(
            array($n('oder_korridor') . ', ' . $n('evz_korridor'), rk_t('LOX.ZU_KORRIDOR')),
        ),
        'hinweise' => array(rk_t('LOX.S2_H_STRICH'), rk_t('LOX.S2_H_KORRIDOR'), rk_t('LOX.S2_H_HAUS')),
    );

    /* ================= Seite 3 "Raumklima Luften und Kuehlen" (34 Zeilen) ================= */
    $felder3 = array('LUEFTEN', 'DAUER', 'KOSTEN', 'ZWANG', 'FENSTER', 'FENSTERZU', 'CO2', 'CO2HOCH', 'CO2ANSTIEG',
                     'CO2ERWARTET', 'CO2VOLL', 'CO2LW', 'KUEHLEN', 'KUEHLG', 'KUEHLFREI', 'KBESTIN', 'KBESTSTD',
                     'ZULUFT', 'WRG', 'FORTLUFT', 'VEREIST', 'TROCKNEN', 'TROCKENREST');
    $neu_seite(array_merge($felder3, array('st_empfehlung', 'st_co2', 'st_kuehlen', 'st_anlage', 'st_waesche',
                     'evz_fenster', 'benachr_fenster', 'evz_vereist', 'benachr_vereist', 'sws_kuehl', 'evz_kuehl')),
               $felder3);
    $zeilen = array();
    foreach ($felder3 as $f) {
        /* LUEFTEN steht schon auf Seite 1 - hier als weitere Instanz, mit eigenem Text. */
        $zeilen[] = $feld($f, rk_t($f === 'LUEFTEN' ? 'LOX.BF_LUEFTEN_S3' : 'LOX.BF_' . $f));
    }
    $zeilen[] = $bs('st_empfehlung', rk_t('LOX.B_STATUS'), $t('BN_EMPFEHLUNG'), $t('BP_EMPFEHLUNG'),
                    $v(array($n('LUEFTEN'), $n('DAUER'), $n('KOSTEN'), $n('ZWANG'), $n('FENSTER'), $n('FENSTERZU'))));
    $zeilen[] = $bs('st_co2', rk_t('LOX.B_STATUS'), $t('BN_CO2'), $t('BP_CO2'),
                    $v(array($n('CO2'), $n('CO2HOCH'), $n('CO2ANSTIEG'), $n('CO2ERWARTET'), $n('CO2VOLL'),
                             $n('CO2LW'))));
    $zeilen[] = $bs('st_kuehlen', rk_t('LOX.B_STATUS'), $t('BN_KUEHLEN'), $t('BP_KUEHLEN'),
                    $v(array($n('KUEHLEN'), $n('KUEHLG'), $n('KUEHLFREI'), $n('KBESTIN'), $n('KBESTSTD'))));
    $zeilen[] = $bs('st_anlage', rk_t('LOX.B_STATUS'), $t('BN_ANLAGE'), $t('BP_ANLAGE'),
                    $v(array($n('ZULUFT'), $n('WRG'), $n('FORTLUFT'), $n('VEREIST'))));
    $zeilen[] = $bs('st_waesche', rk_t('LOX.B_STATUS'), $t('BN_WAESCHE'), $t('BP_WAESCHE'),
                    $v(array($n('TROCKNEN'), $n('TROCKENREST'))));
    $zeilen[] = $bs('evz_fenster', rk_t('LOX.B_EINVERZ'), $t('BN_FENSTER_EVZ'), $t('BP_FENSTER_EVZ'),
                    $ein($n('FENSTERZU')));
    $zeilen[] = $bs('benachr_fenster', rk_t('LOX.B_BENACHRICHTIGUNG'), $t('BN_FENSTER_MELD'), $t('BP_FENSTER_MELD'),
                    $ein($n('evz_fenster')));
    $zeilen[] = $bs('evz_vereist', rk_t('LOX.B_EINVERZ'), $t('BN_VEREIST_EVZ'), $t('BP_VEREIST_EVZ'),
                    $ein($n('VEREIST')));
    $zeilen[] = $bs('benachr_vereist', rk_t('LOX.B_BENACHRICHTIGUNG'), $t('BN_VEREIST_MELD'), $t('BP_VEREIST_MELD'),
                    $ein($n('evz_vereist')));
    $zeilen[] = $bs('sws_kuehl', rk_t('LOX.B_SCHWELL'), $t('BN_KUEHLFREI_SWS'), $t('BP_KUEHLFREI_SWS'),
                    $ein($n('KUEHLFREI')));
    $zeilen[] = $bs('evz_kuehl', rk_t('LOX.B_EINVERZ'), $t('BN_KUEHLFREI_EVZ'),
                    sprintf(rk_t('LOX.BP_KUEHLFREI_EVZ'), $n('sws_kuehl')), $ein($n('sws_kuehl')));
    $seiten[] = array(
        'seite' => 'Raumklima Lüften und Kühlen', 'bild' => 'einbindung_loxone_lueften_kuehlen.png',
        'zeilen' => $zeilen,
        'schritte' => array(
            $th('S3_SCHRITT1'),
            sprintf(rk_t('LOX.S3_SCHRITT2'), count($felder3), $titel['LUEFTEN'], $titel['CO2']),
            $th('S3_SCHRITT3'), $th('S3_SCHRITT4'), $th('S3_SCHRITT5'),
        ),
        'zu' => array(
            array($n('evz_fenster'), rk_t('LOX.ZU_FENSTER')),
            array($n('sws_kuehl'), rk_t('LOX.ZU_MINUS1')),
            array($n('evz_kuehl'), rk_t('LOX.ZU_KUEHL_IMPULS')),
        ),
        'hinweise' => array(
            sprintf(rk_t('LOX.S3_H_FREIGABE'), $z('evz_kuehl')),
            rk_t('LOX.S3_H_FENSTERKONTAKT'),
            rk_t('LOX.S3_H_CO2'),
            rk_t('LOX.ANSAGE_KEIN_BAUSTEIN'),
        ),
    );

    return array('seiten' => $seiten, 'raum' => $rname, 'nr' => $rn, 'kurz' => $kurz);
}

/** Die Statuszeile fuer den Miniserver. */
function rk_zeile($stand)
{
    /* C1/C2 (Durchgang 01.10.2026): OK und RALTER zur Lesezeit - siehe
     * rk_stand_lesezeit(). Mehrfach angewandt aendert sich nichts. */
    $stand = rk_stand_lesezeit($stand);
    /* Neue Felder haengen HINTEN an. Sie in die Mitte zu setzen verschoebe
     * die Reihenfolge der bestehenden - und jede beim Anwender eingetragene
     * Befehlserkennung zeigte danach auf einen anderen Wert. */
    $o = sprintf("RAUMKLIMA;OK=%d;NLUEFT=%d;NSCHIMMEL=%d;NFEUCHT=%d;NTROCKEN=%d"
        . ";ALTER=%d;NOHNE=%d;NSTEHT=%d;NKUEHL=%d;NCO2=%d;NFENSTER=%d",
        isset($stand['ok']) ? (int) $stand['ok'] : 0,
        isset($stand['lueften_n']) ? (int) $stand['lueften_n'] : 0,
        isset($stand['schimmel_n']) ? (int) $stand['schimmel_n'] : 0,
        isset($stand['feucht_n']) ? (int) $stand['feucht_n'] : 0,
        isset($stand['trocken_n']) ? (int) $stand['trocken_n'] : 0,
        (int) $stand['alter'],
        isset($stand['ohne_n']) ? (int) $stand['ohne_n'] : 0,
        isset($stand['steht_n']) ? (int) $stand['steht_n'] : 0,
        isset($stand['kuehl_n']) ? (int) $stand['kuehl_n'] : 0,
        isset($stand['co2_n']) ? (int) $stand['co2_n'] : 0,
        isset($stand['fenster_n']) ? (int) $stand['fenster_n'] : 0);
    /* Gruppe 3 / MQTT (0.11.21): ein fehlender Wert kommt als Platzhalter statt als Strich - -1 bei
     * Groessen ohne Vorzeichen, -999 bei Temperaturen, Taupunkten, Abstaenden und Trends; dieselbe Liste
     * wie ueber MQTT (rk_feld_fehlt()). Bis 0.11.20 stand dort "-", und Loxone behielt den letzten Wert.
     * Ein Feld ohne Platzhalter traegt weiter den Strich (heute keines - alle anderen sind nie null). */
    $fehlt = rk_feld_fehlt();
    $w = function ($v, $feld = '') use ($fehlt) {
        if ($v === null || !is_numeric($v)) { return isset($fehlt[$feld]) ? (string) $fehlt[$feld] : '-'; }
        return (string) (0 + rk_feld_begrenzt($feld, $v));
    };
    $a = rk_aussen_werte($stand);
    $o .= ';AT=' . $w($a['t'], 'aussen/t');
    $o .= ';ARF=' . $w($a['rf'], 'aussen/rf');
    $o .= ';ATAU=' . $w($a['taupunkt'], 'aussen/taupunkt');
    $o .= ';AABS=' . $w($a['absolut'], 'aussen/absolut');
    /* ---- Neu in 0.11.0, HINTEN angehaengt ----
     * ZAEHLER und TS sind das Lebenszeichen: ALTER allein kann einen toten
     * Cron nicht anzeigen, wenn niemand mehr fragt. Ueber HTTP fragt der
     * Miniserver zwar selbst, und ALTER wird zur Lesezeit gerechnet - aber
     * ein Zaehler, der stehenbleibt, ist die eindeutigere Aussage, und die
     * Hausregel verlangt alle drei. */
    $o .= ';ZAEHLER=' . (isset($stand['zaehler']) ? (int) $stand['zaehler'] : 0);
    $o .= ';TS=' . (isset($stand['ts']) ? (int) $stand['ts'] : 0);
    $o .= ';LAUFTS=' . (isset($stand['lauf_ts']) ? (int) $stand['lauf_ts'] : 0);
    $o .= ';NAMPELLOS=' . (isset($stand['ampellos_n']) ? (int) $stand['ampellos_n'] : 0);
    $o .= ';NSCHWUEL=' . (isset($stand['schwuel_n']) ? (int) $stand['schwuel_n'] : 0);
    $o .= ';NZWANG=' . (isset($stand['zwang_n']) ? (int) $stand['zwang_n'] : 0);
    $o .= ';NSPERRE=' . (isset($stand['sperre_n']) ? (int) $stand['sperre_n'] : 0);
    $o .= ';NVEREIST=' . (isset($stand['vereist_n']) ? (int) $stand['vereist_n'] : 0);
    $o .= ';HEIZFALL=' . (isset($stand['heizfall']) ? (int) $stand['heizfall'] : -1);
    $o .= ';AMITTEL=' . $w(isset($stand['aussen_mittel']) ? $stand['aussen_mittel'] : null, 'aussen/mittel');
    $o .= "\n";

    foreach ((array) (isset($stand['raeume']) ? $stand['raeume'] : array()) as $nr => $e) {
        $t = array();
        /* Gruppe 3 / MQTT (0.11.21): die Zuordnung Feld -> Thema an EINER Stelle (rk_feld_thema()),
         * dieselbe fuer die Namenstabelle; Reihenfolge wie bisher. */
        $paare = rk_feld_thema();
        foreach ($paare as $kurz => $feld) {
            $t[] = 'R' . (int) $nr . $kurz . '=' . $w(isset($e[$feld]) ? $e[$feld] : null, $feld);
        }
        $o .= 'RAUM' . (int) $nr . ';' . implode(';', $t) . "\n";
    }
    return $o;
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch.
 * ================================================================== */

function rk_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

function rk_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Dieselbe Wurzelregel wie rk_paths(): Umgebung, dann Suche, danach
         * nichts. Bis 0.11.10 stand hier der fest verdrahtete Systempfad als
         * dritte Stufe, und ohne Wurzel hiess der Pfad
         * '' . '/templates/plugins/html/lang' - ab der Laufwerkswurzel; was
         * dort lag, galt vor den eigenen Sprachdateien (in WSL gemessen,
         * Pruefung-Raumklima-0.11.11, Fall T1). Die Wurzel kommt aus
         * rk_paths(), damit ein Archiv unter einer echten Wurzel auch hier im
         * eigenen Ordner bleibt. */
        $home = rk_paths()['home'];
        /* 0.11.40 (fremder Pruefer A6): der Ordnername aus rk_paths() wie ueberall sonst (LBPPLUGINDIR vor dem
         * Ablageort). Bis 0.11.39 stand hier basename(dirname(__FILE__)): mit LBPPLUGINDIR und einer Bibliothek in
         * einem anders benannten Ordner las rk_t() die Sprachdateien eines anderen Baums als rk_paths(). */
        $ordner = rk_paths()['plugin'];
        $pfad = $home !== '' ? $home . '/templates/plugins/' . $ordner . '/lang' : '';
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . rk_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $wv) { $texte[$ab][$s] = trim((string) $wv, '"'); }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : $schluessel;
}


/**
 * 0.11.36: "Einstellungen sichern" und "Einstellungen zurueckspielen" ueber das
 * gemeinsame Sicherungsmodul (Abschrift webfrontend/html/sicherung.php von
 * Werkzeuge/gemeinsam/sicherung.php, Auftrag des Hausherrn 12.11.2026). Lesen,
 * Pruefen und Zurueckspielen macht das Modul; bis 0.11.35 stand hier eine eigene
 * Schleife (rk_sicherung_lesen()): ein unbekannter Schluessel oben, in einem Raum,
 * in der Sprachausgabe oder in den Zugangsdaten wies die ganze Datei ab, und eine
 * Datei mit dem Kennzeichen eines anderen Plugins oder ganz ohne Kennzeichen wurde
 * gelesen wie eine eigene (gemessen 14.11.2026 an 0.11.35 mit
 * Werkzeuge/sicherung_pruefstand.py --profil ist, Klasse A).
 *
 * Seither: das Kennzeichen _plugin = 'raumklima' (seit 0.11.0 im Kopf jeder
 * Sicherung, bis 0.11.35 nicht gelesen) muss stimmen, sonst wird die Datei als
 * Ganzes abgewiesen; unbekannte Schluessel oben, in den Raeumen, in der
 * Sprachausgabe und in den Zugangsdaten werden verworfen und mit Namen gemeldet;
 * ein leerer Wert ueberschreibt keinen bestehenden; eine halb gueltige Datei
 * aendert nichts, alle Beanstandungen werden gesammelt.
 *
 * Wie bisher: jeder Wert geht durch rk_wert_pruefen() (dieselben Regeln wie im
 * Formular, rk_wert_regeln() und rk_raum_regeln()) und wird in deren Normalform
 * uebernommen ('wandeln'); die Sprachausgabe durch ansage_wert_pruefen(), eine
 * Datei mit Sprechtoken wird abgewiesen, die geltenden Sprechtoken bleiben; die
 * Ruhezeit der Ansagen und die Kuehlfreigabe werden ueber zwei Felder geprueft
 * (rk_sicherung_quer()). Die Zugangsdaten der Sensorquelle stehen nur mit dem
 * Haken beim Sichern im Block "zugang" und gehen beim Zurueckspielen nach
 * geheim.json (0600), nie in raumklima.json (Teil "zugang"). Der Vermerk
 * ansage_token_herkunft kommt nie aus einer Datei ('nie_aus_datei').
 *
 * $mit_zugang: nur fuer den Kopf (_hinweis, _zugangsdaten) beim Sichern.
 */
function rk_sicherung_beschreibung($mit_zugang = false)
{
    /* Die Sprachausgabe: alle Felder des Blocks und die Sprechtoken (die nie in einer
     * Sicherung stehen). Fehlt ein Feld in der Datei (Sicherung einer frueheren Fassung),
     * bleibt der geltende Wert - wie bis 0.11.35 ("Block der Datei + geltender Block"),
     * jetzt mit Namen in der Meldung. Die Sprechtoken nicht: sie fehlen in jeder Sicherung
     * und bleiben ueber rk_sicherung_vorbereiten(). */
    $werk = array_keys(ansage_werk_block());
    $tts_knoten = array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))
                                   + array('fehlt' => 'behalten'));
    foreach (array_diff($werk, ansage_geheim()) as $n) {
        if (!isset($tts_knoten[$n])) { $tts_knoten[$n] = array('art' => 'wert', 'fehlt' => 'behalten'); }
    }
    $schluessel = array(
        'tts' => sicherung_block(array_merge($werk, ansage_geheim()), $tts_knoten)
                 + array(
                     'sichern' => 'ansage_sicherung_bereinigen',
                     'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                         /* Eine Sicherung dieses Plugins traegt nie ein Sprechtoken - traegt die Datei eines,
                          * wird sie abgewiesen. Gemessen am Block der DATEI, denn Regel 3 des Moduls setzt ein
                          * leeres Feld vorher auf den geltenden Wert. */
                         $tm = ansage_sicherung_mangel($roh);
                         if ($tm) { return sprintf(rk_t('EINST.SICH_TTS_TOKEN'), implode(', ', $tm)); }
                         $g = '';
                         if (!is_array($w) || ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, rk_ansage_modi()) === null) {
                             return sprintf(rk_t('EINST.SICH_TTS'), ansage_kennung_text($g, rk_ansage_k()));
                         }
                         return '';
                     },
                     'wandeln' => function ($w) {
                         $g = '';
                         return ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, rk_ansage_modi());
                     }),
        'meldung' => meld_sicherung_knoten(rk_meld_anlaesse(), rk_meld_k()),     // 0.11.45
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'rk_t')),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben()))
                 + array(
                     'pruefen' => function ($w) {
                         $g = '';
                         if (ansage_regeln_wert($w, $g) === null) {
                             return sprintf(rk_t('EINST.SICH_WERT'), 'ansage_regeln', rk_sicherung_wert_text('ansage_regeln', $w),
                                            ansage_kennung_text($g !== '' ? $g : 'M_R_BLOCK', rk_ansage_k()));
                         }
                         return '';
                     },
                     'wandeln' => function ($w) {
                         $g = '';
                         return ansage_regeln_wert($w, $g);
                     }),
        /* Die Raeume: Felder wie rk_raum_vorgabe(); ohne Zuordnungsschluessel (die Nummer ist der Platz in
         * der Tabelle), Regel 3 greift in den Raeumen deshalb nicht (Regeln/05). */
        'raeume' => sicherung_liste(array_keys(rk_raum_vorgabe())),
        'zugang' => sicherung_block(array('benutzer', 'passwort')),
    );
    /* Normalform wie im Formular: der Wert, den rk_wert_pruefen() zurueckgibt (je Schluessel eine Funktion). */
    foreach (array_keys(rk_wert_regeln()) as $k) {
        if ($k === 'zugang') { continue; }
        if (!isset($schluessel[$k])) { $schluessel[$k] = array(); }
        $schluessel[$k]['wandeln'] = function ($w) use ($k) {
            $e = rk_wert_pruefen($k, $w);
            return $e[0];
        };
    }
    foreach (rk_sicherung_spaete_schluessel() as $s) {
        if (!isset($schluessel[$s])) { $schluessel[$s] = array(); }
        $schluessel[$s]['fehlt'] = 'behalten';
    }
    $mit = (bool) $mit_zugang;
    return array(
        'kennzeichen' => 'raumklima',
        /* Der Kopftext wie bis 0.11.35: er sagt, was wirklich in der Datei steht. */
        'hinweis' => 'Sicherung des LoxBerry-Plugins Raumklima. Sie enthaelt das'
            . ' Aktionstoken dieser Anlage'
            . ($mit ? ' UND Benutzername und Passwort der Sensorquelle.'
                    : '. Zugangsdaten der Sensorquelle sind NICHT enthalten.')
            . ' Wie ein Passwort behandeln. Die Sprechtoken der Sprachausgabe sind nie enthalten.',
        'kopf' => array('_zugangsdaten' => $mit ? 'ja' : 'nein'),
        /* _fassung aus plugin.cfg bzw. der Plugin-Datenbank ueber den Leser dieser Linie, der die
         * Installationslage kennt (drei Orte, rk_fassung()) - keine Zahl im Code. */
        'fassung' => 'rk_fassung',
        'vorgaben' => rk_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft'),
        'teile' => array('zugang' => 'rk_sicherung_zugang_lesen'),
        'teile_jetzt' => array('zugang' => 'rk_geheim'),
        'pruefen' => 'rk_sicherung_pruefen',
        'quer' => 'rk_sicherung_quer',
        'vorbereiten' => 'rk_sicherung_vorbereiten',
        'jetzt' => 'rk_config',
        't' => 'rk_t',
        'e' => 'rk_e',
    );
}

/**
 * 0.11.36: Die Schluessel, die eine aeltere Sicherung dieser Linie noch nicht
 * kennen konnte. Fehlen sie, behalten sie den geltenden Wert, und die Meldung
 * nennt sie (Regeln/05 Punkt 6): die Sprachausgabe seit 0.11.15 (tts,
 * ansage_lueften, ansage_schimmel; bis 0.11.35 ebenso, Hinweis
 * SICH_ANSAGE_BEHALTEN), die Ruhezeit der Ansagen (ansage_ruhe_von,
 * ansage_ruhe_bis) und die Regeln "Wann gesprochen wird" (ansage_regeln, seit
 * 0.11.29 in der Sicherung; bis 0.11.35 galten sie nach einer Sicherung ohne sie
 * ab Werk) und der Miniserver des Einrichtungs-Assistenten (ms_nr; fehlt der
 * Sicherung aus 0.11.0, die bis 0.11.35 deshalb abgewiesen wurde - gemessen
 * 14.11.2026 mit Werkzeuge/sicherung_pruefstand.py --alt alle).
 */
function rk_sicherung_spaete_schluessel()
{
    return array('tts', 'ansage_lueften', 'ansage_schimmel', 'ansage_ruhe_von', 'ansage_ruhe_bis', 'ansage_regeln',
                 'ms_nr',
                 /* 0.11.40 (Haus-Themen): fehlen sie in einer aelteren Sicherung, bleibt der geltende Wert. Die
                  * Raumfelder ansage, quelle_art, haus_name und sonne_raum fehlen dort ebenfalls; die Raeume haben
                  * keinen Zuordnungsschluessel, deshalb gilt dort die Vorgabe (ansage an, Quelle Adresse). */
                 'aussen_haus_name', 'sonne_ein', 'haus_raumklima_ein');
}

/**
 * 0.11.36: Einen Wert der Sicherung pruefen - dieselbe Regel wie im Formular
 * (rk_wert_pruefen()). Rueckgabe '' oder die Beanstandung im Klartext, roh (die
 * Oberflaeche maskiert jede Meldung einmal bei der Ausgabe, U6).
 */
function rk_sicherung_pruefen($k, $w)
{
    $e = rk_wert_pruefen((string) $k, $w);
    /* 0.11.45: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
    if ($e[1] === '' && (string) $k === 'mqtt_topic' && is_string($w) && hb_bereich($w) !== '') {
        return (string) $k . ': ' . sprintf(rk_t('HAUSBEREICH.SICH_W'), hb_bereich($w));
    }
    if ($e[1] === '') { return ''; }
    return rk_sicherung_mangeltext((string) $k, $w, $e[1], isset($e[2]) ? $e[2] : null);
}

/**
 * 0.11.36: Der Teil "zugang" einer Sicherung (nur mit dem Haken beim Sichern).
 * Er gehoert NICHT in die Konfiguration, sondern nach geheim.json (0600); das
 * Schreiben macht der Handler. Geprueft wie bis 0.11.35 (rk_wert_pruefen('zugang')).
 * Rueckgabe fuer das Sicherungsmodul: array(Zugangsdaten|null, Beanstandungen[]).
 */
function rk_sicherung_zugang_lesen($w)
{
    $e = rk_wert_pruefen('zugang', $w);
    if ($e[1] !== '') {
        return array(null, array(rk_sicherung_mangeltext('zugang', '', $e[1])));
    }
    return array($e[0], array());
}

/**
 * 0.11.36: Was nur im ZUSAMMENSPIEL falsch sein kann (wie bis 0.11.35): die
 * Ruhezeit der Ansagen braucht beide Uhrzeiten oder keine, und die
 * Ausschaltschwelle der Kuehlfreigabe liegt nicht ueber der Einschaltschwelle.
 * Nur wenn die beteiligten Werte selbst bestanden haben. Rueckgabe fuer das
 * Sicherungsmodul: Liste von array(Name, Text).
 */
function rk_sicherung_quer($neu, $r, $daten)
{
    $aus = array();
    $bean = array();
    foreach ($r['beanstandet'] as $x) { $bean[] = $x['name']; }
    if (!in_array('ansage_ruhe_von', $bean, true) && !in_array('ansage_ruhe_bis', $bean, true)
        && rk_ansage_ruhe_grund($neu['ansage_ruhe_von'], $neu['ansage_ruhe_bis']) !== '') {
        $aus[] = array('ansage_ruhe_von', rk_t('EINST.SICH_ANSAGE_RUHE'));
    }
    if (!in_array('kuehlfrei_ein', $bean, true) && !in_array('kuehlfrei_aus', $bean, true)
        && (float) $neu['kuehlfrei_aus'] > (float) $neu['kuehlfrei_ein']) {
        $aus[] = array('kuehlfrei_aus', rk_t('EINST.SICH_KUEHLFREI'));
    }
    return $aus;
}

/**
 * 0.11.36: Vor dem Speichern (Rueckruf 'vorbereiten' des Moduls). Der Block tts
 * wird wie bis 0.11.35 vervollstaendigt, und die geltenden Sprechtoken bleiben
 * (die Sicherung traegt keine). Kam der Block nicht aus der Datei, steht dort
 * schon der geltende.
 */
function rk_sicherung_vorbereiten($neu, $jetzt, $r)
{
    if (!in_array('tts', $r['fehlt_behalten'], true) && isset($neu['tts']) && is_array($neu['tts'])) {
        $jt = (is_array($jetzt) && isset($jetzt['tts']) && is_array($jetzt['tts'])) ? $jetzt['tts'] : array();
        list($tv) = ansage_vervollstaendigen($neu['tts'], 'aus');
        $neu['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
    }
    return $neu;
}

/**
 * Der Klartext zu einer Beanstandung - mit Schluessel, Wert und Grund.
 *
 * ROH, nicht maskiert (Durchgang 01.10.2026, U6): die Oberflaeche maskiert
 * jede Meldung EINMAL bei der Ausgabe. Bis 0.11.13 stand hier zusaetzlich
 * htmlspecialchars(), und der Anwender las "a&amp;b&lt;c&gt;" statt des
 * Werts aus seiner Datei (gemessen, Bericht oberflaeche Nr. 8). Ein
 * Aktionstoken erscheint nur mit seiner Laenge.
 */
function rk_sicherung_mangeltext($k, $w, $fehler, $wo = null)
{
    if ($wo) {
        $roh = (is_array($w) && isset($w[$wo[0] - 1]) && is_array($w[$wo[0] - 1])
                && array_key_exists($wo[1], $w[$wo[0] - 1])) ? $w[$wo[0] - 1][$wo[1]] : null;
        $rr = rk_raum_regeln();
        return sprintf(rk_t('EINST.SICH_RAUMFELD'), (int) $wo[0], $wo[1],
                       rk_sicherung_wert_text($wo[1], $roh),
                       rk_grund($fehler, isset($rr[$wo[1]]) ? $rr[$wo[1]] : null));
    }
    if ($fehler === 'EINST.SICH_FREMD') {
        return sprintf(rk_t('EINST.SICH_FREMD'), $k);
    }
    $wr = rk_wert_regeln();
    return sprintf(rk_t('EINST.SICH_WERT'), $k, rk_sicherung_wert_text($k, $w),
                   rk_grund($fehler, isset($wr[$k]) ? $wr[$k] : null));
}

/** Ein Wert fuer eine Beanstandung: gekuerzt, ein Token nur als Laenge. */
function rk_sicherung_wert_text($k, $w)
{
    if (is_array($w) || is_object($w)) { return '(Feld)'; }
    if (is_bool($w)) { return $w ? 'true' : 'false'; }
    if ($w === null) { return 'null'; }
    if ($k === 'aktionstoken' || $k === 'zugang') {
        return sprintf(rk_t('EINST.SICH_LAENGE'), strlen((string) $w));
    }
    return rk_zeichen_kuerzen((string) $w, 60);
}

/**
 * Die Sicherung als Feld: lesbarer Kopf (_hinweis, _plugin, _fassung, _stand,
 * _zugangsdaten, bei Bedarf _warnung) und ALLE Schluessel aus rk_vorgaben(),
 * nicht nur die abweichenden. Seit 0.11.36 gebaut vom gemeinsamen
 * Sicherungsmodul (sicherung_bauen()); nie ein Sprechtoken, nie der Vermerk
 * ansage_token_herkunft.
 *
 * Der AKTIONSTOKEN gehoert hinein: ohne ihn stuenden nach dem Zurueckspielen
 * alle Felder richtig, und das Plugin kaeme trotzdem nicht an die Anlage.
 *
 * Die ZUGANGSDATEN der Quelle kommen nur mit, wenn $zugang gesetzt ist und
 * etwas traegt - also wenn der Bediener den Haken gesetzt hat. Ab Werk ist er
 * aus: ein Passwort geht nicht ungefragt in eine Datei, die jemand
 * herunterlaedt. Der Kopf sagt, was wirklich drin ist. X-3: wuerde das eigene
 * Zurueckspielen die Datei abweisen, nennt _warnung die Namen, nie Werte;
 * geliefert wird sie trotzdem.
 */
function rk_sicherung_daten($zugang = null)
{
    $mit = is_array($zugang)
        && (trim((string) $zugang['benutzer']) !== ''
            || (string) $zugang['passwort'] !== '');
    $teile = $mit ? array('zugang' => array('benutzer' => (string) $zugang['benutzer'],
                                            'passwort' => (string) $zugang['passwort'])) : array();
    return sicherung_bauen(rk_sicherung_beschreibung($mit), rk_config(), $teile);
}

/**
 * X-3: Welche gespeicherten Werte wuerde das eigene Zurueckspielen abweisen?
 * Seit 0.11.36 dieselbe Pruefung wie beim Zurueckspielen ueber das
 * Sicherungsmodul (sicherung_selbstpruefung()) an genau der Datei, die
 * "Einstellungen sichern" liefert. Rueckgabe: Liste der NAMEN, nie der Werte;
 * leer = die Sicherung liesse sich zurueckspielen.
 */
function rk_rueckspiel_altwerte($zugang = null)
{
    $d = rk_sicherung_daten($zugang);
    unset($d['_warnung']);
    return sicherung_selbstpruefung(rk_sicherung_beschreibung(), $d, rk_config());
}

/**
 * Die Fassungsnummer aus der plugin.cfg - an EINER Stelle.
 *
 * parse_ini_file() scheitert an dieser Datei (Hausregel), deshalb zeilenweise.
 * Eine Zahl im Quelltext waere die naechste, die beim Release vergessen wird.
 */
function rk_fassung()
{
    static $v = null;
    if ($v !== null) { return $v; }
    $v = '';
    /* Drei Kandidaten, nicht zwei. Installiert liegt diese Datei unter
     * <home>/webfrontend/html/plugins/<ordner>/; der erste Kandidat zeigt
     * dann auf <home>/webfrontend/html/plugin.cfg, wo keine liegt, und der
     * zweite setzt eine plugin.cfg im Konfigordner voraus, die weder das
     * Archiv mitbringt noch postinstall.sh ablegt. Ergebnis war ein leerer
     * Fassungseintrag im Kopf jeder Sicherungsdatei - und auffallen konnte
     * es nicht, weil im ausgepackten Archiv der erste Kandidat trifft.
     * Der dritte liest die Plugin-Datenbank, die LoxBerry selbst fuehrt. */
    /* Der zweite Kandidat nur mit Wurzel. Bis 0.11.10 hiess er ohne Wurzel
     * '/config/plugins/<ordner>/plugin.cfg' ab der Laufwerkswurzel, und eine
     * Datei dort lieferte die Fassung (in WSL gemessen,
     * Pruefung-Raumklima-0.11.11, Fall T4). */
    $kandidaten = array(dirname(dirname(__DIR__)) . '/plugin.cfg');
    if (rk_paths()['home'] !== '') {
        $kandidaten[] = rk_paths()['home'] . '/config/plugins/'
                      . rk_paths()['plugin'] . '/plugin.cfg';
    }
    $kandidaten[] = __DIR__ . '/plugin.cfg';
    foreach ($kandidaten as $p) {
        if (!is_file($p)) { continue; }
        foreach (file($p, FILE_IGNORE_NEW_LINES) ?: array() as $z) {
            if (preg_match('/^\s*VERSION\s*=\s*([0-9][0-9A-Za-z.\-]*)/', $z, $m)) {
                $v = $m[1];
                break 2;
            }
        }
    }
    if ($v === '') { $v = rk_fassung_aus_datenbank(); }
    return $v;
}

/** Die Fassung aus der Plugin-Datenbank, die LoxBerry selbst fuehrt. */
function rk_fassung_aus_datenbank()
{
    $p = rk_paths();
    if ($p['home'] === '') { return ''; }
    $d = rk_json_lesen($p['home'] . '/data/system/plugindatabase.json');
    if (!isset($d['plugins']) || !is_array($d['plugins'])) { return ''; }
    foreach ($d['plugins'] as $e) {
        if (!is_array($e)) { continue; }
        $ord = isset($e['directories']['lbpplugindir'])
            ? (string) $e['directories']['lbpplugindir']
            : (isset($e['folder']) ? (string) $e['folder'] : '');
        if ($ord !== '' && $ord === $p['plugin'] && isset($e['version'])) {
            return (string) $e['version'];
        }
    }
    return '';
}

/* ======================================================================
 * FUEHLER AUS DER PROJEKTDATEI (0.11.35, Issue #1)
 *
 * Wer Homematic ueber ccu-jack und das MQTT-Gateway einbindet, haengt die
 * Fuehler oft nur an die Eingaenge Temp und InHumid der Intelligenten
 * Raumregelung und laesst die virtuellen Eingaenge aus der Visualisierung.
 * Dann stehen sie nicht in der Strukturdatei (LoxAPP3.json), und die Suche
 * ueber den Raum findet nichts. In der PROJEKTDATEI stehen sie trotzdem -
 * mit Namen, unabhaengig von Raum und Sichtbarkeit -, und die Raumregelung
 * sagt dort, welcher Baustein an ihrem Eingang haengt:
 *
 *     <C Type="HeatIRoomController2" ...>
 *         <Co K="Temp" Nc="1" U="..."><In Input="<Anschluss der Quelle>"/></Co>
 *         <Co K="InHumid" Nc="1" U="..."><In Input="..."/></Co>
 *         <IoData Pr="<Raum>" .../>
 *
 * Die Kennung unter Input ist die eines ANSCHLUSSES (<Co U=...>) des
 * Quellbausteins. Ist der Quellbaustein ein Verweis (InputRef), zeigt sein
 * Attribut Ref auf den eigentlichen Baustein. Ist es ein virtueller
 * Eingang, wird sein Name als Lesequelle vorgeschlagen:
 * jdev/sps/io/<Name>/all antwortete am 10.11.2026 an zwei nicht
 * visualisierten Gateway-Eingaengen mit Code 200 und der Zahl unter
 * LL.value (siehe rk_raumregelungen_ohne_fuehler()). Ob das an der Anlage
 * des Anwenders genauso ist, misst die Probe vor jeder Uebernahme - je
 * Name, nicht je Bauart.
 *
 * Woher die Datei kommt: vom Anwender, nicht vom Miniserver. Ob und in
 * welcher Form der Miniserver seine Projektdatei ueber HTTP herausgibt, ist
 * an keiner Anlage gemessen; der Beschattungswaechter liest - anders als
 * zunaechst angenommen - nur die Strukturdatei, und Stats4Lox laesst die
 * .Loxone-Datei im Browser hochladen (uploadconfig.cgi). Die beiden Wege
 * hier - abgelegte Datei und Absendung - sind aus Beschattung Fensterbilanz
 * 0.12.8 uebernommen (fb_projekt_ordner, fb_ablageordner,
 * fb_projekt_dateien, fb_projekt_datei_finden, fb_holen_datei, fb_ini_byte,
 * fb_grenzen), Bezeichner auf rk_ umbenannt, Kommentare gekuerzt.
 *
 * Gemessen am 12.11.2026 an einer echten Projektdatei (4,6 MB, Config
 * 17.3): 18 Raumregelungen, alle mit Raum; Temp 16-mal ueber einen Verweis
 * auf einen 1-Wire-Fuehler, 2-mal an einem Mittelwert-Baustein; InHumid
 * nirgends angeschlossen. Dort liefert dieser Weg also NICHTS - die
 * Fuehler stehen in der Strukturdatei, und die bisherige Suche findet sie.
 * Ausserdem gemessen: jeder der 1148 Verweise (InputRef) traegt denselben
 * Titel wie sein Ziel. Die Eindeutigkeit eines Namens wird deshalb OHNE
 * InputRef und OutputRef gezaehlt; mit ihnen galten 378 von 600 virtuellen
 * Eingaengen als mehrfach benannt, ohne sie einer (gleichnamiger
 * Modbus-Fuehler).
 * ====================================================================== */

/** Bausteinarten, deren Name als Lesequelle vorgeschlagen wird. */
function rk_projekt_quelltypen()
{
    /* Gemessen lesbar ist nur VirtualIn. Die drei anderen tragen ebenfalls
     * einen Namen, ueber den ein Wert ankommt (MQTT-Gateway im UDP-Betrieb,
     * virtueller HTTP-Eingang); ob jdev/sps/io/<Name> sie beantwortet, ist
     * nicht gemessen - darueber entscheidet die Probe, nicht diese Liste. */
    return array('VirtualIn', 'VirtualInCmd', 'VirtualUdpInCmd', 'VirtualHttpInCmd');
}

/** Die Attribute eines Tags, dekodiert. Bei doppelten Attributen gilt das erste (Regeln/08). */
function rk_projekt_attribute($s)
{
    $a = array();
    if (preg_match_all('/\s([A-Za-z_][\w.:-]*)="([^"]*)"/', (string) $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            if (!isset($a[$x[1]])) {
                $a[$x[1]] = html_entity_decode($x[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
    }
    return $a;
}

/**
 * Je Intelligente Raumregelung den Baustein an Temp und InHumid aufloesen.
 *
 * Kein XML-Parser: die Datei ist kein wohlgeformtes XML (doppelte
 * Attribute, Regeln/08) und mehrere Megabyte gross. Gelesen wird Tag fuer
 * Tag mit einem Stapel, damit ein <Co> und ein <IoData> dem Baustein
 * zugeordnet werden, in dem sie stehen. Ein Wert mit spitzer Klammer steht
 * in der Datei maskiert (&gt;); gemessen an der echten Datei: kein rohes >
 * in einem Attributwert.
 *
 * Rueckgabe: array(ok, Meldungsschluessel, Ergebnis). Ergebnis:
 *   irr  Liste aus array(titel, raum, t, rf); t/rf = array(art, typ, name, n, verweis)
 *        art: ok | leer | mehrere | tot | typ | ohne_name | mehrfach
 *   vi   Namen aller virtuellen Eingaenge (rk_projekt_quelltypen()), sortiert
 *   bausteine  Zahl der <C>
 */
function rk_projekt_irr($inhalt)
{
    $inhalt = (string) $inhalt;
    if (strncmp($inhalt, "\xEF\xBB\xBF", 3) === 0) { $inhalt = substr($inhalt, 3); }
    if (strpos($inhalt, '<ControlList') === false || strpos($inhalt, '<C ') === false) {
        return array(0, 'EINST.PD_KEINE_DATEI', null);
    }
    $c = array();
    $co = array();
    $c_u = array();
    $irr_in = array();
    $stapel = array();
    $akt = null;
    $pos = 0;
    $re = '/<(\/?)(C|Co|In|IoData)(?=[\s\/>])([^>]*)>/';
    while (preg_match($re, $inhalt, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $pos = $m[0][1] + strlen($m[0][0]);
        $zu = ($m[1][0] === '/');
        $tag = $m[2][0];
        $rest = $m[3][0];
        $leer = (substr($rest, -1) === '/');
        if ($tag === 'C') {
            if ($zu) { array_pop($stapel); $akt = null; continue; }
            $a = rk_projekt_attribute($rest);
            $i = count($c);
            $u = isset($a['U']) ? $a['U'] : '';
            $c[] = array('typ' => isset($a['Type']) ? $a['Type'] : '',
                         'titel' => isset($a['Title']) ? $a['Title'] : '',
                         'ref' => isset($a['Ref']) ? $a['Ref'] : '',
                         'pr' => null);
            if ($u !== '' && !isset($c_u[$u])) { $c_u[$u] = $i; }
            if (!$leer) { $stapel[] = $i; }
        } elseif ($tag === 'Co') {
            if ($zu) { $akt = null; continue; }
            if (!$stapel) { continue; }
            $a = rk_projekt_attribute($rest);
            $i = $stapel[count($stapel) - 1];
            if (isset($a['U']) && !isset($co[$a['U']])) { $co[$a['U']] = $i; }
            $akt = null;
            $k = isset($a['K']) ? $a['K'] : '';
            if ($c[$i]['typ'] === 'HeatIRoomController2' && ($k === 'Temp' || $k === 'InHumid')) {
                if (!isset($irr_in[$i])) { $irr_in[$i] = array('Temp' => array(), 'InHumid' => array()); }
                if (!$leer) { $akt = array($i, $k); }
            }
        } elseif ($tag === 'In') {
            if ($akt === null || $zu) { continue; }
            $a = rk_projekt_attribute($rest);
            $irr_in[$akt[0]][$akt[1]][] = isset($a['Input']) ? $a['Input'] : '';
        } else {
            if ($zu || !$stapel) { continue; }
            $i = $stapel[count($stapel) - 1];
            if ($c[$i]['pr'] === null) {
                $a = rk_projekt_attribute($rest);
                $c[$i]['pr'] = isset($a['Pr']) ? $a['Pr'] : '';
            }
        }
    }
    if (!$c) { return array(0, 'EINST.PD_KEINE_DATEI', null); }

    /* Namen zaehlen - ohne Verweise, die den Titel ihres Ziels tragen. */
    $titel_n = array();
    $orte = array();
    $vi = array();
    $quell = rk_projekt_quelltypen();
    foreach ($c as $x) {
        if ($x['typ'] === 'Place') { $orte[] = $x; }
        if ($x['typ'] === 'InputRef' || $x['typ'] === 'OutputRef') { continue; }
        $t = $x['titel'];
        $titel_n[$t] = isset($titel_n[$t]) ? $titel_n[$t] + 1 : 1;
        if (in_array($x['typ'], $quell, true) && trim($t) !== '') { $vi[$t] = 1; }
    }
    $ort_titel = array();
    foreach ($c_u as $u => $i) {
        if ($c[$i]['typ'] === 'Place') { $ort_titel[$u] = $c[$i]['titel']; }
    }
    $vi = array_keys($vi);
    sort($vi, SORT_STRING);

    $quelle = function ($ins) use ($c, $co, $c_u, $titel_n, $quell) {
        $leer = array('art' => 'leer', 'typ' => '', 'name' => '', 'n' => 0, 'verweis' => 0);
        if (!$ins) { return $leer; }
        if (count($ins) > 1) {
            $leer['art'] = 'mehrere'; $leer['n'] = count($ins);
            return $leer;
        }
        $u = (string) $ins[0];
        if (isset($co[$u])) { $i = $co[$u]; }
        elseif (isset($c_u[$u])) { $i = $c_u[$u]; }
        else { $leer['art'] = 'tot'; return $leer; }
        $verweis = 0;
        if ($c[$i]['typ'] === 'InputRef' && $c[$i]['ref'] !== '' && isset($c_u[$c[$i]['ref']])) {
            $i = $c_u[$c[$i]['ref']];
            $verweis = 1;
        }
        $typ = $c[$i]['typ'];
        $name = $c[$i]['titel'];
        $aus = array('art' => 'ok', 'typ' => $typ, 'name' => $name, 'n' => 1, 'verweis' => $verweis);
        if (!in_array($typ, $quell, true)) { $aus['art'] = 'typ'; return $aus; }
        if (trim($name) === '') { $aus['art'] = 'ohne_name'; return $aus; }
        $n = isset($titel_n[$name]) ? $titel_n[$name] : 0;
        if ($n > 1) { $aus['art'] = 'mehrfach'; $aus['n'] = $n; }
        return $aus;
    };

    $irr = array();
    foreach ($c as $i => $x) {
        if ($x['typ'] !== 'HeatIRoomController2') { continue; }
        $in = isset($irr_in[$i]) ? $irr_in[$i] : array('Temp' => array(), 'InHumid' => array());
        $pr = (string) $x['pr'];
        $irr[] = array(
            'titel' => $x['titel'],
            'raum'  => ($pr !== '' && isset($ort_titel[$pr])) ? trim($ort_titel[$pr]) : '',
            't'     => $quelle($in['Temp']),
            'rf'    => $quelle($in['InHumid']),
        );
    }
    return array(1, '', array('irr' => $irr, 'vi' => $vi, 'bausteine' => count($c)));
}

/**
 * Die Lage je Raumregelung - an EINER Stelle, die Tabelle zeigt sie nur an
 * (dieselbe Regel wie im Assistenten ueber die Strukturdatei).
 *
 * Rueckgabe: array(Liste mit 'lage', Zahl freier Plaetze). Lagen:
 * ohne_raum, mehrdeutig (zwei Raumregelungen im selben Raum), schon_da,
 * unvollstaendig, kein_platz, wird_angelegt.
 */
function rk_projekt_lage($irr, $cfg)
{
    $frei = 0;
    for ($i = 0; $i < RK_RAEUME; $i++) {
        if (rk_platz_frei(isset($cfg['raeume'][$i]) ? $cfg['raeume'][$i] : null)) { $frei++; }
    }
    $je_raum = array();
    foreach ((array) $irr as $x) {
        $k = mb_strtolower_ersatz(trim((string) $x['raum']));
        if ($k !== '') { $je_raum[$k] = isset($je_raum[$k]) ? $je_raum[$k] + 1 : 1; }
    }
    $uebrig = $frei;
    $aus = array();
    foreach ((array) $irr as $x) {
        $k = mb_strtolower_ersatz(trim((string) $x['raum']));
        $schon = false;
        foreach ((array) $cfg['raeume'] as $b) {
            if (rk_raum_gleich(isset($b['name']) ? $b['name'] : '', $x['raum'])) { $schon = true; break; }
        }
        if ($k === '') { $lage = 'ohne_raum'; }
        elseif ($je_raum[$k] > 1) { $lage = 'mehrdeutig'; }
        elseif ($schon) { $lage = 'schon_da'; }
        elseif ($x['t']['art'] !== 'ok' || $x['rf']['art'] !== 'ok') { $lage = 'unvollstaendig'; }
        elseif ($uebrig <= 0) { $lage = 'kein_platz'; }
        else { $lage = 'wird_angelegt'; $uebrig--; }
        $x['lage'] = $lage;
        $aus[] = $x;
    }
    return array($aus, $frei);
}

/**
 * Jeden vorgeschlagenen Namen einmal am Miniserver ablesen.
 *
 * Je NAME, nicht je Bauart wie in rk_ms_proben(): ob ein Name ueber die
 * Adresse lesbar ist, kann am Namen selbst haengen (Zeichen darin). Die
 * Zahl ist durch die Raumzahl begrenzt (hoechstens zwei je Platz). Ist der
 * Miniserver stumm oder weist die Anmeldung ab, wird nicht weiter gefragt -
 * jede weitere Probe kostete nur Wartezeit; die uebrigen stehen dann als
 * "nicht geprobt" da.
 *
 * Rueckgabe: Name => array(ok, meld, pfad, roh, zahl).
 */
function rk_projekt_proben($ms, $namen, $zeit = 8)
{
    $aus = array();
    $abbruch = '';
    foreach (array_slice(array_values(array_unique((array) $namen)), 0, 2 * RK_RAEUME) as $n) {
        $n = (string) $n;
        if ($abbruch !== '') {
            $aus[$n] = array('ok' => 0, 'meld' => $abbruch, 'pfad' => '', 'roh' => '', 'zahl' => null);
            continue;
        }
        list($ok, $meld, $pfad, $roh, $zahl) = rk_ms_probe($ms, $n, $zeit);
        $aus[$n] = array('ok' => $ok, 'meld' => $meld, 'pfad' => $pfad, 'roh' => $roh, 'zahl' => $zahl);
        if (!$ok && ($meld === 'MELD.MS_STUMM' || $meld === 'MELD.MS_401')) { $abbruch = $meld; }
    }
    return $aus;
}

/* ---------------- Die Datei hereinholen (aus Fensterbilanz 0.12.8) ---------------- */

/**
 * In welchen Ordnern wird nach einer abgelegten Projektdatei gesucht?
 *
 * Der Weg an der Absendung vorbei: PHP nimmt auf dem LoxBerry dieses
 * Hauses 2 MB je Datei an (upload_max_filesize = 2M, post_max_size = 8M,
 * am Geraet gemessen 16.09.2026), eine Projektdatei ist mehrere Megabyte
 * gross, und das Plugin kann die Grenze nicht anheben. Wer die Datei auf
 * den LoxBerry LEGT - ueber die Windows-Freigabe, mit WinSCP oder scp -, an
 * dem kommt keine dieser Grenzen vor. Gesucht wird in einer FESTEN Liste;
 * ein Pfad aus dem Formular waere ein Leseloch.
 */
function rk_projekt_ordner()
{
    $p = rk_paths();
    $basis = $p['home'] !== '' ? $p['home'] : dirname(dirname(__DIR__));
    $o = array($p['datadir'], $basis . '/data',
               (string) sys_get_temp_dir(), '/tmp', '/media', '/mnt');
    $raus = array();
    foreach ($o as $d) {
        $d = (string) $d;
        $k = rtrim(str_replace('\\', '/', $d), '/');
        if ($d === '' || $k === '' || isset($raus[$k])) { continue; }
        $raus[$k] = $d;
    }
    return array_values($raus);
}

/**
 * Welcher Ordner wird zum Ablegen empfohlen? Der erste, den es gibt, der
 * beschreibbar ist und den eine Deinstallation dieses Plugins nicht
 * abraeumt - also nicht der eigene Datenordner. Gibt es keinen, bleibt der
 * Datenordner, mit dem Hinweis, was ihm zustoesst.
 * Rueckgabe: array(Pfad, ueberlebt_deinstallation).
 */
function rk_ablageordner($ordner = null, $eigener = null)
{
    $p = rk_paths();
    if ($ordner === null || !is_array($ordner)) { $ordner = rk_projekt_ordner(); }
    if ($eigener === null) { $eigener = $p['datadir']; }
    $eigen = rtrim(str_replace('\\', '/', $eigener), '/');
    foreach ($ordner as $d) {
        if (rtrim(str_replace('\\', '/', $d), '/') === $eigen) { continue; }
        if (is_dir($d) && is_writable($d)) { return array($d, true); }
    }
    return array($eigener, false);
}

/**
 * Die abgelegten Projektdateien, die neueste zuerst. Zwei Ebenen tief,
 * hoechstens 400 Verzeichnisse und eine Sekunde; Verknuepfungen werden
 * nicht verfolgt. Der PFAD wird hier gebaut und kommt nie aus dem Formular.
 * $ordner ist nur fuer den Selbsttest da.
 */
function rk_projekt_dateien($hoechstens = 60, $ordner = null)
{
    $liste = array();
    if ($ordner === null || !is_array($ordner)) { $ordner = rk_projekt_ordner(); }
    $besucht = 0;
    $schluss = microtime(true) + 1.0;
    foreach ($ordner as $nr => $d) {
        $warten = array(array($d, 0));
        while ($warten) {
            list($jetzt_d, $tiefe) = array_shift($warten);
            if ($besucht++ > 400 || microtime(true) > $schluss) { break 2; }
            if (!is_dir($jetzt_d) || !is_readable($jetzt_d)) { continue; }
            $eintraege = @scandir($jetzt_d);
            if (!is_array($eintraege)) { continue; }
            foreach ($eintraege as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.') { continue; }
                $voll = $jetzt_d . '/' . $name;
                if (is_link($voll)) { continue; }
                if (is_dir($voll)) {
                    if ($tiefe < 2) { $warten[] = array($voll, $tiefe + 1); }
                    continue;
                }
                if (!preg_match('/\.loxone$/i', $name)) { continue; }
                if (!is_file($voll) || !is_readable($voll)) { continue; }
                $liste[] = array(
                    'ordner'     => $nr,
                    'ordnerpfad' => $d,
                    'rel'        => ltrim(substr($voll, strlen($d)), '/'),
                    'name'       => $name,
                    'pfad'       => $voll,
                    'groesse'    => (int) filesize($voll),
                    'zeit'       => (int) filemtime($voll),
                );
            }
        }
    }
    usort($liste, function ($a, $b) {
        if ($a['zeit'] === $b['zeit']) { return strcmp($a['name'], $b['name']); }
        return $b['zeit'] - $a['zeit'];
    });
    return array_slice($liste, 0, $hoechstens);
}

/** Eine abgelegte Datei anhand von Ordnernummer und Pfad in der Wurzel wiederfinden - nur aus der frisch gelesenen Liste. */
function rk_projekt_datei_finden($ordner, $rel, $ordnerliste = null)
{
    foreach (rk_projekt_dateien(60, $ordnerliste) as $d) {
        if ((int) $d['ordner'] === (int) $ordner && $d['rel'] === (string) $rel) {
            return $d;
        }
    }
    return null;
}

/**
 * 0.11.40 (fremder Pruefer A9): Reicht der Arbeitsspeicher, um eine Projektdatei von $groesse Byte zu lesen und
 * auszuwerten? Bedarf = belegter Speicher (memory_get_usage(true): daran misst PHP die Grenze) plus das Doppelte der
 * Datei - dieselbe Form wie Fensterbilanz 0.12.37, dort an einer Projektdatei von 4,4 MB gemessen (Lesen und
 * Zerlegen kosten das 1,4-Fache zusaetzlich). Bis 0.11.39 stand beim Lesen aus dem Ablageordner der gewaehlte
 * Faktor 4 x Datei, beim Hochladen gar keine Pruefung. Rueckgabe array(reicht, Bedarf in Byte, memory_limit als Text).
 */
function rk_speicher_reicht($groesse)
{
    $g = rk_grenzen();
    $bedarf = memory_get_usage(true) + 2 * max(0, (int) $groesse);
    return array($g['memory_limit'][1] >= $bedarf, $bedarf, $g['memory_limit'][0]);
}

/** Eine Datei lesen, ohne dass eine Warnung als Befund liegenbleibt; false bleibt false. */
function rk_holen_datei($pfad)
{
    set_error_handler(function () { return true; });
    $inhalt = file_get_contents($pfad);
    restore_error_handler();
    return $inhalt;
}

/** Eine Groessenangabe aus der php.ini in Byte ("2M" -> 2097152, "-1" -> PHP_INT_MAX). */
function rk_ini_byte($wert)
{
    $wert = trim((string) $wert);
    if ($wert === '') { return 0; }
    if ($wert === '-1') { return PHP_INT_MAX; }
    $zahl = (float) $wert;
    $letzt = strtolower(substr($wert, -1));
    if ($letzt === 'g') { $zahl *= 1024 * 1024 * 1024; }
    elseif ($letzt === 'm') { $zahl *= 1024 * 1024; }
    elseif ($letzt === 'k') { $zahl *= 1024; }
    return (int) $zahl;
}

/**
 * Was laesst dieses PHP bei einer Absendung durch? Die Werte stehen VOR dem
 * Formular: PHP weist eine zu grosse Absendung ab, bevor eine Zeile des
 * Plugins laeuft, und ini_set() kann beide Grenzen nicht anheben.
 * Rueckgabe je Groesse: array(Text, Byte); 'grenze' ist die kleinere.
 */
function rk_grenzen()
{
    $g = array();
    foreach (array('upload_max_filesize', 'post_max_size', 'memory_limit') as $k) {
        $t = (string) ini_get($k);
        $g[$k] = array($t, rk_ini_byte($t));
    }
    $g['grenze'] = min($g['upload_max_filesize'][1], $g['post_max_size'][1]);
    return $g;
}

/**
 * 0.11.45 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function rk_pruef_praefix_haus($cfg)
{
    $p = trim((string) (isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : 'raumklima'), '/');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(rk_t('HAUSBEREICH.A_AUS'), strval($p), strval($b)));
        }
        return array(0, sprintf(rk_t('HAUSBEREICH.A_NEIN'), strval($p), strval($b)));
    }
    return array(1, sprintf(rk_t('HAUSBEREICH.A_JA'), strval($p)));
}

/**
 * 0.11.45: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function rk_praefix_haus_melden($cfg, $merk = null)
{
    $p = trim((string) (isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : 'raumklima'), '/');
    if ($merk === null) {
        $merk = rk_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        rk_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('rk_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.11.45, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (rk_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (rk_meld_will()); der Sender trennt die Wege wieder (rk_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function rk_meld_anlaesse()
{
    return array('lueften' => rk_t('EINST.ANSAGE_LUEFTEN'), 'schimmel' => rk_t('EINST.ANSAGE_SCHIMMEL'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function rk_meld_haken_vorgabe()
{
    return array('lueften' => 1, 'schimmel' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function rk_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $anl = rk_ansage_anlaesse(); return isset($anl[$a]) && is_array($cfg) && !empty($cfg[$anl[$a]]);
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function rk_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, rk_meld_anlaesse(), rk_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function rk_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, rk_meld_anlaesse(), rk_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function rk_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(rk_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function rk_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    return (rk_ansage_anlass_sprache($a, $cfg) && ansage_hoerbar(rk_tts($cfg), rk_ansage_regeln($cfg), rk_ansage_k())) || meld_anlass_an(rk_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function rk_meld_k()
{
    return rk_ansage_k();
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function rk_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = rk_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = rk_config();
        $a = strtok($s, '|');
        return array('block' => rk_meld_block($c), 'm' => rk_meld_block($c)['sperre_min'], 'a' => rk_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => rk_ansage_anlass_sprache($a, $c) && ansage_hoerbar(rk_tts($c), rk_ansage_regeln($c), rk_ansage_k()));
    });
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function rk_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $anl = rk_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !rk_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function rk_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $b = rk_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, rk_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        rk_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function rk_meld_test()
{
    $r = meld_testmeldung(rk_meld_k());
    rk_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function rk_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = rk_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = rk_meld_k();
    $o = array();
    /* 0.11.45: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" name="speichern" value="1" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(rk_meld_block($cfg), rk_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(rk_meld_block($cfg), rk_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
