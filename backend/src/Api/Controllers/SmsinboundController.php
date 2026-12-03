<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\SupportInbound;

/**
 * Inbound SMS and WhatsApp messages from the provider's webhook. Public: the request is authenticated by its
 * X-Twilio-Signature, not by a user token. See SupportInbound for the rules.
 *
 *   POST /api/smsinbound/receive
 */
class SmsinboundController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function receive(Request $request)
    {
        $token = (string) getenv('SMS_WEBHOOK_AUTH_TOKEN');
        $url = (string) getenv('SMS_WEBHOOK_URL');
        if ($token === '' || $url === '') {
            // Refuse everything until both are set, so the channel cannot be opened by accident
            return Response::error('Inbound messages are not configured', 503);
        }

        $signature = $_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? '';
        if (!SupportInbound::signatureValid($url, $_POST, $signature, $token)) {
            return Response::error('Invalid signature', 403);
        }

        (new SupportInbound($this->db))->receive($_POST);

        // Empty TwiML: nothing is sent back to the sender
        header('Content-Type: text/xml; charset=utf-8');
        return '<?xml version="1.0" encoding="UTF-8"?><Response/>';
    }
}
