<?php
/**
 * Raumklima - die Tests des Reiters "Test"
 *
 * Getrennt von der Oberflaeche, damit index.php lesbar bleibt. Jeder Test
 * gibt Klartext zurueck, keine Rueckgabewerte zum Auswerten: gelesen wird
 * das von einem Menschen.
 *
 * Kompatibel mit PHP 7.4 und PHP 8.x.
 */

function rk_test_ausfuehren($welcher)
{
    switch ($welcher) {
        case 'selbsttest': return rk_test_selbsttest();
        case 'quellen':    return rk_test_quellen();
        case 'pfade':      return rk_test_pfade();
        case 'meteo':      return rk_test_meteo();
        case 'rechnung':   return rk_test_rechnung();
        case 'mqtt':       return rk_test_mqtt();
        case 'endpunkt':   return rk_test_endpunkt();
        case 'sicherung':  return rk_test_sicherung();
        case 'ansage':     return rk_test_ansage();
    }
    return 'Unbekannter Test.';
}

/* ==================================================================
 * Die Selbstpruefung - was die Pruefkette nicht sieht
 *
 * Acht Zeilen aus dem Hausstandard (REGELN_2). Bis 0.10.1 hatte dieses
 * Plugin genau EINE davon; die uebrigen sieben fehlten, und zwei der
 * schwersten Befunde vom 28.08.2026 waeren mit ihnen beim ersten Klick
 * aufgefallen.
 *
 * ok = 1 Haken, 0 Kreuz, 2 Strich. Ein Strich ist ausdruecklich KEIN
 * Haken: was nicht gemessen werden konnte, sagt das.
 *
 * Jede Zeile, die die eigene Datei liest, nennt die ZAHL DER ANGESEHENEN
 * STELLEN. Eine Null ist dann kein "in Ordnung", sondern der Hinweis, dass
 * nichts gemessen wurde.
 *
 * Und jede Zeile, die ueber eine Menge urteilt, prueft zuerst, ob die
 * Menge leer ist - ueber einen Dienst, der gar nicht laeuft, wird kein
 * Herzschlag beurteilt.
 * ================================================================== */

function rk_selbstpruefung()
{
    $z = array();
    $add = function ($bez, $ok, $text) use (&$z) {
        $z[] = array('bez' => $bez, 'ok' => (int) $ok, 'text' => (string) $text);
    };
    $p = rk_paths();
    $cfg = rk_config();
    $stand = rk_stand();

    /* ---- 1. Steht der Cron-Eintrag? ----
     * Dieses Plugin hat keinen Dauerlaeufer; an seine Stelle tritt der
     * Cron. Ein Plugin muss seinen eigenen Cron-Eintrag pruefen - sonst
     * merkt niemand, dass er beim Update verlorenging. */
    /* Der Ort ist am Geraet gemessen und steht in REGELN_2:
     *     <Wurzel>/system/cron/cron.05min/<plugin>
     * also DREI Ebenen unter der Wurzel. Und der Takt wird nicht getippt,
     * sondern aus der eigenen Auslieferung gelesen: das Plugin liefert
     * cron/cron.05min, der Installer legt genau diesen Namen ab. Eine
     * getippte Zahl waere eine zweite Stelle, die man mitpflegen muss.
     *
     * Die erste Fassung dieser Zeile suchte zusaetzlich unter 'cron.5min'.
     * Diesen Ordner gibt es nicht: der Bestand schreibt durchgehend
     * zweistellig (34-mal cron.01min, 9-mal cron.05min, dazu cron.03min und
     * cron.10min). Ein geratener Pfad, der nie trifft, macht aus einer
     * Messung eine Behauptung ueber die Zahl der abgesuchten Orte. */
    /* ZUERST AM ZIEL suchen. Bis 0.11.7 suchte die Zeile den Ordner cron/
     * nur im Plugin - installiert gibt es ihn nicht, der Installer
     * verteilt seinen Inhalt nach system/cron/. Am Geraet gemessen
     * (06.09.2026): beide Kandidaten fehlten, die Zeile zeigte einen
     * Strich, waehrend der Eintrag lief. Der zweite Kandidat war dazu
     * schief gerechnet (<bin>/plugins/<plugin>/../cron = <bin>/plugins/cron).
     * Der Archivfall (Pruefstand) bleibt als Rueckfall erhalten. */
    $takt_ordner = '';
    $installiert = $p['home'] !== '' && is_dir($p['home'] . '/bin/plugins/' . $p['plugin']);
    if ($p['home'] !== '') {
        $treffer = glob($p['home'] . '/system/cron/cron.*min/' . $p['plugin']);
        foreach (is_array($treffer) ? $treffer : array() as $t) {
            if (preg_match('#/(cron\.\d+min)/[^/]+$#', str_replace('\\', '/', $t), $m)) {
                $takt_ordner = $m[1];
                break;
            }
        }
    }
    if ($takt_ordner === '') {
        $q = dirname(dirname(__DIR__)) . '/cron';
        if (is_dir($q)) {
            foreach ((array) scandir($q) as $e) {
                if (preg_match('/^cron\.\d+min$/', (string) $e)) { $takt_ordner = $e; break; }
            }
        }
    }
    if ($p['home'] === '') {
        $add('PRUEF.CRON', 2, rk_t('PRUEFTEXT.CRON_KEIN_HOME'));
    } elseif ($takt_ordner === '' && $installiert) {
        /* Installiert und nirgends ein Eintrag: das ist der Befund, fuer
         * den es die Zeile gibt - kein Strich. */
        $add('PRUEF.CRON', 0, sprintf(rk_t('PRUEFTEXT.CRON_FEHLT'),
             'system/cron/cron.NNmin/' . $p['plugin']));
    } elseif ($takt_ordner === '') {
        /* Ueber eine leere Menge wird nicht geurteilt. */
        $add('PRUEF.CRON', 2, rk_t('PRUEFTEXT.CRON_KEIN_TAKT'));
    } else {
        $ziel = $p['home'] . '/system/cron/' . $takt_ordner . '/' . $p['plugin'];
        if (is_file($ziel)) {
            $add('PRUEF.CRON', 1, 'system/cron/' . $takt_ordner . '/' . $p['plugin']);
        } elseif (is_dir($ziel)) {
            /* Ein VERZEICHNIS an dieser Stelle heisst: der Eintrag laeuft
             * nie. LoxBerry fuehrt in diesen Ordnern nur Dateien aus. */
            $add('PRUEF.CRON', 0, rk_t('PRUEFTEXT.CRON_VERZEICHNIS'));
        } else {
            $add('PRUEF.CRON', 0, sprintf(rk_t('PRUEFTEXT.CRON_FEHLT'),
                 'system/cron/' . $takt_ordner . '/' . $p['plugin']));
        }
    }

    /* ---- 2. Arbeitet der Abruf noch? ----
     * Nicht "gibt es ein Abbild", sondern "ist der letzte LAUF juenger als
     * drei Takte". Ueber eine leere Menge - noch nie gelaufen - wird nicht
     * geurteilt, das ist ein Strich. */
    $lauf = isset($stand['lauf_ts']) ? (int) $stand['lauf_ts'] : 0;
    $grenze = max(900, 3 * (int) $cfg['takt']);
    if ($lauf <= 0) {
        $add('PRUEF.LAUF', 2, rk_t('PRUEFTEXT.LAUF_KEINER'));
    } else {
        $alt = time() - $lauf;
        $add('PRUEF.LAUF', $alt <= $grenze ? 1 : 0,
             sprintf(rk_t('PRUEFTEXT.LAUF_ALT'), $alt, $grenze));
    }

    /* ---- 3. Ist die Konfiguration heil? ----
     * Vier Zustaende, jeder mit seinem Satz. */
    /* VIER Zustaende - und rk_config_lage() liefert genau diese vier:
     * ok, kaputt, zweitschrift, leer. Bis 0.11.2 stand hier eine Tabelle
     * mit 'fehlt', das die Funktion nie liefert; 'zweitschrift' und 'leer'
     * fielen beide in den Rueckfall. Eine Minute nach einer geglueckten
     * Selbstheilung sagte der Reiter Test dem Anwender deshalb, es gebe
     * keine Konfiguration und es gaelten die Vorgabewerte. */
    /* U9 (Durchgang 01.10.2026): der ERSTE Zustand dieser Anfrage. Bis 0.11.13
     * hatte die Selbstheilung ihn schon beseitigt, und hier stand "gelesen und
     * in Ordnung" (gemessen, Bericht oberflaeche Nr. 11). */
    $lage = rk_config_lage_anfang();
    $lagetext = array('ok'           => 'PRUEFTEXT.CFG_OK',
                      'kaputt'       => 'PRUEFTEXT.CFG_KAPUTT',
                      'zweitschrift' => 'PRUEFTEXT.CFG_ZWEITSCHRIFT',
                      'leer'         => 'PRUEFTEXT.CFG_LEER');
    $lagewert = array('ok' => 1, 'kaputt' => 0, 'zweitschrift' => 1, 'leer' => 2);
    $add('PRUEF.CFG', isset($lagewert[$lage]) ? $lagewert[$lage] : 2,
         rk_t(isset($lagetext[$lage]) ? $lagetext[$lage] : 'PRUEFTEXT.CFG_LEER'));

    /* ---- 3b. In welcher Zeitzone rechnet das Plugin? ----
     * Bis 0.11.2 setzte es keine. Ohne date.timezone rechnet PHP in UTC,
     * und dann stehen Protokollzeitstempel, der Tageswechsel und die
     * Ruhezeit gegen die Ortszeit verschoben - sichtbar wurde das
     * nirgends. Jetzt steht hier, welche Zone gilt und woher sie kommt. */
    $zone = rk_zeitzone();
    $zq = rk_zeitzone_quelle();
    $add('PRUEF.ZEITZONE', $zq === 'Rueckfall UTC' ? 2 : 1,
         $zq === 'Rueckfall UTC' ? rk_t('PRUEFTEXT.ZONE_RUECKFALL')
                                 : sprintf(rk_t('PRUEFTEXT.ZONE_OK'), $zone, $zq));

    /* ---- 4. Antwortet der eigene Endpunkt? ----
     * Zwischengespeichert, sonst ruft sich der Webserver bei jedem
     * Seitenaufbau selbst auf - und alle Reiter werden mitgerendert.
     * Drei Ausgaenge: geantwortet und plausibel, geantwortet und falsch,
     * nicht feststellbar. */
    list($eok, $etext) = rk_test_endpunkt_kurz(300);
    $add('PRUEF.ENDPUNKT', $eok, $etext);

    /* ---- 5. Passen Reiterleiste, Bereiche und Positivliste zusammen? ----
     * Drei Stellen in der eigenen Datei, gegeneinander gezaehlt. Die
     * Leiste ist ausgeschrieben und kann deshalb auseinanderlaufen. */
    $idx = __DIR__ . '/index.php';
    $q = is_file($idx) ? (string) @file_get_contents($idx) : '';
    $leiste = preg_match_all('/data-ziel="(tab-[a-z]+)"/', $q, $m1) ? $m1[1] : array();
    $bereich = preg_match_all('/ id="(tab-[a-z]+)"/', $q, $m2) ? $m2[1] : array();
    $liste = preg_match('/\$rk_reiter = array\((.*?)\);/s', $q, $m3)
        ? preg_match_all("/'([a-z]+)'\s*=>/", $m3[1], $m4) ? $m4[1] : array()
        : array();
    $liste = array_map(function ($x) { return 'tab-' . $x; }, $liste);
    sort($leiste); sort($bereich); sort($liste);
    if (!$leiste || !$bereich || !$liste) {
        $add('PRUEF.REITER', 0, sprintf(rk_t('PRUEFTEXT.REITER_LEER'),
            count($leiste), count($bereich), count($liste)));
    } else {
        $gleich = ($leiste === $bereich && $leiste === $liste);
        $add('PRUEF.REITER', $gleich ? 1 : 0,
             sprintf(rk_t('PRUEFTEXT.REITER_ANZ'), count($leiste), count($bereich), count($liste)));
    }

    /* ---- 6. Tragen ALLE Formulare das Merkmal? ----
     * Ein Formular vergisst man. Gezaehlt wird in der eigenen Datei. */
    $formulare = substr_count($q, '<form ');
    preg_match_all('/<form .*?<\/form>/s', $q, $je);
    $merkmale = count(preg_grep('/name="formtoken"/', $je[0]));
    if ($formulare === 0) {
        $add('PRUEF.FORMULAR', 0, rk_t('PRUEFTEXT.FORM_KEINE'));
    } else {
        $add('PRUEF.FORMULAR', $formulare === $merkmale ? 1 : 0,
             sprintf(rk_t('PRUEFTEXT.FORM_ANZ'), $formulare, $merkmale));
    }

    /* ---- 7. Stimmt die Themenliste mit dem Sendecode ueberein? ----
     * Die Tabelle im Reiter MQTT ist die ANLEITUNG. Verglichen wird gegen
     * das, was rk_mqtt_werte() bei einem voll besetzten Raum wirklich
     * erzeugt - nicht gegen den Quelltext. */
    list($mok, $mtext) = rk_test_themen_vergleich();
    $add('PRUEF.THEMEN', $mok, $mtext);

    // 0.11.45: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $rk_hb = rk_pruef_praefix_haus($cfg);
    $add('HAUSBEREICH.F_TEST', $rk_hb[0] === -1 ? 2 : $rk_hb[0], $rk_hb[1]);

    /* ---- 7a. Gruppe 3 / MQTT (0.11.21): ist jeder Name der Namenstabelle ein gesendetes Thema? ---- */
    list($nok, $ntext) = rk_test_namen_vergleich();
    $add('PRUEF.NAMEN', $nok, $ntext);

    /* ---- 7b. Nachtwelle N9 (0.11.22): stehen unter MQTT-Gateway V2 die Haken der Hakenliste mit dem richtigen
     * Noncached? Liest config/system/subscriptions.json; unter V1 und bei ausgeschaltetem MQTT ein Hinweis (2). ---- */
    list($v2s, $v2t) = rk_v2_haken_lage();
    $add('PRUEF.V2_HAKEN', $v2s, $v2t);

    /* ---- 8. Sind die Vorlagen wohlgeformt? ----
     * Eine kaputte Vorlage merkt der Anwender sonst erst in Loxone Config. */
    /* SimpleXML liegt auf Debian im Paket php-xml. Es steht seit 0.11.3 in
     * dpkg/apt - aber ein Paket, das der Installer nicht nachziehen
     * konnte, darf nicht den ganzen Reiter Test mit einem Fatal error
     * umbringen. Dieselbe Wache wie bei curl, und der dritte Ausgang:
     * "konnte nicht pruefen" ist weder Haken noch Kreuz. */
    if (!function_exists('simplexml_load_string')) {
        $add('PRUEF.VORLAGE', 2, rk_t('PRUEFTEXT.VORLAGE_KEIN_XML'));
    } elseif (!rk_raeume()) {
        $add('PRUEF.VORLAGE', 2, rk_t('PRUEFTEXT.VORLAGE_LEER'));
    } else {
        list($vn, $vi) = rk_vorlage();
        $vorher = libxml_use_internal_errors(true);
        $x = simplexml_load_string($vi);
        $fehler = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);
        /* Der Haken hing bis 0.11.2 allein an "wohlgeformt". Eine Vorlage
         * mit null Eingaengen ist wohlgeformt und trotzdem unbrauchbar -
         * die Zahl wurde ausgegeben, aber nicht beurteilt. */
        $cmds = $x !== false ? count($x->VirtualInHttpCmd) : 0;
        $add('PRUEF.VORLAGE', ($x !== false && $cmds > 0) ? 1 : 0,
             $x !== false ? sprintf(rk_t('PRUEFTEXT.VORLAGE_OK'), $vn, $cmds)
                          : (count($fehler) ? trim($fehler[0]->message)
                                            : rk_t('PRUEFTEXT.VORLAGE_UNLESBAR')));
    }

    /* ---- 9. Liest der Assistent den Messwert aus der richtigen Zeile? ----
     * Diese Zeile braucht KEINEN Miniserver. Sie fuehrt rk_wert_pfad() vier
     * erfundene Antworten vor - genau darum steht die Funktion seit 0.11.1
     * fuer sich und nicht mehr in rk_ms_probe(): dort waere sie am Geraet
     * nur mit laufendem Miniserver messbar gewesen, also gar nicht.
     *
     * Die beiden Gegenfaelle sind die eigentliche Ware. Ein Statuscode ist
     * eine tadellose Zahl, ein Funkpegel auch - beide sind keine
     * Raumtemperatur. Nimmt der Assistent sie, traegt er einen Pfad ein,
     * der jahrelang plausibel falsche Werte liefert. */
    $ff = array(
        array('LL.value', array('LL' => array('control' => 'dev/sps/io/x/all',
              'value' => '21.4 Grad', 'Code' => '200')), 1),
        array('daten.zustand.aktuell', array('daten' => array('zustand' =>
              array('aktuell' => '21.4', 'code' => '200'))), 1),
        array('', array('LL' => array('value' => 'keine Verbindung',
              'Code' => '200')), 0),
        array('', array('LL' => array('value' => 'keine Verbindung',
              'signal' => '-67', 'battery' => '87', 'Code' => '200')), 0),
        /* Der fuenfte Fall traegt GAR KEIN value - sonst entscheidet immer
         * schon die value-Regel, und die Namensliste (code, control, uuid,
         * ...) wird nie befragt. Genau daran blieb die Eichung dieser Zeile
         * am 29.08.2026 zunaechst gruen: vier Faelle, und keiner betrat die
         * Stelle, die er pruefen sollte. */
        array('', array('LL' => array('Code' => '200',
              'control' => 'dev/sps/io/x/all')), 0),
    );
    $fehl = 0;
    foreach ($ff as $f) {
        list($sok, $spfad, $swert) = rk_wert_pfad($f[1]);
        if ((int) $sok !== (int) $f[2] || $spfad !== $f[0]) { $fehl++; }
    }
    $add('PRUEF.WERTPFAD', $fehl === 0 ? 1 : 0,
         sprintf(rk_t('PRUEFTEXT.WERTPFAD_N'), count($ff) - $fehl, count($ff)));

    /* ---- 10. Tragen die Texte der Meldungslisten keine Auszeichnung? ----
     * Regeln/04 (Fensterbilanz 0.12.1): Meldungen werden maskiert ausgegeben,
     * ein <b> darin steht woertlich da. Bis 0.11.13 traf das drei Texte je
     * Sprache, sichtbar bei jeder abgewiesenen Sicherung (gemessen, Bericht
     * oberflaeche Nr. 7). Gelesen wird der Quelltext der Oberflaeche: welche
     * Sprachschluessel gehen in eine der vier Listen? Eine gepflegte zweite
     * Liste liefe davon weg. */
    $mschl = array();
    if (preg_match_all('/\$rk_(?:meldungen|fehler|stoerung|abrufhinweise)\[\]\s*=\s*(?:sprintf\(\s*)?rk_t\(\'([A-Z_]+\.[A-Z0-9_]+)\'\)/',
                       $q, $mm)) {
        $mschl = array_values(array_unique($mm[1]));
    }
    $mfalsch = array();
    foreach ($mschl as $ms) {
        if (strpos(rk_t($ms), '<') !== false) { $mfalsch[] = $ms; }
    }
    if (!$mschl) {
        $add('PRUEF.MELDTEXT', 2, rk_t('PRUEFTEXT.MELD_KEINE'));
    } else {
        $add('PRUEF.MELDTEXT', $mfalsch ? 0 : 1, $mfalsch
            ? sprintf(rk_t('PRUEFTEXT.MELD_FALSCH'), count($mfalsch), implode(', ', array_slice($mfalsch, 0, 4)))
            : sprintf(rk_t('PRUEFTEXT.MELD_OK'), count($mschl)));
    }

    /* ---- 11. Sprachausgabe (Nr. 36 b, seit 0.11.15) ----
     * Alexa-NG/Chromecast werden mit selftest=1 gefragt (spricht nicht), der Music
     * Server nie - eine Probe dort spraeche. Aus ist ein Strich, kein Haken. */
    list($aok, $atext) = rk_pruefe_ansage(true);
    $add('PRUEF.ANSAGE', $aok, $atext);

    /* ---- 12. Raumwerte aus haus/klima (0.11.40, R2) ---- */
    list($rk_hk, $rk_hkt) = rk_pruefe_haus_klima();
    $add('PRUEF.HAUS_KLIMA', $rk_hk, $rk_hkt);
    /* ---- 13. Aussenwerte aus haus/wetter (0.11.40, R3) ---- */
    list($rk_hw, $rk_hwt) = rk_pruefe_haus_wetter();
    $add('PRUEF.HAUS_WETTER', $rk_hw, $rk_hwt);
    /* ---- 14. Anbieter haus/raumklima (0.11.40, R4): am Broker nachgelesen ---- */
    list($rk_ha, $rk_hat) = rk_pruefe_haus_anbieter();
    $add('PRUEF.HAUS_ANBIETER', $rk_ha, $rk_hat);
    /* ---- 15. Sonnenlast der Fensterbilanz (0.11.40, R5) ---- */
    list($rk_hs, $rk_hst) = rk_pruefe_haus_sonne();
    $add('PRUEF.HAUS_SONNE', $rk_hs, $rk_hst);
    /* ---- 16. Gespeicherte Namen unter haus/ (0.11.44): ein ungueltiger bleibt stehen, wird nicht benutzt, hier rot ---- */
    list($rk_hn, $rk_hnt) = rk_pruefe_haus_namen($cfg);
    $add('PRUEF.HAUS_NAMEN', $rk_hn, $rk_hnt);
    $rk_zm = rk_miniserver_gewaehlt($cfg);
    if ($rk_zm) {
        list($rk_zs, $rk_zt) = mstls_pruefzeile($rk_zm['adresse'], $rk_zm['port'], !empty($rk_zm['https']), true,
            function ($k) { return rk_t($k === 'MSTLS.P_STRENG' ? 'MELD.TLS_MINISERVER' : $k); });
        $add('MSTLS.PRUEF', $rk_zs < 0 ? 2 : $rk_zs, $rk_zt);
    }
    /* ---- Schaubild ---- */
    list($rk_sbz, $rk_sbt) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    $add('SCHAUBILD.REITER', $rk_sbz, $rk_sbt);
    /* ---- 17. Lade-Beanstandungen (0.11.45; Regeln/05, Sicherungsmodul 1.3.0): rot, solange ein gespeicherter Wert beim
     * Laden nicht so gilt, wie er gespeichert ist ---- */
    $rk_lb = rk_lade_b(false);
    $rk_la = rk_lade_beanstandungen(null, false);
    $add('SICHERUNG.K_LADE_FRAGE', $rk_la ? 0 : 1,
        $rk_la ? implode(' ', sicherung_lade_saetze($rk_lb, $rk_la)) : sicherung_t('K_LADE_KEINE', $rk_lb));

    return $z;
}

/**
 * Der Endpunktaufruf, zwischengespeichert.
 *
 * Drei Ausgaenge, und der dritte ist der wichtige: "ich kann es nicht
 * messen" darf nicht wie "in Ordnung" aussehen.
 */
function rk_test_endpunkt_kurz($sekunden = 300)
{
    $p = rk_paths();
    $cache = $p['datadir'] . '/.endpunkt_probe';
    if (is_file($cache) && (time() - (int) filemtime($cache)) < $sekunden) {
        $d = json_decode((string) @file_get_contents($cache), true);
        if (is_array($d) && isset($d['ok'], $d['text'])) {
            return array((int) $d['ok'],
                $d['text'] . ' ' . rk_t('PRUEFTEXT.EP_CACHE'));
        }
    }
    $token = rk_token_lesen();
    if ($token === '') {
        return array(2, rk_t('PRUEFTEXT.EP_KEIN_TOKEN'));
    }
    $url = rk_endpunkt() . '?token=' . rawurlencode($token) . '&aktion=status';
    /* U12 (Durchgang 01.10.2026): drei Sekunden, nicht acht (Regeln/04). War der
     * Endpunkt nicht erreichbar, wartete der Anwender 8,1 s vor dem Reiter Test
     * (gemessen, Bericht oberflaeche Nr. 14). */
    $ctx = stream_context_create(array('http' => array(
        'timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0)));
    $text = @file_get_contents($url, false, $ctx);
    if ($text === false) {
        /* Nicht feststellbar - der eingebaute PHP-Server etwa ist einlaeufig
         * und kann sich nicht selbst rufen. Das sagt nichts ueber den
         * Endpunkt, und ein rotes Kreuz waere hier eines, das nichts
         * bedeutet. */
        $erg = array(2, rk_t('PRUEFTEXT.EP_STUMM'));
    } elseif (strpos($text, 'RAUMKLIMA;') === 0) {
        $erg = array(1, sprintf(rk_t('PRUEFTEXT.EP_OK'), strlen($text)));
    } else {
        $erg = array(0, sprintf(rk_t('PRUEFTEXT.EP_FALSCH'),
                        substr(trim($text), 0, 60)));
    }
    @file_put_contents($cache, json_encode(array('ok' => $erg[0], 'text' => $erg[1])));
    return $erg;
}

/** Die Tabelle im Reiter MQTT gegen das, was wirklich gesendet wird. */
function rk_test_themen_vergleich()
{
    $stand = rk_stand();
    if (empty($stand['raeume'])) {
        return array(2, rk_t('PRUEFTEXT.THEMEN_KEIN_ABBILD'));
    }
    $gesendet = array();
    foreach (array_keys(rk_mqtt_werte($stand)) as $k) {
        $gesendet[preg_replace('/^raum\d+\//', 'raumN/', $k)] = true;
    }
    $tabelle = rk_mqtt_themen();
    $fehlt_tab = array_diff(array_keys($gesendet), array_keys($tabelle));
    $fehlt_send = array_diff(array_keys($tabelle), array_keys($gesendet));
    $n = count($gesendet);
    if ($n === 0) { return array(0, rk_t('PRUEFTEXT.THEMEN_KEINE')); }
    if (!$fehlt_tab && !$fehlt_send) {
        /* Seit 0.11.5 steht dabei, wie viele davon retained hinausgehen -
         * sonst ist die Zusage im Reiter Loxone eine Behauptung. */
        $ret = 0;
        foreach (array_keys($gesendet) as $rk_t2) {
            if (rk_mqtt_retain($rk_t2)) { $ret++; }
        }
        return array(1, sprintf(rk_t('PRUEFTEXT.THEMEN_GLEICH'), $n, $ret));
    }
    /* Ein Thema, das nur bei besonderer Einrichtung entsteht (Zuluft,
     * Aussenmittel), fehlt in der Sendemenge zu Recht. Gemeldet wird
     * deshalb nur die andere Richtung als Kreuz. */
    if ($fehlt_tab) {
        return array(0, sprintf(rk_t('PRUEFTEXT.THEMEN_FEHLT_TAB'),
            $n, count($fehlt_tab), implode(', ', array_slice($fehlt_tab, 0, 5))));
    }
    return array(2, sprintf(rk_t('PRUEFTEXT.THEMEN_FEHLT_SEND'), $n, count($fehlt_send)));
}

/**
 * Gruppe 3 / MQTT (0.11.21): die Namenstabelle (rk_mqtt_namen()) gegen das, was wirklich gesendet wird.
 * Jeder Name der Tabelle muss ein Thema sein, das rk_mqtt_werte() bei diesem Abbild erzeugt, und der Name
 * muss aus Praefix und Thema entstehen wie im Gateway. Ohne Abbild wird gegen die Themenliste
 * (rk_mqtt_themen()) verglichen - das ist dann ausdruecklich gesagt. Bauart ab-Linie (Eichung B58).
 */
function rk_test_namen_vergleich()
{
    $namen = array();
    foreach (rk_mqtt_namen() as $z) {
        if ($z['gruppe'] === 'bestand') { continue; }
        $namen[$z['thema']] = $z['name'];
    }
    $n = count($namen);
    if ($n === 0) { return array(0, rk_t('PRUEFTEXT.THEMEN_KEINE')); }
    $c = rk_config(false);
    $praefix = trim((string) $c['mqtt_topic'], '/');
    $stand = rk_stand();
    $mit_abbild = !empty($stand['raeume']);
    $soll = $mit_abbild ? rk_mqtt_werte($stand) : rk_mqtt_themen();
    $fehlt = array();
    foreach ($namen as $thema => $name) {
        $schluessel = $mit_abbild ? $thema : preg_replace('#^raum[0-9]+/#', 'raumN/', $thema);
        if (!array_key_exists($schluessel, $soll)
            || $name !== str_replace(array('/', ' ', '%'), '_', $praefix . '/' . $thema)) {
            $fehlt[] = $name;
        }
    }
    if ($fehlt) {
        return array(0, sprintf(rk_t('PRUEFTEXT.NAMEN_FEHLT'), $n, count($fehlt),
                                implode(', ', array_slice($fehlt, 0, 5))));
    }
    return array(1, $mit_abbild ? sprintf(rk_t('PRUEFTEXT.NAMEN_GLEICH'), $n)
                                : sprintf(rk_t('PRUEFTEXT.NAMEN_TABELLE'), $n));
}

/**
 * Der Pruefstand fuer die Sicherung - DREI Faelle, und der erste ist der,
 * den man vergisst.
 *
 * Genau dieser Knopf haette den Befund vom 26.08.2026 aus dem WiFi-Scanner
 * beim ersten Klick gemeldet: dort wies xx_sicherung_lesen() die Datei ab,
 * die zwei Zeilen vorher dieselbe Bibliothek erzeugt hatte.
 *
 * Geschrieben wird dabei NICHTS - geprueft wird nur die Leseseite.
 */
function rk_test_sicherung()
{
    /* 0.11.40 (fremder Pruefer A4): ueber das gemeinsame Sicherungsmodul, dieselben Wege wie die beiden Knoepfe.
     * Bis 0.11.39 rief dieser Test rk_sicherung_bauen() und rk_sicherung_lesen(), die es seit 0.11.36 nicht mehr
     * gibt: "Sicherung pruefen" endete mit einem Fatal error (gemessen 21.11.2026 unter PHP 7.4.33 und 8.4.27).
     * Jetzt baut rk_sicherung_daten() die Datei wie "Einstellungen sichern", und sicherung_lesen() prueft sie gegen
     * die geltende Konfiguration wie "Einstellungen zurueckspielen" - ohne zu schreiben. Dass nichts geschrieben
     * wurde, wird am Ende an der Datei gemessen, nicht behauptet. */
    $o = array();
    $cfg = rk_config();
    $pfad = rk_paths()['config'];
    $vorher = is_file($pfad) ? (string) @file_get_contents($pfad) : null;
    $b = rk_sicherung_beschreibung();
    $bean = function ($r) {
        $a = array();
        foreach ($r['beanstandet'] as $x) { $a[] = '   ' . strip_tags($x['name'] . ': ' . $x['text']); }
        return $a;
    };

    $o[] = '--- Fall 1: die eigene Ausgabe wieder einlesen ---';
    $eigen = sicherung_json(rk_sicherung_daten(null));
    $o[] = 'erzeugt: ' . strlen($eigen) . ' Zeichen';
    $r1 = sicherung_lesen($b, $eigen, $cfg);
    if (!$r1['ok']) {
        $o[] = 'FEHLGESCHLAGEN - die eigene Datei wird abgewiesen:';
        foreach ($bean($r1) as $z) { $o[] = $z; }
    } else {
        $o[] = 'uebernommen, ' . (int) $r1['anzahl'] . ' Werte. In Ordnung.';
        $abw = array();
        $n = 0;
        foreach (rk_vorgaben() as $k => $v) {
            /* Nie aus einer Datei: der Vermerk ansage_token_herkunft; die Sprechtoken im Block tts stehen in
             * keiner Sicherung - verglichen wird der Block ohne sie. */
            if ($k === 'ansage_token_herkunft') { continue; }
            $n++;
            $a = isset($cfg[$k]) ? $cfg[$k] : $v;
            $z = (is_array($r1['neu']) && array_key_exists($k, $r1['neu'])) ? $r1['neu'][$k] : null;
            if ($k === 'tts' && is_array($a) && is_array($z)) {
                $a = ansage_sicherung_bereinigen($a);
                $z = ansage_sicherung_bereinigen($z);
            }
            if (json_encode($a) !== json_encode($z)) { $abw[] = $k; }
        }
        $o[] = $abw
            ? 'ACHTUNG: ' . count($abw) . ' Wert(e) kamen anders zurueck: ' . implode(', ', array_slice($abw, 0, 8))
            : 'Alle ' . $n . ' Werte kamen zeichengenau zurueck (die Sprechtoken stehen nie in einer Sicherung).';
    }

    $o[] = '';
    $o[] = '--- Fall 1b: dieselbe Datei MIT Zugangsdaten ---';
    /* Erfundene Zugangsdaten, nicht die echten: der Reiter Test darf kein
     * Passwort auf den Bildschirm bringen, das jemand mitliest. */
    $probe = array('benutzer' => 'probe', 'passwort' => 'nur-fuer-den-test');
    $mit = sicherung_json(rk_sicherung_daten($probe));
    $rm = sicherung_lesen($b, $mit, $cfg);
    if (!$rm['ok']) {
        $o[] = 'FEHLGESCHLAGEN - die eigene Datei mit Zugangsdaten wird abgewiesen:';
        foreach ($bean($rm) as $z) { $o[] = $z; }
    } else {
        $o[] = 'uebernommen, ' . (int) $rm['anzahl'] . ' Werte.';
        $zm = isset($rm['teile']['zugang']) ? $rm['teile']['zugang'] : null;
        $o[] = (is_array($zm) && isset($zm['benutzer'], $zm['passwort']) && $zm['benutzer'] === 'probe'
                && $zm['passwort'] === 'nur-fuer-den-test')
            ? 'Zugangsdaten kamen zeichengenau zurueck.'
            : 'ACHTUNG: die Zugangsdaten kamen NICHT zurueck.';
        $o[] = (is_array($rm['neu']) && array_key_exists('zugang', $rm['neu']))
            ? 'ACHTUNG: die Zugangsdaten stehen in der KONFIGURATION - sie'
              . ' gehoeren nach geheim.json, nicht in raumklima.json.'
            : 'Und sie stehen richtigerweise NICHT in der Konfiguration.';
        $o[] = strpos($mit, 'nur-fuer-den-test') !== false
            ? 'Der Kopf der Datei sagt: ' . (strpos($mit, 'UND Benutzername') !== false
                ? 'Zugangsdaten enthalten - richtig.'
                : 'ACHTUNG - er verschweigt sie.')
            : 'ACHTUNG: das Passwort steht gar nicht in der Datei.';
    }
    /* Geprueft wird die STRUKTUR, nicht ein Wort (bis 0.11.2 schlug strpos() auf den eigenen Kopfschluessel
     * '_zugangsdaten' an). */
    $ohne = rk_sicherung_daten(null);
    $o[] = (is_array($ohne) && !array_key_exists('zugang', $ohne)
            && isset($ohne['_zugangsdaten']) && $ohne['_zugangsdaten'] === 'nein')
        ? 'KONTROLLFALL ohne Haken: kein Schluessel zugang, und der Kopf sagt es.'
        : 'ACHTUNG: ohne Haken stehen trotzdem Zugangsdaten darin.';

    $o[] = '';
    $o[] = '--- Fall 2: eine halb gueltige eigene Datei ---';
    /* Ein gueltiger Wert, ein ungueltiger und ein unbekannter Schluessel: das Modul verwirft den unbekannten mit
     * Namen und weist die Datei wegen des ungueltigen ab - eine halb gueltige Datei aendert nichts. */
    $r2 = sicherung_lesen($b, json_encode(array('_plugin' => 'raumklima', 'takt' => 600, 'mindest' => 99,
                                                'fremdes_feld' => 1)), $cfg);
    $o[] = !$r2['ok']
        ? 'richtig ABGEWIESEN, ' . count($r2['beanstandet']) . ' Beanstandung(en):'
        : 'FEHLGESCHLAGEN - eine halb gueltige Datei wurde uebernommen.';
    foreach ($bean($r2) as $z) { $o[] = $z; }
    $o[] = in_array('fremdes_feld', (array) $r2['verworfen'], true)
        ? 'Der unbekannte Schluessel fremdes_feld wird verworfen und genannt.'
        : 'ACHTUNG: der unbekannte Schluessel fremdes_feld wird nicht genannt.';

    $o[] = '';
    $o[] = '--- Fall 3: eine fremde Sicherung ---';
    foreach (array('Kennzeichen eines anderen Plugins' => array('_plugin' => 'wifiscanner', 'wi_host' => 'x'),
                   'ganz ohne Kennzeichen' => array('wi_host' => 'x', 'wi_port' => 8080)) as $bez => $d) {
        $r3 = sicherung_lesen($b, json_encode($d), $cfg);
        $o[] = sprintf('  %-32s %s', $bez, !$r3['ok'] ? 'richtig ABGEWIESEN' : 'FEHLGESCHLAGEN - uebernommen');
    }

    $o[] = '';
    $o[] = '--- Fall 4: Werte, die das Formular abweisen wuerde ---';
    foreach (array('{"mqtt_topic":"raumklima/#"}'      => 'MQTT-Thema mit Filterzeichen',
                   '{"quelle":"file:///etc/passwd"}'   => 'Adresse ohne http',
                   '{"raeume":5}'                      => 'raeume als Zahl',
                   '{"aktionstoken":{"x":1}}'          => 'Wortzeichen als Feld',
                   '{"zugang":"nur ein Wort"}'         => 'Zugangsdaten als Zeichenkette') as $roh => $bez) {
        $d = json_decode($roh, true);
        $rx = sicherung_lesen($b, json_encode(array('_plugin' => 'raumklima') + $d), $cfg);
        $o[] = sprintf('  %-32s %s', $bez, !$rx['ok'] ? 'abgewiesen' : 'DURCHGELASSEN - das ist ein Fehler');
    }

    $o[] = '';
    $nachher = is_file($pfad) ? (string) @file_get_contents($pfad) : null;
    $o[] = $nachher === $vorher
        ? 'Geschrieben wurde bei diesem Test nichts: die Konfiguration ist byte-gleich mit dem Stand davor.'
        : 'ACHTUNG: die Konfiguration hat sich waehrend des Tests veraendert.';
    return implode("\n", $o);
}

/** Der Rechenkern gegen die hinterlegten Lehrbuchwerte. */
function rk_test_selbsttest()
{
    list($anzahl, $fehl, $text) = rk_selbsttest();
    return $text . "\n\n"
        . ($fehl === 0
            ? 'Alle ' . $anzahl . ' Faelle stimmen. Die Rechnung ist in Ordnung; '
              . 'was jetzt noch schiefgehen kann, liegt an den Quellen.'
            : $fehl . ' von ' . $anzahl . ' Faellen stimmen NICHT. Das ist ein '
              . 'Fehler im Plugin, nicht in deiner Einstellung - bitte melden.');
}

/** Jede eingetragene Quelle einmal holen und die Pfade nachschlagen. */
function rk_test_quellen()
{
    $cfg = rk_config();
    $o = array();
    $gemeinsam = null;

    if (trim((string) $cfg['quelle']) !== '') {
        $o[] = 'Gemeinsame Quelle: ' . $cfg['quelle'];
        list($d, $m) = rk_holen($cfg['quelle'], true);
        $gemeinsam = $d;
        if ($d === null) {
            $o[] = '  FEHLER: ' . rk_test_klartext($m);
        } else {
            $o[] = '  Antwort gelesen, ' . count($d) . ' Eintraege auf oberster Ebene.';
            $o[] = '  Oberste Schluessel: ' . implode(', ', array_slice(array_keys($d), 0, 12));
        }
        $o[] = '';
    }

    $raeume = rk_raeume();
    if (!$raeume) {
        $o[] = 'Es ist noch kein Raum vollstaendig eingetragen (Name und mindestens ein Pfad).';
        return implode("\n", $o);
    }

    foreach ($raeume as $nr => $r) {
        $o[] = 'Raum ' . $nr . ': ' . $r['name']
             . '  [' . $r['art'] . ', '
             . ($r['einheit_t'] === 'F' ? 'Grad Fahrenheit' : 'Grad Celsius') . ', '
             . ($r['einheit_rf'] === 'anteil' ? 'Feuchte als Anteil 0-1' : 'Feuchte in Prozent')
             . ']';
        $eigen = trim((string) $r['quelle']) !== '';
        $daten = null;
        if ($eigen) {
            list($daten, $m) = rk_holen($r['quelle'], true);
            $o[] = '  Eigene Quelle: ' . $r['quelle'];
            if ($daten === null) { $o[] = '  FEHLER: ' . rk_test_klartext($m); }
        } else {
            $daten = $gemeinsam;
            if ($daten === null) { $o[] = '  Keine Daten (gemeinsame Quelle fehlt oder schwieg).'; }
        }
        if (is_array($daten)) {
            foreach (array('pfad_t' => 'Temperatur', 'pfad_rf' => 'Feuchte') as $f => $bez) {
                if (trim((string) $r[$f]) === '') {
                    $o[] = '  ' . $bez . ': kein Pfad eingetragen.';
                    continue;
                }
                $w = rk_pfad($daten, $r[$f]);
                if ($w === null) {
                    $o[] = '  ' . $bez . ': Pfad "' . $r[$f] . '" fuehrt zu nichts.';
                    $o[] = '    ' . rk_test_pfadhilfe($daten, $r[$f]);
                    continue;
                }
                /* Rohwert UND gelesene Zahl. Eine Quelle darf "52%" oder
                 * "24.6 C" liefern; wer die Einheit umstellt, muss sehen,
                 * was daraus geworden ist. */
                $zahl = rk_zahl_aus($w);
                if ($zahl === null) {
                    $o[] = '  ' . $bez . ': Pfad "' . $r[$f] . '" liefert "' . $w
                         . '" - daraus laesst sich keine Zahl lesen.';
                    continue;
                }
                $um = ($f === 'pfad_t')
                    ? rk_temp_c($zahl, $r['einheit_t'])
                    : rk_rf_prozent($zahl, $r['einheit_rf']);
                $anhang = '';
                if ((string) $w !== (string) $zahl) { $anhang = ' (gelesen aus "' . $w . '")'; }
                if (abs($um - $zahl) > 1e-9) {
                    $anhang .= ' (umgerechnet aus ' . $zahl . ')';
                }
                /* Dieselbe Grenze wie im Abruf: unter RK_RF_MIN ist es ein Ausfall (C3). */
                $gut = ($f === 'pfad_t') ? rk_t_gueltig($um) : ($um >= RK_RF_MIN && $um <= 100.0);
                $o[] = '  ' . $bez . ': ' . $um . $anhang
                     . ($gut ? '' : '   ACHTUNG: ausserhalb des gueltigen Bereichs,'
                                  . ' wird als Ausfall behandelt.');
            }
        }
        $o[] = '';
    }
    return implode("\n", $o);
}

/**
 * Der Quellen-Assistent: JEDEN Zahlenwert der Antwort mit vollem Pfad
 * auflisten.
 *
 * Bei zwoelf Raeumen sind zwei bis vier Pfade je Raum abzutippen, und der
 * haeufigste Fehler ist ein Tippfehler eine Ebene zu frueh. Wer die Liste
 * vor sich hat, schreibt ab statt zu raten.
 *
 * Die Obergrenze ist hart: ein Gateway mit hundert Kanaelen liefert sonst
 * eine Seite, die niemand mehr liest.
 */
function rk_test_pfade()
{
    $cfg = rk_config();
    $o = array();
    $quellen = array();
    if (trim((string) $cfg['quelle']) !== '') { $quellen[rk_t('EINST.QUELLE')] = $cfg['quelle']; }
    foreach (rk_raeume() as $nr => $r) {
        if (trim((string) $r['quelle']) !== '') {
            $quellen[rk_t('EINST.RAUM') . ' ' . $nr . ' (' . $r['name'] . ')'] = $r['quelle'];
        }
    }
    if (trim((string) $cfg['aussen_quelle']) !== '') {
        $quellen[rk_t('EINST.AUSSEN_QUELLE')] = $cfg['aussen_quelle'];
    }
    if (!$quellen) {
        return 'Es ist noch keine Adresse eingetragen. Der Assistent kann erst dann'
             . " zeigen, welche Pfade es gibt.
";
    }
    foreach ($quellen as $bez => $url) {
        $o[] = $bez . ': ' . $url;
        list($d, $m) = rk_holen($url, true);
        if ($d === null) { $o[] = '  FEHLER: ' . rk_test_klartext($m); $o[] = ''; continue; }
        $treffer = array();
        rk_test_blaetter($d, '', $treffer, 0);
        if (!$treffer) { $o[] = '  In dieser Antwort steht keine einzige Zahl.'; $o[] = ''; continue; }
        $o[] = '  ' . count($treffer) . ' Zahlenwerte gefunden:';
        $n = 0;
        foreach ($treffer as $pfad => $wert) {
            $o[] = sprintf('    %-44s = %s', $pfad, $wert);
            if (++$n >= 300) { $o[] = '    ... weitere ausgelassen.'; break; }
        }
        $o[] = '';
    }
    $o[] = 'Den passenden Pfad in die Spalte des Raums uebernehmen.';
    return implode("
", $o);
}

/** Rekursiv durch die Antwort - nur Blaetter, die eine Zahl ergeben. */
function rk_test_blaetter($daten, $praefix, &$treffer, $tiefe)
{
    if ($tiefe > 8 || count($treffer) > 400) { return; }
    if (!is_array($daten)) { return; }
    foreach ($daten as $k => $v) {
        $pfad = ($praefix === '') ? (string) $k : $praefix . '.' . $k;
        if (is_array($v)) {
            rk_test_blaetter($v, $pfad, $treffer, $tiefe + 1);
        } elseif (rk_zahl_aus($v) !== null) {
            $treffer[$pfad] = is_string($v) ? '"' . $v . '"  -> ' . rk_zahl_aus($v) : $v;
        }
    }
}

/**
 * Wenn ein Pfad ins Leere fuehrt, ist die haeufigste Ursache ein Tippfehler
 * eine Ebene zu frueh. Deshalb wird gesagt, WO er abbricht und was dort
 * stattdessen steht - das erspart das Raten.
 */
function rk_test_pfadhilfe($daten, $pfad)
{
    $bisher = array();
    foreach (explode('.', (string) $pfad) as $teil) {
        if (is_array($daten) && array_key_exists($teil, $daten)) {
            $daten = $daten[$teil];
            $bisher[] = $teil;
            continue;
        }
        $stelle = $bisher ? implode('.', $bisher) : '(oberste Ebene)';
        if (!is_array($daten)) {
            return 'Bei "' . $stelle . '" steht keine Ebene mehr, sondern ein Wert.';
        }
        $da = array_slice(array_keys($daten), 0, 15);
        return 'Bei "' . $stelle . '" gibt es kein "' . $teil . '". Vorhanden: '
             . implode(', ', $da) . (count($daten) > 15 ? ' ...' : '');
    }
    return '';
}

/** Open-Meteo einmal fragen und die naechsten Stunden zeigen. */
function rk_test_meteo()
{
    $cfg = rk_config();
    if (trim((string) $cfg['breite']) === '' || trim((string) $cfg['laenge']) === '') {
        return 'FEHLER: ' . rk_test_klartext('KEIN_STANDORT');
    }
    $url = rk_meteo_url($cfg['breite'], $cfg['laenge'], 2);
    $o = array('Adresse: ' . $url, '');
    list($d, $m) = rk_holen($url);
    if ($d === null) { return implode("\n", $o) . 'FEHLER: ' . rk_test_klartext($m); }
    list($vor, $m2) = rk_meteo_lesen($d);
    if ($m2 !== '') { return implode("\n", $o) . 'FEHLER: ' . rk_test_klartext($m2); }

    $o[] = count($vor) . ' Stundenwerte erhalten.';
    if (isset($d['timezone'])) { $o[] = 'Zeitzone laut Dienst: ' . $d['timezone']; }
    $o[] = '';
    $o[] = 'Zeit          Temp    rF    absolut';
    $n = 0;
    foreach ($vor as $ts => $w) {
        if ($ts < time() - 3600) { continue; }
        $o[] = sprintf('%-13s %5.1f  %4.0f   %6.2f g/m3',
            date('d.m. H:i', $ts), $w['t'], $w['rf'], (float) rk_absolut($w['t'], $w['rf']));
        if (++$n >= 24) { break; }
    }
    return implode("\n", $o);
}

/** Alles einmal durchrechnen und zeigen, was nach Loxone ginge. */
function rk_test_rechnung()
{
    $stand = rk_abrufen(true);
    $o = array('Abruf um ' . date('H:i:s', (int) $stand['ts']) . '.', '');
    if (isset($stand['aussen']['t'])) {
        $o[] = sprintf('Aussen: %.1f C, %.0f %%, Taupunkt %.1f C, absolut %.2f g/m3',
            $stand['aussen']['t'], $stand['aussen']['rf'],
            (float) rk_taupunkt($stand['aussen']['t'], $stand['aussen']['rf']),
            (float) rk_absolut($stand['aussen']['t'], $stand['aussen']['rf']));
    } else {
        $o[] = 'Aussen: keine Werte.';
    }
    $o[] = 'Vorhersagestunden: ' . (int) $stand['vorher_n'];
    if (!empty($stand['meldungen'])) {
        $o[] = '';
        $o[] = 'Meldungen:';
        foreach ($stand['meldungen'] as $k => $m) {
            $o[] = '  ' . $k . ': ' . rk_test_klartext($m);
        }
    }
    $o[] = '';
    $o[] = '--- Die Zeilen, die der Miniserver bekommt ---';
    $o[] = rtrim(rk_zeile($stand));
    return implode("\n", $o);
}

/** Was tatsaechlich veroeffentlicht wuerde. */
function rk_test_mqtt()
{
    $cfg = rk_config();
    $z = rk_mqtt_zustand();
    $o = array();
    $o[] = 'Gateway in der general.json gefunden: ' . ($z['gefunden'] ? 'ja' : 'NEIN');
    $o[] = 'Autostart: ' . ($z['autostart'] ? 'ja' : 'NEIN');
    $o[] = 'UDP-Eingangsport: ' . ($z['udpport'] ? $z['udpport'] : '- keiner -');
    $o[] = 'Veroeffentlichen im Plugin: ' . ($cfg['mqtt_ein'] ? 'ein' : 'aus');
    $o[] = '';
    if (!$z['autostart']) {
        $o[] = 'Hinweis: Solange das Gateway nicht auf Autostart steht, hoert niemand zu.';
        $o[] = 'Das steht in LoxBerry unter System, MQTT Gateway.';
        $o[] = '';
    }
    $o[] = '--- Diese Themen wuerden gesendet ---';
    $praefix = trim((string) $cfg['mqtt_topic'], '/');
    foreach (rk_mqtt_werte(rk_stand()) as $k => $v) {
        if ($v === null || $v === '') { continue; }
        $o[] = $praefix . '/' . $k . '  =  ' . $v;
    }
    /* M7: dieser Knopf sendet den VOLLEN Satz, nicht nur die Aenderungen. */
    if (rk_mqtt_senden(rk_stand(), null, true)) {
        $o[] = '';
        $o[] = 'Gesendet. Ob es angekommen ist, sagt der MQTT Finder in LoxBerry.';
    }
    return implode("\n", $o);
}

/** Den eigenen Endpunkt aufrufen - so, wie der Miniserver es taete. */
function rk_test_endpunkt()
{
    $url = rk_endpunkt() . '?token=' . rk_token() . '&aktion=status';
    $o = array('Aufruf: ' . $url, '');
    $ctx = stream_context_create(array('http' => array('timeout' => 10, 'ignore_errors' => true)));
    $text = @file_get_contents($url, false, $ctx);
    if ($text === false) {
        $o[] = 'FEHLER: der Endpunkt war nicht erreichbar.';
        $o[] = 'Das kann am Hostnamen liegen - der Miniserver braucht denselben Namen,';
        $o[] = 'unter dem der LoxBerry bei ihm eingetragen ist.';
        return implode("\n", $o);
    }
    $o[] = $text;
    /* Ein falsches Wortzeichen MUSS abgewiesen werden. Wird das hier nicht
     * bestaetigt, steht der Endpunkt offen - und das ist wichtiger als
     * jedes andere Ergebnis auf dieser Seite. */
    $o[] = '';
    $o[] = '--- Gegenprobe mit falschem Wortzeichen ---';
    $falsch = @file_get_contents(rk_endpunkt() . '?token=falsch&aktion=status', false, $ctx);
    $o[] = ($falsch !== false && strpos((string) $falsch, 'GRUND=TOKEN') !== false)
        ? 'Richtig abgewiesen.'
        : 'ACHTUNG: der Endpunkt hat NICHT abgewiesen. Antwort: ' . substr((string) $falsch, 0, 200);
    return implode("\n", $o);
}

/**
 * Die Testansage (Nr. 36 b, seit 0.11.15): ein fester Satz aus der Sprachdatei
 * ueber die eingestellte Ausgabeart, unabhaengig von den Anlaessen. Ins
 * Protokoll nur die Kurzform - nie Text oder Token.
 */
function rk_test_ansage()
{
    $k = rk_ansage_k();
    $r = ansage_testansage(rk_ansage_vor_ort(), $k);
    rk_log('Testansage: ' . ansage_kurz($r));
    if ($r['stand'] === 1) { return rk_t('TEST.ANSAGE_OK'); }
    if ($r['stand'] === -1) { return sprintf(rk_t('TEST.ANSAGE_NICHTS'), ansage_kennung_text($r['kennung'], $k)); }
    return sprintf(rk_t('TEST.ANSAGE_FEHL'), ansage_kennung_text($r['kennung'], $k));
}

function rk_test_klartext($kuerzel)
{
    $t = rk_t('MELD.' . $kuerzel);
    return $t === 'MELD.' . $kuerzel ? $kuerzel : $t;
}
