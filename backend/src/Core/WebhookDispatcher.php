<?php

namespace TPT\Core;

/**
 * Outbound webhooks to transport operators.
 *
 * Event: trip.completed. Queued when a passenger trip completes on one of a provider's routes. The payload
 * carries the trip and route, not the passenger: operators get no user identity.
 *
 * Delivery (WebhookDispatcher::deliverDue, run from backend/scripts/webhooks.php):
 *   - POST JSON to transport_providers.webhook_url. HTTPS only; plain HTTP only when APP_ENV=development.
 *   - Signed: X-TPT-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<body>">, keyed with the
 *     provider's secret. X-TPT-Event and X-TPT-Delivery identify the event and the delivery row.
 *   - A 2xx response is success. Anything else is retried at 1, 5 and 30 minutes, four attempts in all.
 *   - A row is claimed with FOR UPDATE SKIP LOCKED before sending, so two workers cannot send the same event.
 *   - One row per (provider, event type, event id), so re-completing a trip queues nothing new.
 *
 * The secret is encrypted at rest with Encryption, in context 'transport_providers.webhook_secret'.
 */
class WebhookDispatcher
{
    public const MAX_ATTEMPTS = 4;
    private const BACKOFF_SECONDS = [60, 300, 1800];
    private const CLAIM_LEASE = '5 minutes';
    private const SECRET_CONTEXT = 'transport_providers.webhook_secret';

    /** Queue trip.completed for the trip's provider, if that provider has a webhook configured. */
    public static function enqueueTripCompleted(Database $db, string $tripId): bool
    {
        $row = $db->fetchOne(
            "SELECT t.id, t.route_id, t.start_time, t.end_time, t.distance_km, t.fare_amount, t.status,
                    r.route_code, p.id AS provider_id, p.code AS provider_code
             FROM trips t
             JOIN routes r ON r.id = t.route_id
             JOIN transport_providers p ON p.id = r.provider_id
             WHERE t.id = ? AND t.status = 'completed'
               AND p.webhook_url IS NOT NULL AND p.webhook_secret_encrypted IS NOT NULL",
            [$tripId]
        );
        if (!$row) {
            return false;
        }

        $payload = [
            'id' => $row['id'],
            'type' => 'trip.completed',
            'created_at' => date('c'),
            'data' => [
                'trip_id' => $row['id'],
                'provider_code' => $row['provider_code'],
                'route_code' => $row['route_code'],
                'start_time' => $row['start_time'],
                'end_time' => $row['end_time'],
                'distance_km' => $row['distance_km'] === null ? null : (float) $row['distance_km'],
                'fare_amount' => $row['fare_amount'] === null ? null : (float) $row['fare_amount'],
            ],
        ];

        $inserted = $db->fetchOne(
            "INSERT INTO webhook_deliveries (provider_id, event_type, event_id, payload)
             VALUES (?, 'trip.completed', ?, ?)
             ON CONFLICT (provider_id, event_type, event_id) DO NOTHING
             RETURNING id",
            [$row['provider_id'], $row['id'], json_encode($payload, JSON_UNESCAPED_SLASHES)]
        );
        return (bool) $inserted;
    }

    /**
     * Create or replace a provider's webhook URL and secret. Returns the secret: it is shown once and stored encrypted.
     *
     * @throws \InvalidArgumentException for an unknown provider or an unacceptable URL
     */
    public static function configure(Database $db, string $providerCode, string $url): string
    {
        self::assertUrl($url);
        $provider = $db->fetchOne('SELECT id FROM transport_providers WHERE code = ?', [$providerCode]);
        if (!$provider) {
            throw new \InvalidArgumentException("No transport provider with code '{$providerCode}'");
        }

        $secret = 'whsec_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $encrypted = (new Encryption($db))->encrypt($secret, self::SECRET_CONTEXT);
        $db->update('transport_providers', [
            'webhook_url' => $url,
            'webhook_secret_encrypted' => $encrypted,
            'updated_at' => date('c'),
        ], 'id = ?', [$provider['id']]);

        return $secret;
    }

    /** Header value for a body at a given time. */
    public static function signature(string $secret, string $body, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * Check a received signature, as an operator's consumer should. Rejects timestamps more than
     * $toleranceSeconds from $now, to stop replays.
     */
    public static function verify(string $secret, string $body, string $header, int $now, int $toleranceSeconds = 300): bool
    {
        if (!preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)) {
            return false;
        }
        if (abs($now - (int) $m[1]) > $toleranceSeconds) {
            return false;
        }
        return hash_equals(self::signature($secret, $body, (int) $m[1]), $header);
    }

    /**
     * Send due deliveries. Returns counts: delivered, retry (will be tried again), failed (out of attempts).
     */
    public static function deliverDue(Database $db, int $batch = 50): array
    {
        $counts = ['delivered' => 0, 'retry' => 0, 'failed' => 0];

        $claimed = $db->fetchAll(
            "UPDATE webhook_deliveries d
             SET attempts = d.attempts + 1,
                 next_attempt_at = CURRENT_TIMESTAMP + INTERVAL '" . self::CLAIM_LEASE . "'
             WHERE d.id IN (
                SELECT id FROM webhook_deliveries
                WHERE status = 'pending' AND next_attempt_at <= CURRENT_TIMESTAMP
                ORDER BY next_attempt_at
                LIMIT " . (int) $batch . "
                FOR UPDATE SKIP LOCKED
             )
             RETURNING d.id, d.provider_id, d.event_type, d.event_id, d.payload, d.attempts"
        );

        foreach ($claimed as $delivery) {
            $provider = $db->fetchOne(
                'SELECT webhook_url, webhook_secret_encrypted FROM transport_providers WHERE id = ?',
                [$delivery['provider_id']]
            );

            [$code, $error] = self::send($db, $provider, $delivery);

            if ($code !== null && $code >= 200 && $code < 300) {
                $db->execute(
                    "UPDATE webhook_deliveries SET status = 'delivered', delivered_at = CURRENT_TIMESTAMP,
                            last_response_code = ?, last_error = NULL WHERE id = ?",
                    [$code, $delivery['id']]
                );
                $counts['delivered']++;
                continue;
            }

            $error = $error ?? "HTTP {$code}";
            if ((int) $delivery['attempts'] >= self::MAX_ATTEMPTS) {
                $db->execute(
                    "UPDATE webhook_deliveries SET status = 'failed', last_response_code = ?, last_error = ? WHERE id = ?",
                    [$code, substr($error, 0, 255), $delivery['id']]
                );
                $counts['failed']++;
            } else {
                $wait = self::BACKOFF_SECONDS[min((int) $delivery['attempts'] - 1, count(self::BACKOFF_SECONDS) - 1)];
                $db->execute(
                    "UPDATE webhook_deliveries SET next_attempt_at = CURRENT_TIMESTAMP + (? * INTERVAL '1 second'),
                            last_response_code = ?, last_error = ? WHERE id = ?",
                    [$wait, $code, substr($error, 0, 255), $delivery['id']]
                );
                $counts['retry']++;
            }
        }

        return $counts;
    }

    /** @return array{0: ?int, 1: ?string} response code and error text (one of them is set) */
    private static function send(Database $db, ?array $provider, array $delivery): array
    {
        if (!$provider || !$provider['webhook_url'] || !$provider['webhook_secret_encrypted']) {
            return [null, 'provider has no webhook configured'];
        }
        try {
            self::assertUrl($provider['webhook_url']);
            $secret = (new Encryption($db))->decrypt($provider['webhook_secret_encrypted'], self::SECRET_CONTEXT);
        } catch (\Throwable $e) {
            return [null, 'cannot send: ' . $e->getMessage()];
        }

        $body = $delivery['payload'];
        $timestamp = time();
        $ch = curl_init($provider['webhook_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-TPT-Event: ' . $delivery['event_type'],
                'X-TPT-Delivery: ' . $delivery['id'],
                'X-TPT-Signature: ' . self::signature($secret, $body, $timestamp),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [null, 'connection failed: ' . $error];
        }
        return [$code, null];
    }

    private static function assertUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (empty($parts['host'])) {
            throw new \InvalidArgumentException('webhook URL has no host');
        }
        if ($scheme === 'https') {
            return;
        }
        if ($scheme === 'http' && strtolower((string) getenv('APP_ENV')) === 'development') {
            return;
        }
        throw new \InvalidArgumentException('webhook URL must use https');
    }
}
