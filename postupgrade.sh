#!/bin/bash
# Raumklima - postupgrade
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# postinstall.sh laeuft beim Upgrade ohnehin - der Installer ruft es immer
# auf. Wuerde dieses Skript es zusaetzlich starten, liefe es ZWEIMAL, mit
# allem, was darin nicht idempotent ist. Es gibt keinen Dauerdienst, der
# wieder anlaufen muesste; der naechste Cron-Lauf holt von selbst.
#
# Was hier bleibt: das zwischengespeicherte Abbild verwerfen. Aendert sich
# der Aufbau von stand.json zwischen zwei Fassungen, zeigte die Oberflaeche
# sonst bis zum naechsten Abruf alte Felder.
# [upgrade_daten] Argumente des Installers festhalten und den Baustein laden; am Ende raeumt er den Stand
# [upgrade_daten] fuer den Abbruchfall ab.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"

ARGV3=$3
ARGV5=$5
PFOLDER="${ARGV3:-raumklima}"
# 0.11.40 (fremder Pruefer A3): ein Ordnername mit "/" oder "." waere ein Pfad hinaus - dieselbe Formel wie
# preupgrade.sh, Hausstandard in allen Hakenskripten (Fensterbilanz 0.12.37, Alexa-NG 1.0.22). Vor jedem mkdir, chmod, mv und rm.
case "$PFOLDER" in
    ''|.|..|*/*) echo "<WARNING> Unbrauchbarer Ordnername '$PFOLDER' - nichts nachgesehen."; exit 1 ;;
esac
# ---------- Die Wurzel: GELESEN, nicht geraten ----------
#
# Bis 0.11.10 stand hier BASE="${ARGV5:-$LBHOMEDIR}" und danach der Rueckfall $SELF/../.. -
# zwei Ebenen ueber dem Skript, auch in einem fremden Baum. Standen weder das
# fuenfte Argument noch $LBHOMEDIR, arbeitete das Skript gegen einen Baum, der
# keine LoxBerry-Wurzel ist (in WSL gemessen, Pruefung-Raumklima-0.11.11,
# Faelle W1 bis W4). Eine LoxBerry-Wurzel traegt immer
# config/system/general.json (Regeln/06, der Vorfall dieser Linie vom
# 05.09.2026). Ohne Wurzel: <WARNING>, nichts anlegen, nichts entfernen,
# Rueckgabe ungleich 0. Die Funktion steht in preupgrade.sh, postinstall.sh
# und postupgrade.sh wortgleich; Bauart Skoda-Connect-NG 0.9.24.
rk_wurzel_suchen() {
    rk_v=$(cd "$(dirname "$(readlink -f "$0")")" 2>/dev/null && pwd -P)
    rk_i=0
    while [ -n "$rk_v" ] && [ "$rk_v" != "/" ] && [ "$rk_i" -lt 8 ]; do
        if [ -d "$rk_v/config/plugins" ] && [ -d "$rk_v/data/plugins" ] \
           && [ -f "$rk_v/config/system/general.json" ]; then
            echo "$rk_v"
            return 0
        fi
        rk_v=$(dirname "$rk_v")
        rk_i=$((rk_i + 1))
    done
    return 1
}
BASE="${ARGV5:-}"
if [ -z "$BASE" ] || [ ! -d "$BASE" ]; then
    if [ -n "${LBHOMEDIR:-}" ] && [ -d "$LBHOMEDIR/config/plugins" ] \
       && [ -d "$LBHOMEDIR/data/plugins" ]; then
        BASE="$LBHOMEDIR"
    else
        BASE=$(rk_wurzel_suchen) || BASE=""
    fi
fi
if [ -z "$BASE" ] || [ ! -d "$BASE/config/plugins" ] || [ ! -d "$BASE/data/plugins" ]; then
    echo "<WARNING> Das Wurzelverzeichnis des LoxBerry liess sich nicht"
    echo "<WARNING> bestimmen: weder das fuenfte Argument noch \$LBHOMEDIR noch"
    echo "<WARNING> der eigene Ablageort fuehrten auf einen Ordner mit"
    echo "<WARNING> config/plugins, data/plugins und config/system/general.json."
    echo "<WARNING> Es wurde NICHTS entfernt."
    exit 1
fi
rm -f "$BASE/data/plugins/$PFOLDER/stand.json"

# ---------- INHALT statt GROESSE ----------
# Wortgleich zu preupgrade.sh und postinstall.sh; ein Hakenskript kann sich
# nichts aus dem Plugin-Ordner holen. Anlass und Messung stehen in
# preupgrade.sh ueber derselben Funktion.
# Rueckgabe: 0 = traegt Inhalt, 1 = traegt keinen, 2 = NICHT PRUEFBAR.
rk_inhalt() {   # $1 Datei, $2 Art: conf | geheim | verlauf
    [ -s "$1" ] || return 1
    command -v php >/dev/null 2>&1 || return 2
    php -r '
        $d = json_decode((string) @file_get_contents($argv[1]), true);
        if (!is_array($d) || count($d) === 0) { exit(1); }
        $art = isset($argv[2]) ? $argv[2] : "";
        if ($art === "geheim") {
            $b = isset($d["benutzer"]) && is_string($d["benutzer"]) && trim($d["benutzer"]) !== "";
            $w = isset($d["passwort"]) && is_string($d["passwort"]) && $d["passwort"] !== "";
            exit(($b || $w) ? 0 : 1);
        }
        exit(0);
    ' -- "$1" "$2" 2>/dev/null
    rk_rc=$?
    [ "$rk_rc" = 0 ] || [ "$rk_rc" = 1 ] || return 2
    return "$rk_rc"
}

# Die zwischengelegten Zugangsdaten wieder wegraeumen.
#
# preupgrade.sh legt geheim.json neben den Konfigurationsordner, weil der
# Installer den Ordner ausraeumt; postinstall.sh hat sie inzwischen
# zurueckgespielt. Bis 0.10.1 blieb die Datei danach LIEGEN - im Klartext,
# ueber die ganze Laufzeit und ueber die Deinstallation hinaus. Gemessen am
# 28.08.2026.
#
# Aufgeraeumt wird nur, wenn die echte Datei wieder dasteht - und zwar MIT
# den Zugangsdaten darin.
#
# Bis 0.11.9 entschied `[ -s "$GEHEIM" ]`. Eine abgeschnittene geheim.json ist
# nicht leer, bestand die Pruefung und liess das `rm -f` zu. Gemessen am
# 18.09.2026 (Bestand-2026-09-18/klasse-C, Fall 5, und Fall 1 des eigenen
# Pruefstands): die Zweitschrift war danach weg, die Zugangsdaten standen
# nirgends mehr vollstaendig da - und gemeldet wurde
# "<OK> Zwischengelegte Zugangsdaten wieder entfernt."
#
# Gemeldet wird jetzt die WIRKUNG (liegt die Datei wirklich nicht mehr da?),
# nicht der Rueckgabewert von rm (Hausregeln, 2).
GEHEIM="$BASE/config/plugins/$PFOLDER/geheim.json"
ZWEIT="$BASE/config/plugins/$PFOLDER.backup.geheim.json"
if [ -f "$ZWEIT" ]; then
    rk_inhalt "$GEHEIM" geheim
    case "$?" in
    0)
        rm -f "$ZWEIT" 2>/dev/null
        if [ -e "$ZWEIT" ]; then
            echo "<WARNING> Die zwischengelegten Zugangsdaten liessen sich NICHT"
            echo "<WARNING> entfernen. Sie liegen weiterhin im Klartext unter"
            echo "<WARNING>   $ZWEIT"
            echo "<WARNING> und sollten von Hand geloescht werden."
        else
            echo "<OK> Zwischengelegte Zugangsdaten wieder entfernt."
        fi
        ;;
    1)
        echo "<WARNING> geheim.json fehlt nach dem Update oder traegt keine"
        echo "<WARNING> Zugangsdaten mehr. Die Zweitschrift bleibt deshalb"
        echo "<WARNING> unter $ZWEIT liegen. Fehlt"
        echo "<WARNING> geheim.json oder ist sie beschaedigt, holt das Oeffnen der"
        echo "<WARNING> Seite des Plugins die Zugangsdaten daraus zurueck."
        ;;
    *)
        echo "<WARNING> Der Inhalt von $GEHEIM liess sich nicht pruefen (fehlt php?)."
        echo "<WARNING> Die Zweitschrift bleibt vorsichtshalber liegen:"
        echo "<WARNING>   $ZWEIT"
        echo "<WARNING> Bitte nachsehen, ob die Zugangsdaten wieder dastehen,"
        echo "<WARNING> und die Zweitschrift danach loeschen."
        ;;
    esac
fi

echo "<OK> postupgrade abgeschlossen - beim naechsten Lauf wird frisch geholt."
# [upgrade_daten] Alles ist zurueckgespielt: den Stand fuer den Abbruchfall abraeumen.
if command -v upgrade_daten_fertig >/dev/null 2>&1; then upgrade_daten_fertig "$UPGD_ORDNER" "$UPGD_WURZEL"; fi
exit 0
