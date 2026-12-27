<?php
// Au démarrage : écrit WhatsApp et les informations du vendeur (variables d'environnement) dans index.html.
$e = fn(string $k): string => trim((string)getenv($k));
$j = fn(string $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$html = file_get_contents('/app/index.template.html');
$set = function (string $from, string $to) use (&$html): void {
    if (substr_count($html, $from) !== 1) { fwrite(STDERR, "render: repère introuvable : $from\n"); exit(1); }
    $html = str_replace($from, $to, $html);
};
$wa = $e('WHATSAPP');
if ($wa !== '') {
    $wa = preg_replace('/^0(?=[5-7]\d{8}$)/', '212', preg_replace('/^(\+|00)|[\s.\-]/', '', $wa));
    if (!preg_match('/^212[5-7]\d{8}$/', $wa)) { fwrite(STDERR, "render: WHATSAPP invalide\n"); exit(1); }
    $set("whatsapp: '2126XXXXXXXX'", 'whatsapp: ' . $j($wa));
}
if ($e('CALL_FROM') !== '') $set("callFrom: ''", 'callFrom: ' . $j($e('CALL_FROM')));
if ($e('SELLER_NAME') !== '') $set("seller: { name: '', ice: '', address: '', phone: '', email: '' }",
    'seller: { name: ' . $j($e('SELLER_NAME')) . ', ice: ' . $j($e('SELLER_ICE')) . ', address: ' . $j($e('SELLER_ADDRESS'))
    . ', phone: ' . $j($e('SELLER_PHONE')) . ', email: ' . $j($e('SELLER_EMAIL')) . ' }');
file_put_contents('/var/www/html/index.html', $html);
