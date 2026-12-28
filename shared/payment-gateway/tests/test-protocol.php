<?php
require dirname(__DIR__) . '/shared/payment-gateway/pgb-client.php';
$secret = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
$request = '20260929000000-abc123';
$token = bzj_pgb_random_token(32);
$sig = bzj_pgb_sign_handoff($request, $token, $secret);
$ok = hash_equals($sig, bzj_pgb_sign_handoff($request, $token, $secret))
    && hash_equals(bzj_pgb_hash_token($token), bzj_pgb_hash_token($token));
if (!$ok) exit(1);
echo "Protocol test OK\n";
echo 'token_hash_length=' . strlen(bzj_pgb_hash_token($token)) . "\n";
echo 'signature_length=' . strlen($sig) . "\n";
