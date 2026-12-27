<?php
namespace TPT\Core;

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
use TPT\Core\Database;
use TPT\Core\Logger;
use TPT\Core\Auth\AuthManager;

/**
 * WebSocket Server for Real-time Transport Tracking
 * Handles live location updates, trip status, and notifications
 */
class WebSocketServer implements MessageComponentInterface
{
    protected $clients;
    protected $db;
    protected $logger;
    protected $userConnections = [];
    protected $tripSubscriptions = [];

    public function __construct()
    {
        $this->clients = new \SplObjectStorage;
        $this->db = Database::getInstance();
        $this->logger = new Logger();
    }

    /**
     * Handle new connection
     */
    public function onOpen(ConnectionInterface $conn)
    {
        $request = $conn->httpRequest ?? null;
        $origin = $request ? $request->getHeaderLine('Origin') : '';

        // Browsers always send Origin on a WebSocket handshake. Refuse origins that are not
        // allowed, which stops other sites from opening a socket with the user's cookie.
        // Clients without an Origin header must authenticate with an "authenticate" message.
        if ($origin !== '' && !$this->isAllowedOrigin($origin)) {
            $this->logger->warning("WebSocket refused: origin not allowed ({$origin})");
            $conn->close();
            return;
        }

        $this->clients->attach($conn);
        $this->logger->info("New WebSocket connection: {$conn->resourceId}");

        // Browser sessions: the HttpOnly auth cookie travels with the handshake, so no token
        // is needed in the URL.
        $cookieHeader = $request ? $request->getHeaderLine('Cookie') : '';
        $token = $this->cookieValue($cookieHeader, 'auth_token');
        if ($token !== null) {
            $this->authenticate($conn, $token);
        }

        // Send welcome message
        $conn->send(json_encode([
            'type' => 'connection_established',
            'connection_id' => $conn->resourceId,
            'timestamp' => date('c')
        ]));
    }

    /**
     * Handle incoming message
     */
    public function onMessage(ConnectionInterface $from, $msg)
    {
        try {
            $data = json_decode($msg, true);

            if (!$data || !isset($data['type'])) {
                $this->sendError($from, 'Invalid message format');
                return;
            }

            switch ($data['type']) {
                case 'authenticate':
                    $this->handleAuthentication($from, $data);
                    break;

                case 'subscribe_trip':
                    $this->handleTripSubscription($from, $data);
                    break;

                case 'unsubscribe_trip':
                    $this->handleTripUnsubscription($from, $data);
                    break;

                case 'location_update':
                    $this->handleLocationUpdate($from, $data);
                    break;

                case 'ping':
                    $this->handlePing($from, $data);
                    break;

                default:
                    $this->sendError($from, 'Unknown message type: ' . $data['type']);
            }

        } catch (\Exception $e) {
            $this->logger->error('WebSocket message error: ' . $e->getMessage());
            $this->sendError($from, 'Internal server error');
        }
    }

    /**
     * Handle connection close
     */
    public function onClose(ConnectionInterface $conn)
    {
        $this->clients->detach($conn);

        // Clean up user connections
        if (isset($this->userConnections[$conn->resourceId])) {
            $userId = $this->userConnections[$conn->resourceId];
            unset($this->userConnections[$conn->resourceId]);
            $this->logger->info("User {$userId} disconnected");
        }

        // Clean up trip subscriptions
        foreach ($this->tripSubscriptions as $tripId => $connections) {
            if (($key = array_search($conn->resourceId, $connections)) !== false) {
                unset($this->tripSubscriptions[$tripId][$key]);
                if (empty($this->tripSubscriptions[$tripId])) {
                    unset($this->tripSubscriptions[$tripId]);
                }
            }
        }

        $this->logger->info("WebSocket connection closed: {$conn->resourceId}");
    }

    /**
     * Handle connection error
     */
    public function onError(ConnectionInterface $conn, \Exception $e)
    {
        $this->logger->error("WebSocket error: " . $e->getMessage());
        $conn->close();
    }

    /**
     * Handle user authentication
     */
    private function handleAuthentication(ConnectionInterface $conn, $data)
    {
        if (!isset($data['token']) || !is_string($data['token'])) {
            $this->sendError($conn, 'Authentication token required');
            return;
        }
        $this->authenticate($conn, $data['token']);
    }

    /**
     * Validates a token the same way the HTTP middleware does (signature, expiry, active user).
     * Returns true when the connection was authenticated.
     */
    private function authenticate(ConnectionInterface $conn, $token)
    {
        try {
            $validation = (new AuthManager())->validateToken($token);

            if (empty($validation['valid'])) {
                $this->sendError($conn, 'Invalid authentication token');
                return false;
            }

            $userId = $validation['user']['id'];
            $this->userConnections[$conn->resourceId] = $userId;

            $conn->send(json_encode([
                'type' => 'authenticated',
                'user_id' => $userId,
                'timestamp' => date('c')
            ]));

            $this->logger->info("User {$userId} authenticated via WebSocket");
            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Authentication error: ' . $e->getMessage());
            $this->sendError($conn, 'Authentication failed');
            return false;
        }
    }

    /**
     * Origin is allowed when it is listed in ALLOWED_ORIGINS (comma-separated), or when
     * ALLOWED_ORIGINS explicitly contains '*'.
     */
    private function isAllowedOrigin($origin)
    {
        $allowed = array_filter(array_map('trim', explode(',', ALLOWED_ORIGINS)));
        return in_array('*', $allowed, true) || in_array($origin, $allowed, true);
    }

    /**
     * Reads one cookie value from a Cookie header ("a=1; b=2"). Returns null when absent.
     */
    private function cookieValue($cookieHeader, $name)
    {
        foreach (explode(';', (string) $cookieHeader) as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && $parts[0] === $name && $parts[1] !== '') {
                return urldecode($parts[1]);
            }
        }
        return null;
    }

    /**
     * Handle trip subscription
     */
    private function handleTripSubscription(ConnectionInterface $conn, $data)
    {
        if (!isset($this->userConnections[$conn->resourceId])) {
            $this->sendError($conn, 'Authentication required');
            return;
        }

        if (!isset($data['trip_id'])) {
            $this->sendError($conn, 'Trip ID required');
            return;
        }

        $tripId = $data['trip_id'];
        $userId = $this->userConnections[$conn->resourceId];

        // Verify user has access to this trip
        $trip = $this->db->fetchOne("SELECT * FROM trips WHERE id = ? AND user_id = ?", [$tripId, $userId]);

        if (!$trip) {
            $this->sendError($conn, 'Trip not found or access denied');
            return;
        }

        // Add subscription
        if (!isset($this->tripSubscriptions[$tripId])) {
            $this->tripSubscriptions[$tripId] = [];
        }

        if (!in_array($conn->resourceId, $this->tripSubscriptions[$tripId])) {
            $this->tripSubscriptions[$tripId][] = $conn->resourceId;
        }

        $conn->send(json_encode([
            'type' => 'subscribed',
            'trip_id' => $tripId,
            'timestamp' => date('c')
        ]));

        $this->logger->info("User {$userId} subscribed to trip {$tripId}");
    }

    /**
     * Handle trip unsubscription
     */
    private function handleTripUnsubscription(ConnectionInterface $conn, $data)
    {
        if (!isset($data['trip_id'])) {
            $this->sendError($conn, 'Trip ID required');
            return;
        }

        $tripId = $data['trip_id'];

        if (isset($this->tripSubscriptions[$tripId])) {
            if (($key = array_search($conn->resourceId, $this->tripSubscriptions[$tripId])) !== false) {
                unset($this->tripSubscriptions[$tripId][$key]);

                if (empty($this->tripSubscriptions[$tripId])) {
                    unset($this->tripSubscriptions[$tripId]);
                }
            }
        }

        $conn->send(json_encode([
            'type' => 'unsubscribed',
            'trip_id' => $tripId,
            'timestamp' => date('c')
        ]));
    }

    /**
     * Handle location update
     */
    private function handleLocationUpdate(ConnectionInterface $conn, $data)
    {
        if (!isset($this->userConnections[$conn->resourceId])) {
            $this->sendError($conn, 'Authentication required');
            return;
        }

        $required = ['trip_id', 'latitude', 'longitude'];
        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $this->sendError($conn, "Missing required field: {$field}");
                return;
            }
        }

        $userId = $this->userConnections[$conn->resourceId];
        $tripId = $data['trip_id'];

        try {
            // Insert location update
            $this->db->insert('trip_locations', [
                'trip_id' => $tripId,
                'location' => "POINT({$data['longitude']} {$data['latitude']})",
                'accuracy' => $data['accuracy'] ?? null,
                'speed' => $data['speed'] ?? null,
                'heading' => $data['heading'] ?? null
            ]);

            // Broadcast to subscribers
            $this->broadcastToTrip($tripId, [
                'type' => 'location_update',
                'trip_id' => $tripId,
                'user_id' => $userId,
                'location' => [
                    'latitude' => $data['latitude'],
                    'longitude' => $data['longitude'],
                    'accuracy' => $data['accuracy'] ?? null,
                    'speed' => $data['speed'] ?? null,
                    'heading' => $data['heading'] ?? null
                ],
                'timestamp' => date('c')
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Location update error: ' . $e->getMessage());
            $this->sendError($conn, 'Failed to update location');
        }
    }

    /**
     * Handle ping message
     */
    private function handlePing(ConnectionInterface $conn, $data)
    {
        $conn->send(json_encode([
            'type' => 'pong',
            'timestamp' => date('c')
        ]));
    }

    /**
     * Send error message to client
     */
    private function sendError(ConnectionInterface $conn, $message)
    {
        $conn->send(json_encode([
            'type' => 'error',
            'message' => $message,
            'timestamp' => date('c')
        ]));
    }

    /**
     * Broadcast message to all subscribers of a trip
     */
    public function broadcastToTrip($tripId, $message)
    {
        if (!isset($this->tripSubscriptions[$tripId])) {
            return;
        }

        $messageJson = json_encode($message);

        foreach ($this->clients as $client) {
            if (in_array($client->resourceId, $this->tripSubscriptions[$tripId])) {
                $client->send($messageJson);
            }
        }
    }

    /**
     * Broadcast message to specific user
     */
    public function broadcastToUser($userId, $message)
    {
        $connectionId = array_search($userId, $this->userConnections);

        if ($connectionId === false) {
            return;
        }

        foreach ($this->clients as $client) {
            if ($client->resourceId == $connectionId) {
                $client->send(json_encode($message));
                break;
            }
        }
    }

    /**
     * Broadcast message to all connected clients
     */
    public function broadcast($message)
    {
        $messageJson = json_encode($message);

        foreach ($this->clients as $client) {
            $client->send($messageJson);
        }
    }
}
?>
