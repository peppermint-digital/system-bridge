<?php

return [

    /*
     * Wer bin ich? `produkt` ist das Kürzel, `name` das, was der Admin der
     * Gegenseite auf der Zulassen-Seite liest (leer = app.name).
     */
    'produkt' => null,
    'name' => null,

    /*
     * Middleware der Seiten. Das SFP ergänzt hier `resolve-active-user`.
     */
    'web_middleware' => ['web', 'auth'],

    /*
     * Die zwei Seitendateien des Produkts (Inertia-Namen).
     */
    'seiten' => [
        'liste' => 'verbindungen/index',
        'zulassen' => 'verbindungen/zulassen',
    ],

    /*
     * Adressen, zu denen ein reiner Klick genügt. Jede andere muss der Admin
     * abtippen. Steht bewusst im Code und nicht in der .env. Weitere meldet
     * ein Produkt mit `Verbindungen::kenntAdresse()` an.
     */
    'bekannt' => [
        ['name' => 'Peppermint Manager', 'adresse' => 'https://pm.peppermint-digital.com'],
        ['name' => 'Crewtex-Shop', 'adresse' => 'https://shop.crewtex.de'],
        ['name' => 'Schülerferienpass', 'adresse' => 'https://portal.schuelerferienpass.de'],
    ],
];
