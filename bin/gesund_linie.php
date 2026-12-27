<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Raumklima',
    'bibliothek' => 'html/rk_lib.php',
    'lage' => 'rk_gesund_lage',
    'takt' => array('cron.05min'),
    'konfig' => array('raumklima.json' => '.backup.json', 'geheim.json' => '.backup.geheim.json'),
    'vorher' => function () { rk_nur_lesen(true); },
);
