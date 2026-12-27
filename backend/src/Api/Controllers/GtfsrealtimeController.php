<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\GtfsRealtimeFeed;

/**
 * GTFS-Realtime feeds. Public, like the other GET routes.
 *
 *   GET /api/gtfsrealtime/vehiclePositions/{providerCode}   protobuf FeedMessage (application/x-protobuf)
 */
class GtfsrealtimeController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function vehiclePositions(Request $request, $providerCode)
    {
        $provider = $this->db->fetchOne('SELECT id FROM transport_providers WHERE code = ? AND is_active = true', [$providerCode]);
        if (!$provider) {
            return Response::notFound('Provider not found');
        }

        // Latest position per active vehicle, only if recent. Speed is stored in km/h.
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT ON (v.id)
                    v.id, v.vehicle_number, r.route_code,
                    (vl.location->>'lat')::float AS latitude,
                    (vl.location->>'lng')::float AS longitude,
                    vl.speed AS speed_kmh, vl.heading, vl.recorded_at
             FROM vehicles v
             JOIN vehicle_locations vl ON vl.vehicle_id = v.id
             LEFT JOIN routes r ON r.id::text = v.route_id AND r.provider_id = v.provider_id
             WHERE v.provider_id = ? AND v.is_active = true
               AND vl.recorded_at >= NOW() - INTERVAL '" . (int) GtfsRealtimeFeed::MAX_AGE_SECONDS . " seconds'
               AND vl.location->>'lat' IS NOT NULL AND vl.location->>'lng' IS NOT NULL
             ORDER BY v.id, vl.recorded_at DESC",
            [$provider['id']]
        );

        $vehicles = [];
        foreach ($rows as $row) {
            $vehicles[] = [
                'id' => $row['id'],
                'vehicle_number' => $row['vehicle_number'],
                'route_code' => $row['route_code'],
                'latitude' => $row['latitude'],
                'longitude' => $row['longitude'],
                'speed_kmh' => $row['speed_kmh'] === null ? null : (float) $row['speed_kmh'],
                'heading' => $row['heading'] === null ? null : (float) $row['heading'],
                'recorded_at' => strtotime($row['recorded_at']),
            ];
        }

        header('Content-Type: ' . GtfsRealtimeFeed::CONTENT_TYPE);
        return GtfsRealtimeFeed::vehiclePositions($vehicles, time());
    }

    /**
     * GET /api/gtfsrealtime/alerts/{providerCode}. Alerts that have not ended yet, protobuf FeedMessage.
     */
    public function alerts(Request $request, $providerCode)
    {
        $provider = $this->db->fetchOne('SELECT id FROM transport_providers WHERE code = ? AND is_active = true', [$providerCode]);
        if (!$provider) {
            return Response::notFound('Provider not found');
        }

        $rows = $this->db->fetchAll(
            "SELECT a.id, r.route_code, a.cause, a.effect, a.header_text, a.description_text, a.url,
                    EXTRACT(EPOCH FROM a.starts_at)::bigint AS starts_at,
                    EXTRACT(EPOCH FROM a.ends_at)::bigint AS ends_at
             FROM service_alerts a
             LEFT JOIN routes r ON r.id = a.route_id
             WHERE a.provider_id = ? AND a.is_active = true
               AND (a.ends_at IS NULL OR a.ends_at > NOW())
             ORDER BY a.starts_at",
            [$provider['id']]
        );

        header('Content-Type: ' . GtfsRealtimeFeed::CONTENT_TYPE);
        return GtfsRealtimeFeed::serviceAlerts($providerCode, $rows, time());
    }

    /**
     * POST /api/gtfsrealtime/createAlert. Publishes a service alert for a provider.
     * Allowed for the provider's contact user and for anyone with admin.routes.update.
     */
    public function createAlert(Request $request)
    {
        $valid = $request->validate([
            'provider_code' => 'required|max:64',
            'header_text' => 'required|max:255',
            'description_text' => 'max:2000',
            'route_code' => 'max:64',
            'cause' => 'in:' . implode(',', array_keys(GtfsRealtimeFeed::CAUSES)),
            'effect' => 'in:' . implode(',', array_keys(GtfsRealtimeFeed::EFFECTS)),
        ]);
        if (!$valid) {
            return Response::validationError($request->errors());
        }

        $data = $request->all();
        $errors = [];

        $url = $data['url'] ?? null;
        if ($url !== null && $url !== '') {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                $errors['url'] = ['url must be an http or https address'];
            }
        }

        $startsAt = isset($data['starts_at']) && $data['starts_at'] !== '' ? strtotime($data['starts_at']) : time();
        if ($startsAt === false) {
            $errors['starts_at'] = ['starts_at must be a date and time'];
        }
        $endsAt = null;
        if (isset($data['ends_at']) && $data['ends_at'] !== '') {
            $endsAt = strtotime($data['ends_at']);
            if ($endsAt === false) {
                $errors['ends_at'] = ['ends_at must be a date and time'];
            } elseif ($startsAt !== false && $endsAt <= $startsAt) {
                $errors['ends_at'] = ['ends_at must be after starts_at'];
            }
        }
        if ($errors) {
            return Response::validationError($errors);
        }

        $provider = $this->db->fetchOne(
            'SELECT id, contact_user_id FROM transport_providers WHERE code = ? AND is_active = true',
            [$data['provider_code']]
        );
        if (!$provider) {
            return Response::notFound('Provider not found');
        }
        if (!$this->canManageProvider($request, $provider['contact_user_id'])) {
            return Response::forbidden('Only the provider contact or an administrator can publish alerts for this provider');
        }

        $routeId = null;
        if (!empty($data['route_code'])) {
            $route = $this->db->fetchOne(
                'SELECT id FROM routes WHERE provider_id = ? AND route_code = ?',
                [$provider['id'], $data['route_code']]
            );
            if (!$route) {
                return Response::validationError(['route_code' => ['No route with this code for this provider']]);
            }
            $routeId = $route['id'];
        }

        $now = date('c');
        $id = $this->db->insert('service_alerts', [
            'provider_id' => $provider['id'],
            'route_id' => $routeId,
            'cause' => $data['cause'] ?? 'UNKNOWN_CAUSE',
            'effect' => $data['effect'] ?? 'UNKNOWN_EFFECT',
            'header_text' => $data['header_text'],
            'description_text' => $data['description_text'] ?? null,
            'url' => $url ?: null,
            'starts_at' => date('c', $startsAt),
            'ends_at' => $endsAt === null ? null : date('c', $endsAt),
            'is_active' => true,
            'created_by' => $request->getUserId(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Response::success(['id' => $id], 'Alert created', 201);
    }

    /**
     * POST /api/gtfsrealtime/deactivateAlert/{alertId}. Takes an alert out of the feed. Same permission as createAlert.
     */
    public function deactivateAlert(Request $request, $alertId)
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $alertId)) {
            return Response::notFound('Alert not found');
        }

        $alert = $this->db->fetchOne(
            'SELECT a.id, tp.contact_user_id
             FROM service_alerts a JOIN transport_providers tp ON tp.id = a.provider_id
             WHERE a.id = ?',
            [$alertId]
        );
        if (!$alert) {
            return Response::notFound('Alert not found');
        }
        if (!$this->canManageProvider($request, $alert['contact_user_id'])) {
            return Response::forbidden('Only the provider contact or an administrator can change this alert');
        }

        $this->db->update('service_alerts', ['is_active' => false, 'updated_at' => date('c')], 'id = ?', [$alertId]);
        return Response::success(['id' => $alertId, 'is_active' => false], 'Alert deactivated');
    }

    /** The provider's contact user, or a holder of admin.routes.update. */
    private function canManageProvider(Request $request, $contactUserId): bool
    {
        $userId = $request->getUserId();
        if ($userId !== null && $contactUserId !== null && $userId === $contactUserId) {
            return true;
        }
        return $this->auth->hasPermission($request->user['id'] ?? null, 'admin.routes.update');
    }
}
