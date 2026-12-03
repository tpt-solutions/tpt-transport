<?php

namespace TPT\Core;

/**
 * Inbound SMS and WhatsApp messages for support (Twilio-style webhook: form fields From, To, Body, MessageSid).
 *
 * Decisions (follow the recommended defaults):
 *   - A request is processed only if it carries a valid X-Twilio-Signature. The shared secret is
 *     SMS_WEBHOOK_AUTH_TOKEN and the public URL the provider calls is SMS_WEBHOOK_URL. If either is unset,
 *     every request is refused, so the channel cannot be opened by accident.
 *   - Each message is stored once, keyed by MessageSid. A redelivery changes nothing.
 *   - A sender is matched by PhoneLookup (the same keyed hash phone login uses). A matched sender with an
 *     open ticket on the same channel from the last 24 hours gets the message appended to it. Otherwise a new
 *     ticket is opened in the "General Inquiry" category (or the first active category).
 *   - An unmatched sender is stored for triage, with no ticket, because a ticket needs a user.
 *   - Nothing is sent back. The reply is an empty TwiML document, so the provider does not auto-respond.
 */
class SupportInbound
{
    private const APPEND_WINDOW_HOURS = 24;
    private const SUBJECT_LENGTH = 60;

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * Check the provider signature. Twilio's algorithm: the full URL, then each POST parameter name and value
     * sorted by name, HMAC-SHA1 with the auth token, base64-encoded.
     */
    public static function signatureValid(string $url, array $params, string $signature, string $authToken): bool
    {
        if ($authToken === '' || $url === '' || $signature === '') {
            return false;
        }
        ksort($params, SORT_STRING);
        $data = $url;
        foreach ($params as $name => $value) {
            $data .= $name . (is_array($value) ? '' : (string) $value);
        }
        $expected = base64_encode(hash_hmac('sha1', $data, $authToken, true));
        return hash_equals($expected, $signature);
    }

    /**
     * @return array{result: string, ticket_id: ?string, channel: string}
     */
    public function receive(array $form, string $channelHint = 'sms'): array
    {
        $sid = trim((string) ($form['MessageSid'] ?? ''));
        $body = trim((string) ($form['Body'] ?? ''));
        $fromRaw = trim((string) ($form['From'] ?? ''));
        $to = trim((string) ($form['To'] ?? ''));

        if ($sid === '' || $body === '' || $fromRaw === '') {
            return ['result' => 'invalid', 'ticket_id' => null, 'channel' => $channelHint];
        }

        // WhatsApp arrives as "whatsapp:+263..."
        $channel = $channelHint;
        $from = $fromRaw;
        if (stripos($fromRaw, 'whatsapp:') === 0) {
            $channel = 'whatsapp';
            $from = substr($fromRaw, strlen('whatsapp:'));
        }

        // Store once. A duplicate MessageSid returns no row, and nothing else happens.
        $inserted = $this->db->fetchOne(
            "INSERT INTO support_inbound_messages (message_sid, channel, from_address, to_address, body, status)
             VALUES (?, ?, ?, ?, ?, 'unmatched')
             ON CONFLICT (message_sid) DO NOTHING
             RETURNING id",
            [$sid, $channel, $from, $to, $body]
        );
        if (!$inserted) {
            return ['result' => 'duplicate', 'ticket_id' => null, 'channel' => $channel];
        }
        $inboundId = $inserted['id'];

        $hash = PhoneLookup::hash($from);
        $user = $hash === null ? null : $this->db->fetchOne(
            'SELECT id FROM users WHERE phone_lookup_hash = ?',
            [$hash]
        );
        if (!$user) {
            return ['result' => 'unmatched', 'ticket_id' => null, 'channel' => $channel];
        }

        $open = $this->db->fetchOne(
            "SELECT id FROM support_tickets
             WHERE user_id = ? AND source = ? AND status IN ('open', 'in_progress', 'waiting_for_user')
               AND created_at >= NOW() - INTERVAL '" . self::APPEND_WINDOW_HOURS . " hours'
             ORDER BY created_at DESC LIMIT 1",
            [$user['id'], $channel]
        );

        if ($open) {
            $ticketId = $open['id'];
            $this->db->insert('support_ticket_messages', [
                'ticket_id' => $ticketId,
                'user_id' => $user['id'],
                'message' => $body,
                'message_type' => 'text',
            ]);
            $result = 'appended';
        } else {
            $ticketId = $this->openTicket($user['id'], $channel, $body);
            $result = 'ticketed';
        }

        $this->db->execute(
            'UPDATE support_inbound_messages SET status = ?, matched_user_id = ?, ticket_id = ? WHERE id = ?',
            [$result, $user['id'], $ticketId, $inboundId]
        );

        return ['result' => $result, 'ticket_id' => $ticketId, 'channel' => $channel];
    }

    private function openTicket(string $userId, string $channel, string $body): string
    {
        $category = $this->db->fetchOne(
            "SELECT id, sla_hours FROM support_categories
             WHERE is_active = true
             ORDER BY (name = 'General Inquiry') DESC, name
             LIMIT 1"
        );
        if (!$category) {
            throw new \RuntimeException('No active support category to file the message under');
        }

        $subject = (strlen($body) > self::SUBJECT_LENGTH ? substr($body, 0, self::SUBJECT_LENGTH - 1) . '…' : $body);
        $label = $channel === 'whatsapp' ? 'WhatsApp' : 'SMS';

        $row = $this->db->fetchOne(
            'INSERT INTO support_tickets (ticket_number, user_id, category_id, subject, description, status, priority,
                                          created_by, due_date, source, device_info)
             VALUES (?, ?, ?, ?, ?, \'open\', \'medium\', ?, ?, ?, ?::jsonb)
             RETURNING id',
            [
                $this->ticketNumber(),
                $userId,
                $category['id'],
                "{$label}: {$subject}",
                $body,
                $userId,
                date('c', strtotime('+' . (int) $category['sla_hours'] . ' hours')),
                $channel,
                json_encode(['platform' => $label]),
            ]
        );

        $this->db->insert('support_ticket_messages', [
            'ticket_id' => $row['id'],
            'user_id' => $userId,
            'message' => $body,
            'message_type' => 'text',
        ]);

        return $row['id'];
    }

    private function ticketNumber(): string
    {
        do {
            $number = 'TKT-' . date('Y') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
            $exists = $this->db->fetchOne('SELECT id FROM support_tickets WHERE ticket_number = ?', [$number]);
        } while ($exists);
        return $number;
    }
}
