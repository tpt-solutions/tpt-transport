<?php

namespace TPT\Core;

/**
 * Signed QR fare tickets.
 *
 * Token: "TPT1." . base64url(payload JSON) . "." . base64url(Ed25519 signature of the payload bytes)
 * Payload: v (format version), tid (ticket id), uid (passenger id), prod (product), iat, exp (POSIX seconds).
 *
 * Decisions (follow the recommended defaults):
 *   - Keys: QR_TICKET_SIGNING_KEY holds the base64 Ed25519 secret key (create with backend/scripts/qr-keys.php).
 *     Its public half is published at GET /api/qrtickets/publicKey, so validators can check offline.
 *   - Offline validation checks the signature, the format version and the expiry. It cannot see a ticket already
 *     redeemed elsewhere. Redemption is online, one-time, and needs the tickets.redeem permission.
 *   - Products and their validity are fixed here. Add a product by adding a line to PRODUCTS.
 */
class QrTicket
{
    public const VERSION = 1;
    private const PREFIX = 'TPT1.';

    /** product code => validity in seconds */
    public const PRODUCTS = [
        'single-ride' => 90 * 60,
        'day-pass' => 24 * 3600,
    ];

    /** Base64 public key, from the configured secret key. Null when no key is configured. */
    public static function publicKey(): ?string
    {
        $secret = self::secretKey();
        return $secret === null ? null : base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
    }

    /**
     * Issue a ticket for a passenger. Returns the token and the ticket row id.
     *
     * @throws \InvalidArgumentException for an unknown product
     * @throws \RuntimeException when no signing key is configured
     */
    public static function issue(Database $db, string $userId, string $product, int $now = 0): array
    {
        if (!isset(self::PRODUCTS[$product])) {
            throw new \InvalidArgumentException("Unknown product '{$product}'");
        }
        $secret = self::secretKey();
        if ($secret === null) {
            throw new \RuntimeException('QR_TICKET_SIGNING_KEY is not set');
        }
        $now = $now ?: time();
        $validFrom = $now;
        $validUntil = $now + self::PRODUCTS[$product];

        $row = $db->fetchOne(
            'INSERT INTO qr_tickets (user_id, product_code, valid_from, valid_until)
             VALUES (?, ?, to_timestamp(?), to_timestamp(?))
             RETURNING id',
            [$userId, $product, $validFrom, $validUntil]
        );

        $payload = json_encode([
            'v' => self::VERSION,
            'tid' => $row['id'],
            'uid' => $userId,
            'prod' => $product,
            'iat' => $validFrom,
            'exp' => $validUntil,
        ], JSON_UNESCAPED_SLASHES);

        return [
            'ticket_id' => $row['id'],
            'token' => self::sign($payload, $secret),
            'valid_from' => date('c', $validFrom),
            'valid_until' => date('c', $validUntil),
        ];
    }

    /**
     * Offline check of a token against a public key. Pure: no database.
     *
     * @return array{valid: bool, reason: string, payload: ?array}
     */
    public static function verify(string $token, string $publicKeyBase64, int $now = 0): array
    {
        $now = $now ?: time();
        $fail = fn ($reason) => ['valid' => false, 'reason' => $reason, 'payload' => null];

        if (!str_starts_with($token, self::PREFIX)) {
            return $fail('not a TPT ticket');
        }
        $parts = explode('.', substr($token, strlen(self::PREFIX)));
        if (count($parts) !== 2) {
            return $fail('malformed ticket');
        }
        [$payloadB64, $sigB64] = $parts;
        $payload = self::b64urlDecode($payloadB64);
        $signature = self::b64urlDecode($sigB64);
        $publicKey = base64_decode($publicKeyBase64, true);
        if ($payload === null || $signature === null || $publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $fail('malformed ticket');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
            return $fail('signature does not match');
        }

        $data = json_decode($payload, true);
        if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            return $fail('unsupported ticket version');
        }
        if ($now >= (int) ($data['exp'] ?? 0)) {
            return ['valid' => false, 'reason' => 'expired', 'payload' => $data];
        }
        return ['valid' => true, 'reason' => 'valid', 'payload' => $data];
    }

    /**
     * Redeem a ticket: verify it, then mark it used exactly once. Returns the outcome.
     *
     * @return array{result: string, ticket_id: ?string}
     */
    public static function redeem(Database $db, string $token, string $redeemerId, int $now = 0): array
    {
        $publicKey = self::publicKey();
        if ($publicKey === null) {
            throw new \RuntimeException('QR_TICKET_SIGNING_KEY is not set');
        }
        $check = self::verify($token, $publicKey, $now);
        if (!$check['valid']) {
            return ['result' => $check['reason'], 'ticket_id' => null];
        }
        $tid = $check['payload']['tid'];

        // One statement: only a valid, unexpired ticket is marked redeemed
        $row = $db->fetchOne(
            "UPDATE qr_tickets SET status = 'redeemed', redeemed_at = CURRENT_TIMESTAMP, redeemed_by = ?
             WHERE id = ? AND user_id = ? AND status = 'valid' AND valid_until > CURRENT_TIMESTAMP
             RETURNING id",
            [$redeemerId, $tid, $check['payload']['uid']]
        );
        if ($row) {
            return ['result' => 'redeemed', 'ticket_id' => $tid];
        }

        $state = $db->fetchOne('SELECT status FROM qr_tickets WHERE id = ?', [$tid]);
        return ['result' => $state ? 'already ' . $state['status'] : 'unknown ticket', 'ticket_id' => $tid];
    }

    private static function sign(string $payload, string $secret): string
    {
        return self::PREFIX . self::b64url($payload) . '.' . self::b64url(sodium_crypto_sign_detached($payload, $secret));
    }

    private static function secretKey(): ?string
    {
        $encoded = (string) getenv('QR_TICKET_SIGNING_KEY');
        if ($encoded === '') {
            return null;
        }
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \RuntimeException('QR_TICKET_SIGNING_KEY is not a valid Ed25519 secret key');
        }
        return $key;
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $encoded): ?string
    {
        $raw = base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
        return $raw === false ? null : $raw;
    }
}
