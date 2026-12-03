<?php
/**
 * Create the signing key for QR fare tickets.
 *
 *   php backend/scripts/qr-keys.php
 *
 * Prints QR_TICKET_SIGNING_KEY (keep secret; set it in the environment) and the public key validators use.
 * Run once per environment. Rotating the key invalidates tickets signed with the old one.
 */

if (!extension_loaded('sodium')) {
    fwrite(STDERR, "The sodium extension is required.\n");
    exit(1);
}

$pair = sodium_crypto_sign_keypair();
$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
$public = base64_encode(sodium_crypto_sign_publickey($pair));

fwrite(STDOUT, "QR_TICKET_SIGNING_KEY={$secret}\n");
fwrite(STDOUT, "Public key (give to validators, publish at GET /api/qrtickets/publicKey): {$public}\n");
exit(0);
