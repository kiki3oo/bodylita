<?php
// Valeurs lues dans les variables d'environnement du service : aucun secret dans le code ni dans l'image.
$e = fn(string $k, string $d = ''): string => ($v = getenv($k)) === false ? $d : trim($v);
return [
    'data_dir'             => '/data',
    'sanadokom_url'        => $e('SANADOKOM_URL'),
    'sanadokom_secret'     => $e('SANADOKOM_SECRET'),
    'sanadokom_sku'        => $e('SANADOKOM_SKU', 'BL-ACNE-200'),
    'sanadokom_simulation' => $e('SANADOKOM_SIMULATION') === '1',
    'trust_cloudflare'     => $e('TRUST_CLOUDFLARE') === '1',
    'orders_open'          => $e('ORDERS_OPEN') === '1',   // fermé par défaut : aucune commande acceptée avant la connexion à Sanadokom
    'worker'               => true,   // l'envoi à Sanadokom est fait par sync.sh : le client n'attend jamais
];
