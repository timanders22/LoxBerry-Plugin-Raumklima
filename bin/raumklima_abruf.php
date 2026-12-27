<?php
/* ---- Die Sperre steht seit 0.11.2 NICHT MEHR HIER ----
 *
 * Sie sass bis 0.11.1 an dieser Stelle und schuetzte damit genau einen
 * Aufrufer: dieses Skript. rk_abrufen() wird aber von sechs weiteren
 * Stellen gerufen - html/index.php (?aktion=abrufen), htmlauth/index.php
 * (dreimal) und rk_test.php -, und keine davon nahm ein Schloss. Ein
 * Cron-Lauf und ein gleichzeitiger Knopfdruck ueberschrieben einander die
 * Messpunkte; gemessen am 30.08.2026.
 *
 * Jetzt sitzt sie in rk_abrufen() selbst, also an der Stelle, die den
 * Verlauf liest und schreibt. Sie hier ZUSAETZLICH zu halten waere kein
 * doppelter Boden, sondern eine Falle: `flock` auf denselben Ablauf mit
 * zwei Kennungen aus DEMSELBEN Prozess blockiert auf Linux.
 *
 * Wer nicht drankommt, bekommt dort den letzten Stand zurueck. Fuer dieses
 * Skript heisst das: keine Meldungen, Rueckgabewert 0 - dasselbe Verhalten
 * wie vorher, nur eine Ebene tiefer entschieden.
 */

/**
 * Raumklima - der regelmaessige Abruf
 *
 * Wird von cron.05min aufgerufen. Holt die Quellen, rechnet und
 * veroeffentlicht ueber MQTT. Der eingestellte Takt entscheidet, ob wirklich
 * geholt wird - rk_abrufen(false) kehrt vorher um.
 *
 * Bewusst OHNE Shebang: aufgerufen wird ausdruecklich ueber php. Ein Shebang
 * verspraeche Ausfuehrbarkeit, die nach einem misslungenen Update fehlen kann.
 *
 * Aufrufe:
 *   raumklima_abruf.php              regulaer, Takt wird beachtet
 *   raumklima_abruf.php --sofort     Takt uebergehen
 *   raumklima_abruf.php --selbsttest nur rechnen, nichts holen
 *   raumklima_abruf.php --mqtt-leeren aus der Deinstallation: zurueckbehaltene
 *                                    Themen leeren (rk_mqtt_leeren())
 */

/* Die Bibliothek: welche Lage gilt, entscheidet der eigene Ablageort.
 * Installiert liegt diese Datei unter <Wurzel>/bin/plugins/<ordner>; dann
 * zuerst $LBHOMEDIR (Regeln/03, Stufe 1), danach der eigene Ort. Sonst ist es
 * ein ausgepacktes Archiv, und es gilt nur dessen eigene Bibliothek.
 *
 * Bis 0.11.10 standen drei Kandidaten der Reihe nach da: ohne LBHOMEDIR hiess
 * der erste '/webfrontend/html/plugins/bin/rk_lib.php' ab der
 * Laufwerkswurzel, und der zweite rechnete drei Ebenen ueber einem Archiv -
 * was dort lag, lief als Bibliothek (in WSL gemessen,
 * Pruefung-Raumklima-0.11.11, Faelle T3 und T11). Bauart tb_cron.php
 * (Spotpreis-Tibber 0.9.19). */
if (basename(dirname(__DIR__)) === 'plugins' && basename(dirname(dirname(__DIR__))) === 'bin') {
    $rk_kandidaten = array();
    $rk_h = getenv('LBHOMEDIR');
    if ($rk_h) {
        $rk_kandidaten[] = rtrim($rk_h, '/') . '/webfrontend/html/plugins/'
            . basename(__DIR__) . '/rk_lib.php';
    }
    $rk_kandidaten[] = dirname(dirname(dirname(__DIR__))) . '/webfrontend/html/plugins/'
        . basename(__DIR__) . '/rk_lib.php';
} else {
    $rk_kandidaten = array(dirname(__DIR__) . '/webfrontend/html/rk_lib.php');
}
$rk_lib = null;
foreach ($rk_kandidaten as $rk_k) {
    if (is_file($rk_k)) { $rk_lib = $rk_k; break; }
}
if ($rk_lib === null) {
    fwrite(STDERR, "rk_lib.php wurde nicht gefunden.\n");
    exit(2);
}
require_once $rk_lib;

$rk_argv = isset($argv) ? $argv : array();

if (in_array('--selbsttest', $rk_argv, true)) {
    list($rk_n, $rk_f, $rk_text) = rk_selbsttest();
    echo $rk_text, "\n";
    exit($rk_f > 0 ? 1 : 0);
}

/* Ohne Wurzel oder aus einem Archiv heraus: nichts holen, nichts senden,
 * nichts schreiben (rk_keine_wurzel_abbruch(), Muster 1 und 3 der Nachlese).
 * Bis 0.11.10 lief der Abruf dort los und schrieb in die Anlage, deren
 * Wurzel er gefunden hatte (Faelle A1, A3, T5). */
rk_keine_wurzel_abbruch('raumklima_abruf.php');

if (in_array('--mqtt-leeren', $rk_argv, true)) {
    exit(rk_mqtt_leeren());
}

/* Waehrend einer Aktualisierung setzt der Takt aus - VOR dem Ergaenzen der
 * Konfiguration, das sonst in die Luecke schriebe (rk_upgrade_laeuft()). */
if (rk_upgrade_laeuft()) {
    rk_log('Eine Aktualisierung laeuft (Marke ' . basename(rk_paths()['marke'])
        . ') - dieser Lauf setzt aus.');
    exit(0);
}

/* Einmal je Lauf nachsehen, ob der Konfiguration Schluessel fehlen, und
 * sie dann mit Protokollzeile ergaenzen - siehe rk_config_vervollstaendigen(). */
rk_geheim_heilen();
rk_dienst_pflege();     // 0.11.45: vervollstaendigen und Lade-Beanstandungen einmal melden (Regeln/05)

/* 0.11.40 (Haus-Themen): die Lesesitzung am Broker VOR dem Rechnen - nur wenn eine Haus-Quelle eingeschaltet ist und der
 * Abruf faellig wird (dieselbe Schranke wie rk_abrufen(): Takt minus 30 s). Bis zu RK_HAUS_FENSTER s, bis jeder
 * Zaehler der gemeldeten Anbieter einmal live kam; gerechnet wird gleich danach mit genau diesem Stand. */
$rk_sofort = in_array('--sofort', $rk_argv, true);
$rk_alt0 = rk_stand();
$rk_ll0 = isset($rk_alt0['lauf_ts']) ? (int) $rk_alt0['lauf_ts'] : (isset($rk_alt0['ts']) ? (int) $rk_alt0['ts'] : 0);
$rk_ab0 = time() - $rk_ll0;
if ($rk_sofort || $rk_ll0 <= 0 || $rk_ab0 < 0 || $rk_ab0 >= max(30, (int) rk_config()['takt'] - 30)) {
    rk_haus_lesen();
}
$rk_stand = rk_abrufen($rk_sofort);

/* Sprachausgabe (Nr. 36 b, seit 0.11.15, ab Werk an seit 0.11.23): die Ansagen beim Eintritt
 * "Lueften empfohlen" und "Schimmelgefahr" - siehe rk_ansage_lauf(). Der Rueckgabewert
 * dieses Skripts haengt weiter nur am Abruf. */
rk_ansage_lauf($rk_stand);

/* 0.11.40 (R4): der Anbieter haus/raumklima (Haken ab Werk aus, nur mit MQTT) - ausgeschaltet raeumt er ab, was er
 * gesendet hat. Der Rueckgabewert dieses Skripts haengt weiter nur am Abruf. */
rk_haus_anbieter($rk_stand);

if (!empty($rk_stand['meldungen'])) {
    /* Ueber die gebremste Meldung im Protokoll - eine Quelle, die eine Woche
     * lang schweigt, soll das Protokoll nicht mit 2016 gleichen Zeilen
     * fuellen. Das erledigt rk_abrufen() bereits; hier bleibt der
     * Rueckgabewert fuer den Aufrufer. */
    exit(1);
}
exit(0);
