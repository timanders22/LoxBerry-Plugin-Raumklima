<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('rk_config')) {
    $rk_sbd = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $rk_sbd . '/rk_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('rk_schaubild')) {

function rk_schaubild_name($nr, array $e)
{
    return isset($e['name']) && is_string($e['name']) && $e['name'] !== '' ? $e['name'] : sprintf(rk_t('BILD.RAUM'), $nr);
}

/** Raumfeuchte, ab der die kaelteste Stelle 80 Prozent erreicht, ueber der Raumtemperatur. */
function rk_schaubild_grenze($t_aussen, $frsi, $von, $bis)
{
    $p = array();
    for ($t = $von; $t <= $bis; $t += 1) {
        $o = rk_oberflaeche($t, $t_aussen, $frsi);
        $rf = $o === null ? null : rk_rf_bei($t, $o, 80);
        if ($rf !== null) { $p[] = array($t, min(100, round($rf, 1))); }
    }
    return $p;
}

function rk_schaubild()
{
    $c = rk_config(false);
    $st = rk_stand_lesezeit(rk_stand(), $c['takt']);
    $raeume = isset($st['raeume']) && is_array($st['raeume']) ? $st['raeume'] : array();
    $einst = rk_raeume();
    $v = rk_json_lesen(rk_paths()['datadir'] . '/verlauf.json');
    $ta = isset($st['aussen']['t']) && rk_t_gueltig($st['aussen']['t']) ? (float) $st['aussen']['t'] : null;
    $af = $ta !== null && isset($st['aussen']['rf']) && is_numeric($st['aussen']['rf']) ? rk_absolut($ta, (float) $st['aussen']['rf']) : null;
    $zahl = function ($e, $k) { return isset($e[$k]) && is_numeric($e[$k]) ? (float) $e[$k] : null; };
    $punkte = array(); $karten = array(); $balken = array(); $reihen = array();
    $frsi = null; $unten = null; $oben = null; $t_von = 16; $t_bis = 26;
    foreach ($raeume as $nr => $e) {
        if (!is_array($e)) { continue; }
        $name = rk_schaubild_name($nr, $e);
        $da = !empty($e['ok']);
        $t = $da ? $zahl($e, 't') : null;
        $rf = $da ? $zahl($e, 'rf') : null;
        $ampel = rk_ampel($da ? $zahl($e, 'ober_rf') : null);
        $r = isset($einst[$nr]) ? $einst[$nr] : rk_raum_vorgabe();
        $spur = array(); $linie = array();
        foreach (isset($v['raeume'][$nr]['fein']) && is_array($v['raeume'][$nr]['fein']) ? $v['raeume'][$nr]['fein'] : array() as $z) {
            if (!is_array($z) || !isset($z[0], $z[1], $z[2]) || !is_numeric($z[1]) || !is_numeric($z[2])) { continue; }
            if ($z[0] >= time() - 21600) { $spur[] = array((float) $z[1], (float) $z[2]); }
            $linie[] = array((int) $z[0], (float) $z[2]);
        }
        if ($t !== null && $rf !== null) {
            $punkte[] = array('name' => $name, 'x' => $t, 'y' => $rf, 'art' => $ampel >= 2 ? 'schlecht' : ($ampel === 1 ? 'warn' : ($ampel === 0 ? 'gut' : '')), 'spur' => $spur);
            $t_von = min($t_von, floor($t) - 1); $t_bis = max($t_bis, ceil($t) + 1);
            if ($r['art'] === 'aussen') { $frsi = $frsi === null ? (float) $r['frsi'] : min($frsi, (float) $r['frsi']); }
            $unten = $unten === null ? (float) $r['soll_min'] : max($unten, (float) $r['soll_min']);
            $oben = $oben === null ? (float) $r['soll_max'] : min($oben, (float) $r['soll_max']);
        }
        if (count($linie) > 1 && count($reihen) < 6) { $reihen[] = array('name' => $name, 'punkte' => $linie); }
        $abs = $da ? $zahl($e, 'absolut') : null;
        if ($abs !== null) { $balken[] = array('name' => $name, 'wert' => $abs); }
        $werte = array(array(rk_t('BILD.TEMPERATUR'), $t === null ? '–' : schaubild_zahl($t, 1, rk_schaubild_linie()) . ' °C'),
                       array(rk_t('BILD.FEUCHTE'), $rf === null ? '–' : schaubild_zahl($rf, 0, rk_schaubild_linie()) . ' %'));
        if ($zahl($e, 'ober_rf') !== null) { $werte[] = array(rk_t('BILD.WAND'), schaubild_zahl($zahl($e, 'ober_rf'), 0, rk_schaubild_linie()) . ' %'); }
        if ($zahl($e, 'co2') !== null) { $werte[] = array('CO₂', schaubild_zahl($zahl($e, 'co2'), 0, rk_schaubild_linie()) . ' ppm'); }
        if (!empty($e['lueften']) && !empty($e['dauer'])) { $werte[] = array(rk_t('BILD.DAUER'), (int) $e['dauer'] . ' min'); }
        elseif (empty($e['lueften']) && isset($e['best_in']) && (int) $e['best_in'] > 0) { $werte[] = array(rk_t('BILD.WIEDER'), sprintf(rk_t('BILD.IN_STD'), (int) $e['best_in'])); }
        $karten[] = array('name' => $name, 'text' => rk_t(!$da ? 'BILD.K_STUMM' : ($ampel >= 2 ? 'BILD.K_SCHIMMEL' : (!empty($e['lueften']) ? 'BILD.K_LUEFTEN' : 'BILD.K_ZU'))),
            'lage' => !$da ? 'weg' : ($ampel >= 2 ? 'fehler' : ($ampel === 1 ? 'warn' : (!empty($e['lueften']) ? 'an' : 'aus'))), 'werte' => $werte);
    }
    $teile = array();
    $flaechen = $punkte && $oben > $unten ? array(array('name' => rk_t('BILD.ZIEL'), 'art' => 'gut', 'ecken' => array(array(19, $unten), array(24, $unten), array(24, $oben), array(19, $oben)))) : array();
    $grenze = $ta !== null && $frsi !== null ? rk_schaubild_grenze($ta, $frsi, $t_von, $t_bis) : array();
    $teile[] = array('art' => 'plan', 'id' => 'klima', 'titel' => rk_t('BILD.T_PLAN'), 'text' => $ta === null ? rk_t('BILD.X_PLAN_OHNE') : sprintf(rk_t('BILD.X_PLAN'), schaubild_zahl($ta, 1, rk_schaubild_linie())),
        'x' => array('name' => rk_t('BILD.TEMPERATUR'), 'einheit' => '°C', 'stellen' => 0, 'min' => $t_von, 'max' => $t_bis),
        'y' => array('name' => rk_t('BILD.FEUCHTE'), 'einheit' => '%', 'stellen' => 0, 'min' => 20, 'max' => 90),
        'flaechen' => $flaechen, 'linien' => $grenze ? array(array('name' => rk_t('BILD.SCHIMMEL'), 'art' => 'schlecht', 'punkte' => $grenze)) : array(), 'punkte' => $punkte, 'leer' => rk_t('BILD.LEER'));
    if ($raeume) {
        $teile[] = array('art' => 'balken', 'id' => 'wasser', 'leer' => rk_t('BILD.LEER'), 'titel' => rk_t('BILD.T_WASSER'), 'text' => $af === null ? rk_t('BILD.X_WASSER_OHNE') : sprintf(rk_t('BILD.X_WASSER'), schaubild_zahl($af, 1, rk_schaubild_linie())), 'einheit' => 'g/m³', 'stellen' => 1, 'balken' => $balken,
            'linien' => $af === null ? array() : array(array('name' => rk_t('BILD.LOHNT'), 'wert' => $af + (float) $c['mindest'], 'art' => 'gut', 'zaehlen' => 'ueber')));
    }
    if ($karten) { $teile[] = array('art' => 'karten', 'id' => 'raeume', 'titel' => rk_t('BILD.T_RAEUME'), 'karten' => $karten); }
    if ($reihen) { $teile[] = array('art' => 'verlauf', 'id' => 'feuchte', 'titel' => rk_t('BILD.T_FEUCHTE'), 'einheit' => '%', 'stellen' => 0, 'luecke' => max(1800, 3 * (int) $c['takt']), 'reihen' => $reihen); }
    $regler = array(
        array('id' => 'mindest', 'name' => rk_t('BILD.R_MINDEST'), 'einstellung' => true, 'art' => 'zahl', 'min' => 0, 'max' => 5, 'schritt' => 0.1, 'stellen' => 1, 'einheit' => 'g/m³', 'wert' => (float) $c['mindest'], 'hilfe' => rk_t('BILD.H_MINDEST')),
        array('id' => 't_min', 'name' => rk_t('BILD.R_TMIN'), 'einstellung' => true, 'art' => 'zahl', 'min' => -30, 'max' => 15, 'schritt' => 0.5, 'stellen' => 1, 'einheit' => '°C', 'wert' => (float) $c['t_min'], 'hilfe' => rk_t('BILD.H_TMIN')),
        array('id' => 'abrufen', 'name' => rk_t('BILD.B_ABRUFEN'), 'befehl' => 'abrufen', 'rueckmeldung' => false, 'http' => rk_schaubild_adresse($c)));
    return array('stand' => !empty($st['ts']) ? (int) $st['ts'] : null, 'alt_ab' => 3 * (int) $c['takt'], 'hinweis' => '', 'teile' => $teile, 'regler' => $regler);
}

function rk_schaubild_adresse(array $c)
{
    return $c['aktionstoken'] === '' ? '' : rk_endpunkt() . '?token=' . rawurlencode((string) $c['aktionstoken']) . '&aktion=abrufen';
}

/** Lesen, aendern und schreiben unter der Sperre der Linie. */
function rk_schaubild_aendern(array $neu)
{
    $sperre = rk_config_sperre();
    $c = rk_config(false);
    $ok = rk_config_speichern($neu + $c);
    rk_config_freigeben($sperre);
    return $ok ? true : rk_t('BILD.F_SPEICHERN');
}

function rk_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('mindest', 't_min'), true)) { return rk_t('BILD.F_SPEICHERN'); }
    list($w, $f) = rk_wert_pruefen($id, $wert);
    if ($f !== '') { return rk_t('BILD.F_WERT'); }
    return rk_schaubild_aendern(array($id => $w));
}

function rk_schaubild_messen()
{
    $alt = rk_stand();
    $rest = RK_ABRUF_MINDESTABSTAND - (time() - (isset($alt['lauf_ts']) ? (int) $alt['lauf_ts'] : 0));
    if ($rest > 0 && $rest <= RK_ABRUF_MINDESTABSTAND) { return array(false, sprintf(rk_t('BILD.G_GEBREMST'), $rest)); }
    $st = rk_abrufen(true);
    return empty($st['ok']) ? array(false, rk_t('BILD.F_ABRUF')) : array(true, '');
}

function rk_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'rk_t',
        'titel' => 'Raumklima',
        'bild' => 'rk_schaubild',
        'cfg' => function () { return rk_config(false); },
        'speichern' => function ($block) { return rk_schaubild_aendern(array('schaubild' => $block)); },
        'einstellen' => 'rk_schaubild_einstellen',
        'befehle' => function () {
            return array('fassung' => 1, 'linie' => 'raumklima', 'befehle' => array('abrufen' => array(
                'art' => 'puls', 'eingreifend' => false, 'titel' => rk_t('BILD.B_ABRUFEN'), 'kachel' => '', 'quittung' => 'ausgefuehrt', 'tun' => 'rk_schaubild_messen')));
        },
        'sperre' => function ($befehl, $wert) { return rk_upgrade_laeuft() ? rk_t('BILD.G_UPGRADE') : (rk_raeume() ? '' : rk_t('BILD.G_KEIN_RAUM')); },
    );
    return $L;
}

}
return rk_schaubild_linie();
