<?php

return [
    'secret_key' => env('FEDAPAY_SECRET_KEY'),
    'public_key' => env('FEDAPAY_PUBLIC_KEY'),
    // FEDAPAY_WEBHOOK_SECRET est le nom documenté ; FEDAPAY_WEBHOOK_KEY reste supporté.
    'webhook_secret' => env('FEDAPAY_WEBHOOK_SECRET', env('FEDAPAY_WEBHOOK_KEY')),
    'environment' => env('FEDAPAY_ENVIRONMENT', 'sandbox'),
    // Devise attendue par chargeEscrow() quand aucune n'est précisée.
    'currency' => env('SAFEPAY_CURRENCY', 'XOF'),
    // À définir avant la première migration si l'application possède déjà une table `transactions`.
    'table_prefix' => env('SAFEPAY_TABLE_PREFIX', ''),
    // En heures ; 0 désactive la libération automatique.
    'escrow_delay' => env('ESCROW_DELAY', 48),
    'commission' => env('ESCROW_COMMISSION', 2.5),
];
