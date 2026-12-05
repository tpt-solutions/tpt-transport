<?php
/**
 * Performance Optimization Migration
 * Adds composite indexes and optimizes database queries
 */

use TPT\Core\Database;

class AddPerformanceIndexes
{
    private $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function up()
    {
        $this->createCompositeIndexes();
        $this->createSpatialIndexes();
        $this->createPartialIndexes();
        $this->optimizeExistingIndexes();
    }

    public function down()
    {
        $this->dropCompositeIndexes();
        $this->dropSpatialIndexes();
        $this->dropPartialIndexes();
    }

    /**
     * Performance indexes are optional. Some reference tables or columns that are
     * not in the migrations yet (for example qr_codes, location_history). Skip those
     * with a log line rather than failing the whole migration chain.
     */
    private function createIndex($sql)
    {
        try {
            $this->db->raw($sql);
        } catch (\Throwable $e) {
            error_log('[migration] skipped performance index: ' . $sql . ' -- ' . $e->getMessage());
        }
    }

    private function createCompositeIndexes()
    {
        // User-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_users_email_active ON users(email, is_active)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_users_created_active ON users(created_at, is_active)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_users_phone_verified ON users(phone, phone_verified) WHERE phone IS NOT NULL");

        // Trip-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_user_status ON trips(user_id, status)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_user_created ON trips(user_id, created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_status_created ON trips(status, created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_route_status ON trips(route_id, status) WHERE route_id IS NOT NULL");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_start_end ON trips(start_time, end_time) WHERE start_time IS NOT NULL");

        // Transaction-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_user_type ON transactions(user_id, type)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_user_created ON transactions(user_id, created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_status_created ON transactions(status, created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_type_status ON transactions(type, status)");

        // Group-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_group_members_group_active ON group_members(group_id, is_active)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_group_members_user_active ON group_members(user_id, is_active)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_groups_owner_active ON groups(owner_id, is_active)");

        // Balance-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_balances_user_currency ON balances(user_id, currency) WHERE user_id IS NOT NULL");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_balances_group_currency ON balances(group_id, currency) WHERE group_id IS NOT NULL");

        // QR Code-related composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_qr_codes_user_used ON qr_codes(user_id, is_used)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_qr_codes_expires_used ON qr_codes(expires_at, is_used)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_qr_codes_trip_type ON qr_codes(trip_id, qr_type) WHERE trip_id IS NOT NULL");

        // Support ticket composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_user_status ON support_tickets(user_id, status)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_assigned_priority ON support_tickets(assigned_to, priority) WHERE assigned_to IS NOT NULL");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_status_created ON support_tickets(status, created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_category_status ON support_tickets(category_id, status) WHERE category_id IS NOT NULL");

        // Audit log composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_audit_log_user_action ON audit_log(user_id, action) WHERE user_id IS NOT NULL");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_audit_log_resource_action ON audit_log(resource_type, action)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_audit_log_created_severity ON audit_log(created_at DESC, severity)");

        // Location history composite indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_location_history_user_timestamp ON location_history(user_id, timestamp DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_location_analysis_user_timestamp ON location_analysis(user_id, timestamp DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_location_analysis_risk_timestamp ON location_analysis(risk_level, timestamp DESC)");
    }

    private function createSpatialIndexes()
    {
        // Optimize existing spatial indexes
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trip_locations_location_gist ON trip_locations USING GIST (location)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_crowdsourced_locations_location_gist ON crowdsourced_locations USING GIST (location)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_crowdsourced_trajectories_trajectory_gist ON crowdsourced_trajectories USING GIST (trajectory)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_geofences_boundary_gist ON geofences USING GIST (boundary)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_regions_boundary_gist ON regions USING GIST (boundary)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_vehicle_locations_location_gist ON vehicle_locations USING GIST (location)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_provider_vehicle_locations_location_gist ON provider_vehicle_locations USING GIST (location)");
    }

    private function createPartialIndexes()
    {
        // Partial indexes for better performance on filtered queries
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_active_only ON trips(created_at DESC) WHERE status = 'active'");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_completed_recent ON trips(end_time DESC) WHERE status = 'completed'");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_pending_only ON transactions(created_at DESC) WHERE status = 'pending'");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_qr_codes_active_only ON qr_codes(expires_at) WHERE is_used = false AND is_revoked = false");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_open_only ON support_tickets(created_at DESC) WHERE status IN ('open', 'in_progress', 'waiting_for_user')");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_audit_log_recent_only ON audit_log(created_at DESC)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_location_history_recent_only ON location_history(timestamp DESC)");
    }

    private function optimizeExistingIndexes()
    {
        // Rebuild indexes with better fill factor for frequently updated tables
        $this->createIndex("ALTER INDEX idx_trips_user SET (fillfactor = 70)");
        $this->createIndex("ALTER INDEX idx_transactions_user SET (fillfactor = 70)");
        $this->createIndex("ALTER INDEX idx_audit_log_user SET (fillfactor = 70)");
        $this->createIndex("ALTER INDEX idx_location_history_user SET (fillfactor = 70)");

        // Create covering indexes for common query patterns
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_users_covering ON users(id, email, first_name, last_name, is_active, created_at)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trips_covering ON trips(id, user_id, status, start_time, end_time, fare_amount, created_at)");
        $this->createIndex("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_transactions_covering ON transactions(id, user_id, type, amount, status, created_at)");
    }

    private function dropCompositeIndexes()
    {
        $indexes = [
            'idx_users_email_active',
            'idx_users_created_active',
            'idx_users_phone_verified',
            'idx_trips_user_status',
            'idx_trips_user_created',
            'idx_trips_status_created',
            'idx_trips_route_status',
            'idx_trips_start_end',
            'idx_transactions_user_type',
            'idx_transactions_user_created',
            'idx_transactions_status_created',
            'idx_transactions_type_status',
            'idx_group_members_group_active',
            'idx_group_members_user_active',
            'idx_groups_owner_active',
            'idx_balances_user_currency',
            'idx_balances_group_currency',
            'idx_qr_codes_user_used',
            'idx_qr_codes_expires_used',
            'idx_qr_codes_trip_type',
            'idx_support_tickets_user_status',
            'idx_support_tickets_assigned_priority',
            'idx_support_tickets_status_created',
            'idx_support_tickets_category_status',
            'idx_audit_log_user_action',
            'idx_audit_log_resource_action',
            'idx_audit_log_created_severity',
            'idx_location_history_user_timestamp',
            'idx_location_analysis_user_timestamp',
            'idx_location_analysis_risk_timestamp'
        ];

        foreach ($indexes as $index) {
            $this->db->raw("DROP INDEX CONCURRENTLY IF EXISTS $index");
        }
    }

    private function dropSpatialIndexes()
    {
        $indexes = [
            'idx_trip_locations_location_gist',
            'idx_crowdsourced_locations_location_gist',
            'idx_crowdsourced_trajectories_trajectory_gist',
            'idx_geofences_boundary_gist',
            'idx_regions_boundary_gist',
            'idx_vehicle_locations_location_gist',
            'idx_provider_vehicle_locations_location_gist'
        ];

        foreach ($indexes as $index) {
            $this->db->raw("DROP INDEX CONCURRENTLY IF EXISTS $index");
        }
    }

    private function dropPartialIndexes()
    {
        $indexes = [
            'idx_trips_active_only',
            'idx_trips_completed_recent',
            'idx_transactions_pending_only',
            'idx_qr_codes_active_only',
            'idx_support_tickets_open_only',
            'idx_audit_log_recent_only',
            'idx_location_history_recent_only',
            'idx_users_covering',
            'idx_trips_covering',
            'idx_transactions_covering'
        ];

        foreach ($indexes as $index) {
            $this->db->raw("DROP INDEX CONCURRENTLY IF EXISTS $index");
        }
    }
}
