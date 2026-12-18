<?php
declare(strict_types=1);
// S10a: demo mode. Keys are prefixed s10a_.
return [
    'hu' => [
        's10a_notice' => 'Ez egy kipróbálható demó: kitalált adatokkal dolgozik, minden nap visszaáll az eredeti állapotba, és semmilyen levelet nem küld senkinek. Ne adj meg valódi adatokat.',
        's10a_setup_on' => 'A demó mód be van kapcsolva („demo”): kitalált adatok, napi visszaállítás, nincs levélküldés. Éles oldalon kapcsold ki.',
        's10a_setup_bad' => 'A demó módban nem lehet beállítva: %s. Ezek kifelé küldenének vagy olvasnának, ezért az oldal és a feladat nem indul el. Töröld ki őket.',
    ],
    'en' => [
        's10a_notice' => 'This is a demo you can try: it uses invented data, goes back to its original state every day, and sends no mail to anyone. Do not enter real details.',
        's10a_setup_on' => 'Demo mode is on ("demo"): invented data, a daily reset, no mail sent. Turn it off on a live site.',
        's10a_setup_bad' => 'These settings are not allowed in demo mode: %s. They would send or read outside, so the pages and the job refuse to run. Remove them.',
    ],
];
