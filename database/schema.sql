-- TPT Transport Database Schema
-- PostgreSQL 13+ compatible

-- Enable necessary extensions
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "postgis";

-- Users table
CREATE TABLE users (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    email VARCHAR(255) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100),
    last_name VARCHAR(100),
    phone VARCHAR(20),
    date_of_birth DATE,
    profile_image_url VARCHAR(500),
    is_active BOOLEAN DEFAULT true,
    email_verified BOOLEAN DEFAULT false,
    phone_verified BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    last_login_at TIMESTAMP WITH TIME ZONE
);

-- User roles for RBAC
CREATE TABLE roles (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(50) UNIQUE NOT NULL,
    description TEXT,
    is_system_role BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- User role assignments
CREATE TABLE user_roles (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role_id UUID NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
    assigned_by UUID REFERENCES users(id),
    assigned_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, role_id)
);

-- Permissions
CREATE TABLE permissions (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) UNIQUE NOT NULL,
    description TEXT,
    resource VARCHAR(100) NOT NULL,
    action VARCHAR(50) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Role permissions
CREATE TABLE role_permissions (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    role_id UUID NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
    permission_id UUID NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(role_id, permission_id)
);

-- Groups (Family/Company accounts)
CREATE TABLE groups (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    type VARCHAR(20) NOT NULL CHECK (type IN ('family', 'company')),
    owner_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    description TEXT,
    max_members INTEGER DEFAULT 10,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Group members
CREATE TABLE group_members (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    group_id UUID NOT NULL REFERENCES groups(id) ON DELETE CASCADE,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role VARCHAR(20) DEFAULT 'member' CHECK (role IN ('owner', 'admin', 'member')),
    joined_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    invited_by UUID REFERENCES users(id),
    spending_limit DECIMAL(10,2),
    is_active BOOLEAN DEFAULT true,
    removed_at TIMESTAMP WITH TIME ZONE,
    removed_by UUID REFERENCES users(id),
    removal_reason TEXT,
    UNIQUE(group_id, user_id)
);

-- Group invitations
CREATE TABLE group_invitations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    group_id UUID NOT NULL REFERENCES groups(id) ON DELETE CASCADE,
    invitee_email VARCHAR(255) NOT NULL,
    invited_by UUID NOT NULL REFERENCES users(id),
    role VARCHAR(20) DEFAULT 'member' CHECK (role IN ('member', 'admin')),
    invitation_token VARCHAR(64) NOT NULL UNIQUE,
    message TEXT,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'accepted', 'rejected', 'expired', 'cancelled')),
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    accepted_at TIMESTAMP WITH TIME ZONE,
    rejected_at TIMESTAMP WITH TIME ZONE,
    rejection_reason TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Balances
CREATE TABLE balances (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE CASCADE,
    group_id UUID REFERENCES groups(id) ON DELETE CASCADE,
    currency VARCHAR(3) DEFAULT 'USD',
    amount DECIMAL(15,2) DEFAULT 0.00,
    available_amount DECIMAL(15,2) DEFAULT 0.00,
    held_amount DECIMAL(15,2) DEFAULT 0.00,
    auto_topup_enabled BOOLEAN DEFAULT false,
    auto_topup_amount DECIMAL(10,2),
    low_balance_threshold DECIMAL(10,2) DEFAULT 5.00,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CHECK ((user_id IS NOT NULL AND group_id IS NULL) OR (user_id IS NULL AND group_id IS NOT NULL))
);

-- Transport providers
CREATE TABLE transport_providers (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    type VARCHAR(20) NOT NULL CHECK (type IN ('bus', 'train', 'ferry', 'tram', 'metro')),
    website VARCHAR(500),
    contact_email VARCHAR(255),
    contact_phone VARCHAR(20),
    api_endpoint VARCHAR(500),
    api_key_hash VARCHAR(255),
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Routes
CREATE TABLE routes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    route_code VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    start_location VARCHAR(255) NOT NULL,
    end_location VARCHAR(255) NOT NULL,
    distance_km DECIMAL(8,2),
    estimated_duration_minutes INTEGER,
    is_active BOOLEAN DEFAULT true,
    route_geometry GEOMETRY(LINESTRING, 4326),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider_id, route_code)
);

-- Fare schemes
CREATE TABLE fare_schemes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    description TEXT,
    provider_id UUID REFERENCES transport_providers(id) ON DELETE CASCADE,
    is_global BOOLEAN DEFAULT false,
    valid_from TIMESTAMP WITH TIME ZONE,
    valid_until TIMESTAMP WITH TIME ZONE,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Fare rules
CREATE TABLE fare_rules (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    scheme_id UUID NOT NULL REFERENCES fare_schemes(id) ON DELETE CASCADE,
    route_id UUID REFERENCES routes(id) ON DELETE CASCADE,
    user_category VARCHAR(50), -- 'adult', 'child', 'senior', 'student', etc.
    base_fare DECIMAL(8,2) NOT NULL,
    per_km_rate DECIMAL(6,2),
    minimum_fare DECIMAL(6,2),
    maximum_fare DECIMAL(8,2),
    discount_percentage DECIMAL(5,2) DEFAULT 0.00,
    conditions JSONB, -- Flexible conditions for complex rules
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Trips
CREATE TABLE trips (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
    route_id UUID REFERENCES routes(id),
    start_location GEOMETRY(POINT, 4326),
    end_location GEOMETRY(POINT, 4326),
    start_time TIMESTAMP WITH TIME ZONE,
    end_time TIMESTAMP WITH TIME ZONE,
    distance_km DECIMAL(8,2),
    fare_amount DECIMAL(8,2),
    fare_scheme_id UUID REFERENCES fare_schemes(id),
    status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'completed', 'cancelled', 'suspended')),
    checkin_method VARCHAR(20) DEFAULT 'manual' CHECK (checkin_method IN ('manual', 'qr', 'auto')),
    checkout_method VARCHAR(20) DEFAULT 'manual' CHECK (checkout_method IN ('manual', 'qr', 'auto')),
    device_info JSONB,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Trip locations (for tracking)
CREATE TABLE trip_locations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    trip_id UUID NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    location GEOMETRY(POINT, 4326) NOT NULL,
    accuracy DECIMAL(6,2),
    speed DECIMAL(6,2),
    heading DECIMAL(6,2),
    recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    is_crowdsourced BOOLEAN DEFAULT false
);

-- Transactions
CREATE TABLE transactions (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
    trip_id UUID REFERENCES trips(id) ON DELETE SET NULL,
    type VARCHAR(20) NOT NULL CHECK (type IN ('topup', 'payment', 'refund', 'transfer', 'fee')),
    amount DECIMAL(10,2) NOT NULL,
    currency VARCHAR(3) DEFAULT 'USD',
    payment_method VARCHAR(50), -- 'credit_card', 'paypal', 'bank_transfer', etc.
    external_transaction_id VARCHAR(255),
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'completed', 'failed', 'cancelled')),
    description TEXT,
    metadata JSONB,
    processed_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    ip_address INET,
    user_agent TEXT,
    device_fingerprint VARCHAR(128)
);

-- Fraud Analysis Results
CREATE TABLE fraud_analysis_results (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    transaction_id UUID REFERENCES transactions(id) ON DELETE SET NULL,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
    amount DECIMAL(10,2) NOT NULL,
    risk_score DECIMAL(3,2) NOT NULL CHECK (risk_score >= 0.0 AND risk_score <= 1.0),
    risk_level VARCHAR(20) NOT NULL CHECK (risk_level IN ('low', 'medium', 'high', 'critical')),
    risk_factors JSONB,
    recommendations JSONB,
    requires_review BOOLEAN DEFAULT false,
    should_block BOOLEAN DEFAULT false,
    analysis_metadata JSONB,
    reviewed_by UUID REFERENCES users(id),
    review_decision VARCHAR(20) CHECK (review_decision IN ('approved', 'rejected', 'escalated')),
    review_notes TEXT,
    review_timestamp TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Device Sharing Analysis
CREATE TABLE device_sharing_analysis (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    device_fingerprint VARCHAR(128) NOT NULL,
    risk_score DECIMAL(3,2) NOT NULL CHECK (risk_score >= 0.0 AND risk_score <= 1.0),
    risk_level VARCHAR(20) NOT NULL CHECK (risk_level IN ('low', 'medium', 'high', 'critical')),
    sharing_indicators JSONB,
    recommendations JSONB,
    is_shared_account BOOLEAN DEFAULT false,
    confidence DECIMAL(3,2) NOT NULL CHECK (confidence >= 0.0 AND confidence <= 1.0),
    analysis_metadata JSONB,
    reviewed_by UUID REFERENCES users(id),
    review_decision VARCHAR(20) CHECK (review_decision IN ('approved', 'rejected', 'escalated')),
    review_notes TEXT,
    review_timestamp TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- QR Codes for secure authentication and payments
CREATE TABLE qr_codes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    trip_id UUID REFERENCES trips(id) ON DELETE CASCADE,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash VARCHAR(64) NOT NULL UNIQUE,
    action VARCHAR(20), -- 'checkin', 'checkout', 'payment'
    amount DECIMAL(10,2),
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    is_used BOOLEAN DEFAULT false,
    used_at TIMESTAMP WITH TIME ZONE,
    used_ip_address INET,
    used_user_agent TEXT,
    used_device_fingerprint VARCHAR(128),
    is_revoked BOOLEAN DEFAULT false,
    revoked_at TIMESTAMP WITH TIME ZONE,
    revoked_by UUID REFERENCES users(id),
    revocation_reason TEXT,
    ip_address INET,
    user_agent TEXT,
    device_fingerprint VARCHAR(128),
    seq_num INTEGER,
    qr_type VARCHAR(20) DEFAULT 'trip_qr', -- 'trip_qr', 'payment_qr'
    version VARCHAR(10) DEFAULT '1.0',
    payment_reference VARCHAR(50),
    metadata JSONB,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- QR Code scan attempts and history
CREATE TABLE qr_code_scans (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    qr_code_id UUID NOT NULL REFERENCES qr_codes(id) ON DELETE CASCADE,
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    ip_address INET,
    user_agent TEXT,
    device_fingerprint VARCHAR(128),
    location_data JSONB,
    scan_result VARCHAR(20) DEFAULT 'successful', -- 'successful', 'failed', 'expired', 'revoked'
    failure_reason TEXT,
    risk_score DECIMAL(3,2) DEFAULT 0.0,
    validation_time_ms INTEGER,
    scanned_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- QR Code security events
CREATE TABLE qr_code_security_events (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    qr_code_id UUID REFERENCES qr_codes(id) ON DELETE SET NULL,
    event_type VARCHAR(50) NOT NULL, -- 'tampering_detected', 'replay_attempt', 'rate_limit_exceeded', 'suspicious_scan'
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    description TEXT,
    details JSONB,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP WITH TIME ZONE,
    resolution TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support ticket categories
CREATE TABLE support_categories (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) NOT NULL,
    description TEXT,
    icon VARCHAR(50),
    color VARCHAR(7), -- Hex color code
    priority INTEGER DEFAULT 1, -- Display order
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support tickets
CREATE TABLE support_tickets (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    ticket_number VARCHAR(20) UNIQUE NOT NULL, -- Auto-generated: SUP-20250101-0001
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    category_id UUID REFERENCES support_categories(id),
    subject VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    priority VARCHAR(10) DEFAULT 'medium' CHECK (priority IN ('low', 'medium', 'high', 'urgent')),
    status VARCHAR(20) DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'waiting_for_user', 'resolved', 'closed')),
    assigned_to UUID REFERENCES users(id), -- Support agent
    tags TEXT[], -- Array of tags for filtering
    metadata JSONB, -- Additional ticket data
    first_response_at TIMESTAMP WITH TIME ZONE,
    resolved_at TIMESTAMP WITH TIME ZONE,
    closed_at TIMESTAMP WITH TIME ZONE,
    sla_deadline TIMESTAMP WITH TIME ZONE,
    satisfaction_rating INTEGER CHECK (satisfaction_rating >= 1 AND satisfaction_rating <= 5),
    satisfaction_feedback TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support ticket messages
CREATE TABLE support_ticket_messages (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message TEXT NOT NULL,
    is_internal BOOLEAN DEFAULT false, -- Internal notes for support team
    message_type VARCHAR(20) DEFAULT 'message' CHECK (message_type IN ('message', 'note', 'system')),
    attachments JSONB, -- File attachments metadata
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support agent capacity and workload
CREATE TABLE support_agent_capacity (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    agent_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    max_concurrent_tickets INTEGER DEFAULT 10,
    max_daily_tickets INTEGER DEFAULT 50,
    skill_categories TEXT[], -- Categories agent can handle
    is_available BOOLEAN DEFAULT true,
    current_active_tickets INTEGER DEFAULT 0,
    last_assignment_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(agent_id)
);

-- Support ticket assignment rules
CREATE TABLE support_assignment_rules (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) NOT NULL,
    strategy VARCHAR(50) NOT NULL, -- 'load_balance', 'round_robin', 'skill_based', 'priority_based'
    conditions JSONB, -- Complex conditions for when to apply this rule
    priority INTEGER DEFAULT 1,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support ticket assignment history
CREATE TABLE support_ticket_assignments (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
    assigned_to UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    assigned_by UUID REFERENCES users(id), -- NULL for auto-assignment
    assignment_method VARCHAR(20) DEFAULT 'auto', -- 'auto', 'manual', 'reassign'
    assigned_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    unassigned_at TIMESTAMP WITH TIME ZONE,
    reason TEXT
);

-- Support ticket attachments
CREATE TABLE support_ticket_attachments (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    ticket_id UUID REFERENCES support_tickets(id) ON DELETE CASCADE,
    message_id UUID REFERENCES support_ticket_messages(id) ON DELETE CASCADE,
    filename VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    file_size INTEGER NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    uploaded_by UUID NOT NULL REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support canned responses
CREATE TABLE support_canned_responses (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    title VARCHAR(255) NOT NULL,
    category_id UUID REFERENCES support_categories(id),
    content TEXT NOT NULL,
    tags TEXT[],
    is_active BOOLEAN DEFAULT true,
    created_by UUID NOT NULL REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Support knowledge base articles
CREATE TABLE support_kb_articles (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    title VARCHAR(255) NOT NULL,
    content TEXT NOT NULL,
    category_id UUID REFERENCES support_categories(id),
    tags TEXT[],
    view_count INTEGER DEFAULT 0,
    helpful_count INTEGER DEFAULT 0,
    is_published BOOLEAN DEFAULT true,
    created_by UUID NOT NULL REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Vehicles table
CREATE TABLE vehicles (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    route_id UUID REFERENCES routes(id),
    vehicle_number VARCHAR(50) NOT NULL,
    vehicle_type VARCHAR(20) NOT NULL CHECK (vehicle_type IN ('bus', 'train', 'ferry', 'tram', 'minibus')),
    capacity INTEGER,
    license_plate VARCHAR(20),
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider_id, vehicle_number)
);

-- Vehicle locations for live tracking
CREATE TABLE vehicle_locations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    vehicle_id UUID NOT NULL REFERENCES vehicles(id) ON DELETE CASCADE,
    location GEOMETRY(POINT, 4326) NOT NULL,
    speed DECIMAL(6,2),
    heading DECIMAL(6,2),
    status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'inactive', 'maintenance', 'out_of_service')),
    recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Crowdsourced locations
CREATE TABLE crowdsourced_locations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL, -- Anonymous if null
    route_id UUID REFERENCES routes(id),
    location GEOMETRY(POINT, 4326) NOT NULL,
    accuracy DECIMAL(6,2),
    speed DECIMAL(6,2),
    transport_type VARCHAR(20),
    detected_transport VARCHAR(20), -- AI-detected transport mode
    is_anonymized BOOLEAN DEFAULT true,
    recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP WITH TIME ZONE DEFAULT (CURRENT_TIMESTAMP + INTERVAL '24 hours')
);

-- Crowdsourced trajectories for route validation
CREATE TABLE crowdsourced_trajectories (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    route_id UUID REFERENCES routes(id),
    trajectory GEOMETRY(LINESTRING, 4326) NOT NULL,
    start_time TIMESTAMP WITH TIME ZONE NOT NULL,
    end_time TIMESTAMP WITH TIME ZONE NOT NULL,
    transport_mode VARCHAR(20) NOT NULL,
    is_anonymized BOOLEAN DEFAULT true,
    submitted_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- User privacy settings for crowdsourced features
CREATE TABLE user_privacy_settings (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    location_sharing BOOLEAN DEFAULT true,
    anonymize_data BOOLEAN DEFAULT true,
    transport_detection BOOLEAN DEFAULT true,
    crowdsourced_contribution BOOLEAN DEFAULT true,
    data_retention_days INTEGER DEFAULT 90,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id)
);

-- Provider API credentials
CREATE TABLE provider_credentials (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    api_key VARCHAR(128) NOT NULL UNIQUE,
    api_secret VARCHAR(128) NOT NULL,
    is_active BOOLEAN DEFAULT true,
    expires_at TIMESTAMP WITH TIME ZONE,
    last_used_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Provider trip data from integrations
CREATE TABLE provider_trip_data (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_trip_id VARCHAR(255) NOT NULL,
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    passenger_count INTEGER DEFAULT 1,
    fare_amount DECIMAL(10,2),
    distance DECIMAL(8,2),
    start_time TIMESTAMP WITH TIME ZONE,
    end_time TIMESTAMP WITH TIME ZONE,
    route_id UUID REFERENCES routes(id),
    raw_data JSONB,
    processed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider_id, provider_trip_id)
);

-- Provider vehicle locations
CREATE TABLE provider_vehicle_locations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_vehicle_id VARCHAR(255) NOT NULL,
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    location GEOMETRY(POINT, 4326) NOT NULL,
    speed DECIMAL(6,2),
    heading DECIMAL(6,2),
    status VARCHAR(20) DEFAULT 'active',
    recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    raw_data JSONB
);

-- Provider fare updates
CREATE TABLE provider_fare_updates (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_fare_id VARCHAR(255) NOT NULL,
    provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
    route_id UUID REFERENCES routes(id),
    fare_type VARCHAR(50) DEFAULT 'standard',
    base_fare DECIMAL(8,2) NOT NULL,
    per_km_rate DECIMAL(6,2),
    valid_from TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    valid_until TIMESTAMP WITH TIME ZONE,
    conditions JSONB,
    is_active BOOLEAN DEFAULT true,
    last_updated TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    raw_data JSONB,
    UNIQUE(provider_id, provider_fare_id)
);

-- Webhook logs for provider integrations
CREATE TABLE webhook_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    provider_id UUID REFERENCES transport_providers(id) ON DELETE SET NULL,
    event_type VARCHAR(100) NOT NULL,
    payload JSONB,
    result JSONB,
    processed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Partnerships and agreements
CREATE TABLE partnerships (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    partner_name VARCHAR(255) NOT NULL,
    partner_type VARCHAR(50) NOT NULL,
    contact_info JSONB,
    agreement_terms JSONB,
    data_sharing JSONB,
    revenue_sharing DECIMAL(5,2) DEFAULT 0.00,
    start_date DATE NOT NULL,
    end_date DATE,
    status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'inactive', 'terminated', 'pending')),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- User onboarding progress
CREATE TABLE user_onboarding (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    current_step VARCHAR(50) DEFAULT 'welcome',
    completed_steps TEXT[] DEFAULT '{}',
    is_completed BOOLEAN DEFAULT false,
    skipped BOOLEAN DEFAULT false,
    started_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMP WITH TIME ZONE,
    last_updated TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id)
);

-- User preferences
CREATE TABLE user_preferences (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    theme VARCHAR(20) DEFAULT 'system' CHECK (theme IN ('light', 'dark', 'system')),
    language VARCHAR(10) DEFAULT 'en',
    currency VARCHAR(3) DEFAULT 'USD',
    notifications JSONB DEFAULT '{}',
    privacy JSONB DEFAULT '{}',
    accessibility JSONB DEFAULT '{}',
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id)
);

-- Geographic regions for multi-tenant architecture
CREATE TABLE regions (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    code VARCHAR(10) NOT NULL UNIQUE,
    type VARCHAR(20) NOT NULL CHECK (type IN ('country', 'city', 'district', 'region')),
    parent_region_id UUID REFERENCES regions(id) ON DELETE SET NULL,
    boundary GEOMETRY(POLYGON, 4326) NOT NULL,
    timezone VARCHAR(50) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    languages TEXT[] DEFAULT '{en}',
    is_active BOOLEAN DEFAULT true,
    metadata JSONB DEFAULT '{}',
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Geographic access rules
CREATE TABLE geographic_access_rules (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
    rule_type VARCHAR(20) NOT NULL CHECK (rule_type IN ('allow', 'deny', 'service_restriction')),
    service_type VARCHAR(20) NOT NULL CHECK (service_type IN ('transport', 'payment', 'feature')),
    service_name VARCHAR(100) NOT NULL,
    conditions JSONB DEFAULT '[]',
    is_active BOOLEAN DEFAULT true,
    priority INTEGER DEFAULT 50 CHECK (priority >= 1 AND priority <= 100),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Geofences for location-based services
CREATE TABLE geofences (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
    boundary GEOMETRY(POLYGON, 4326) NOT NULL,
    geofence_type VARCHAR(20) NOT NULL CHECK (geofence_type IN ('service_area', 'restricted_area', 'pricing_zone')),
    properties JSONB DEFAULT '{}',
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Regional fare schemes
CREATE TABLE regional_fare_schemes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    base_fare DECIMAL(8,2) NOT NULL,
    per_km_rate DECIMAL(6,2) DEFAULT 0.00,
    per_minute_rate DECIMAL(6,2) DEFAULT 0.00,
    minimum_fare DECIMAL(6,2) DEFAULT 0.00,
    maximum_fare DECIMAL(8,2),
    currency VARCHAR(3) NOT NULL,
    is_active BOOLEAN DEFAULT true,
    valid_from DATE NOT NULL,
    valid_until DATE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Physical tokens (smart cards, NFC tags, QR codes)
CREATE TABLE physical_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_type VARCHAR(20) NOT NULL CHECK (token_type IN ('smart_card', 'nfc_tag', 'qr_code', 'printed_qr')),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
    token_uid VARCHAR(32) NOT NULL UNIQUE,
    token_format VARCHAR(30),
    batch_id VARCHAR(32),
    status VARCHAR(20) DEFAULT 'inactive' CHECK (status IN ('inactive', 'active', 'suspended', 'expired', 'lost', 'stolen')),
    initial_balance DECIMAL(10,2) DEFAULT 0.00,
    current_balance DECIMAL(10,2) DEFAULT 0.00,
    currency VARCHAR(3) DEFAULT 'USD',
    valid_from DATE,
    valid_until DATE,
    max_daily_limit DECIMAL(8,2),
    max_transaction_limit DECIMAL(8,2),
    daily_usage DECIMAL(8,2) DEFAULT 0.00,
    allowed_transport_types TEXT[] DEFAULT '{bus,train,ferry,tram}',
    qr_data JSONB,
    qr_code_url VARCHAR(500),
    metadata JSONB DEFAULT '{}',
    activated_at TIMESTAMP WITH TIME ZONE,
    activated_by_ip INET,
    device_fingerprint VARCHAR(128),
    deactivated_at TIMESTAMP WITH TIME ZONE,
    deactivation_reason VARCHAR(50),
    deactivation_notes TEXT,
    suspended_at TIMESTAMP WITH TIME ZONE,
    suspension_reason VARCHAR(50),
    last_accessed_at TIMESTAMP WITH TIME ZONE,
    last_authenticated_at TIMESTAMP WITH TIME ZONE,
    last_reader_id VARCHAR(100),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token activation codes
CREATE TABLE token_activation_codes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
    activation_code VARCHAR(16) NOT NULL,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    used BOOLEAN DEFAULT false,
    used_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token events and audit log
CREATE TABLE token_events (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
    event_type VARCHAR(50) NOT NULL,
    details JSONB DEFAULT '{}',
    ip_address INET,
    user_agent TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token security events
CREATE TABLE token_security_events (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_id UUID REFERENCES physical_tokens(id) ON DELETE SET NULL,
    event_type VARCHAR(50) NOT NULL,
    details JSONB DEFAULT '{}',
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    ip_address INET,
    user_agent TEXT,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP WITH TIME ZONE,
    resolution TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token batches for bulk operations
CREATE TABLE token_batches (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    batch_id VARCHAR(32) NOT NULL UNIQUE,
    batch_name VARCHAR(255) NOT NULL,
    token_type VARCHAR(20) NOT NULL,
    total_count INTEGER NOT NULL,
    created_count INTEGER DEFAULT 0,
    status VARCHAR(20) DEFAULT 'processing' CHECK (status IN ('processing', 'completed', 'failed', 'cancelled')),
    created_by UUID REFERENCES users(id),
    completed_at TIMESTAMP WITH TIME ZONE,
    failed_at TIMESTAMP WITH TIME ZONE,
    failure_reason TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token incidents (lost/stolen reports)
CREATE TABLE token_incidents (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
    incident_type VARCHAR(20) NOT NULL CHECK (incident_type IN ('lost', 'stolen', 'damaged', 'suspicious_activity')),
    description TEXT NOT NULL,
    last_seen_location JSONB DEFAULT '{}',
    contact_phone VARCHAR(20),
    police_report_number VARCHAR(50),
    reported_by UUID REFERENCES users(id),
    reported_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(20) DEFAULT 'investigating' CHECK (status IN ('investigating', 'resolved', 'closed', 'escalated')),
    resolved_at TIMESTAMP WITH TIME ZONE,
    resolved_by UUID REFERENCES users(id),
    resolution_notes TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Token print jobs for QR codes
CREATE TABLE token_print_jobs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
    print_format VARCHAR(20) DEFAULT 'standard' CHECK (print_format IN ('standard', 'large', 'thermal', 'card')),
    qr_data JSONB NOT NULL,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'processing', 'completed', 'failed', 'cancelled')),
    requested_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP WITH TIME ZONE,
    completed_at TIMESTAMP WITH TIME ZONE,
    failed_at TIMESTAMP WITH TIME ZONE,
    failure_reason TEXT,
    printer_id VARCHAR(100),
    print_count INTEGER DEFAULT 1,
    metadata JSONB DEFAULT '{}',
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Rate limiting
CREATE TABLE rate_limits (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    identifier VARCHAR(255) NOT NULL, -- user:id or ip:address
    route VARCHAR(255) NOT NULL, -- GET /api/users
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit log
CREATE TABLE audit_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    action VARCHAR(100) NOT NULL,
    resource_type VARCHAR(50) NOT NULL,
    resource_id UUID,
    old_values JSONB,
    new_values JSONB,
    ip_address INET,
    user_agent TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Location history for GPS spoofing detection
CREATE TABLE location_history (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    latitude DECIMAL(10,8) NOT NULL,
    longitude DECIMAL(11,8) NOT NULL,
    accuracy DECIMAL(6,2),
    timestamp BIGINT NOT NULL, -- Unix timestamp in milliseconds
    device_info JSONB,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Location analysis results
CREATE TABLE location_analysis (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    latitude DECIMAL(10,8) NOT NULL,
    longitude DECIMAL(11,8) NOT NULL,
    accuracy DECIMAL(6,2),
    timestamp BIGINT NOT NULL,
    risk_level VARCHAR(20) NOT NULL CHECK (risk_level IN ('low', 'medium', 'high')),
    flags JSONB,
    confidence DECIMAL(5,2) NOT NULL,
    is_valid BOOLEAN NOT NULL,
    recommendations JSONB,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: User devices for fingerprinting
CREATE TABLE user_devices (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    fingerprint VARCHAR(128) NOT NULL,
    device_info JSONB,
    ip_address INET,
    first_seen TIMESTAMP WITH TIME ZONE NOT NULL,
    last_seen TIMESTAMP WITH TIME ZONE NOT NULL,
    is_blocked BOOLEAN DEFAULT false,
    blocked_reason TEXT,
    blocked_by UUID REFERENCES users(id),
    blocked_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Suspicious activity log
CREATE TABLE suspicious_activity (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    activity_type VARCHAR(50) NOT NULL,
    details JSONB,
    severity VARCHAR(20) DEFAULT 'low' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    reviewed BOOLEAN DEFAULT false,
    reviewed_by UUID REFERENCES users(id),
    reviewed_at TIMESTAMP WITH TIME ZONE,
    notes TEXT
);

-- GDPR: User consent records
CREATE TABLE user_consents (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    consent_type VARCHAR(100) NOT NULL, -- 'marketing', 'analytics', 'location_tracking', etc.
    consented BOOLEAN NOT NULL DEFAULT false,
    consent_version VARCHAR(20),
    ip_address INET,
    user_agent TEXT,
    consented_at TIMESTAMP WITH TIME ZONE,
    withdrawn_at TIMESTAMP WITH TIME ZONE,
    consent_text TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, consent_type)
);

-- GDPR: Data processing records
CREATE TABLE data_processing_records (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    processing_type VARCHAR(100) NOT NULL, -- 'collection', 'storage', 'processing', 'sharing'
    data_categories TEXT[], -- Array of data categories being processed
    legal_basis VARCHAR(100), -- 'consent', 'contract', 'legitimate_interest', 'legal_obligation'
    purpose TEXT,
    retention_period_days INTEGER,
    data_controllers TEXT[], -- Organizations that control the data
    data_processors TEXT[], -- Organizations that process the data
    third_countries BOOLEAN DEFAULT false,
    safeguards TEXT,
    started_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    ended_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- GDPR: Data subject requests
CREATE TABLE data_subject_requests (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    request_type VARCHAR(50) NOT NULL CHECK (request_type IN ('access', 'rectification', 'erasure', 'restriction', 'portability', 'objection')),
    status VARCHAR(50) DEFAULT 'pending' CHECK (status IN ('pending', 'processing', 'completed', 'rejected')),
    request_details TEXT,
    requested_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP WITH TIME ZONE,
    completed_at TIMESTAMP WITH TIME ZONE,
    rejection_reason TEXT,
    processed_by UUID REFERENCES users(id),
    ip_address INET,
    user_agent TEXT,
    verification_token VARCHAR(100) UNIQUE,
    expires_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- GDPR: Data export logs
CREATE TABLE data_export_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    request_id UUID REFERENCES data_subject_requests(id) ON DELETE SET NULL,
    export_format VARCHAR(20) DEFAULT 'json' CHECK (export_format IN ('json', 'xml', 'csv')),
    data_categories TEXT[],
    file_path VARCHAR(500),
    file_size_bytes INTEGER,
    checksum VARCHAR(128),
    download_token VARCHAR(100) UNIQUE,
    expires_at TIMESTAMP WITH TIME ZONE,
    downloaded_at TIMESTAMP WITH TIME ZONE,
    download_ip INET,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- GDPR: Data deletion logs
CREATE TABLE data_deletion_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    request_id UUID REFERENCES data_subject_requests(id) ON DELETE SET NULL,
    deletion_type VARCHAR(50) NOT NULL CHECK (deletion_type IN ('partial', 'full', 'anonymization')),
    data_categories TEXT[],
    records_deleted INTEGER DEFAULT 0,
    tables_affected TEXT[],
    anonymized_fields TEXT[],
    deletion_reason TEXT,
    performed_by UUID REFERENCES users(id),
    performed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    verification_token VARCHAR(100) UNIQUE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Privacy: Location sharing preferences
CREATE TABLE location_privacy_settings (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    location_sharing_enabled BOOLEAN DEFAULT false,
    sharing_mode VARCHAR(20) DEFAULT 'disabled' CHECK (sharing_mode IN ('disabled', 'anonymous', 'pseudonymous', 'identified')),
    allowed_recipients TEXT[], -- Array of user IDs or 'public', 'friends', 'group_members'
    location_accuracy VARCHAR(20) DEFAULT 'exact' CHECK (location_accuracy IN ('exact', 'approximate', 'area', 'city')),
    retention_period_days INTEGER DEFAULT 30,
    purpose_categories TEXT[], -- Array of purposes: 'navigation', 'crowdsourcing', 'analytics', 'marketing'
    geofencing_enabled BOOLEAN DEFAULT false,
    geofence_zones JSONB, -- GeoJSON polygons defining allowed zones
    time_based_restrictions JSONB, -- Time windows when sharing is allowed
    consent_given_at TIMESTAMP WITH TIME ZONE,
    consent_version VARCHAR(20),
    last_updated TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id)
);

-- Privacy: Location data sharing logs
CREATE TABLE location_sharing_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    recipient_id UUID REFERENCES users(id) ON DELETE CASCADE, -- NULL for public sharing
    recipient_type VARCHAR(20) DEFAULT 'individual' CHECK (recipient_type IN ('individual', 'group', 'public', 'service')),
    location_id UUID REFERENCES trip_locations(id) ON DELETE CASCADE,
    shared_location GEOMETRY(POINT, 4326),
    accuracy_shared DECIMAL(6,2),
    sharing_purpose VARCHAR(50),
    consent_verified BOOLEAN DEFAULT true,
    shared_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP WITH TIME ZONE,
    access_revoked BOOLEAN DEFAULT false,
    revoked_at TIMESTAMP WITH TIME ZONE,
    data_anonymized BOOLEAN DEFAULT false,
    anonymization_method VARCHAR(50),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Privacy: Location data retention policies
CREATE TABLE location_retention_policies (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    policy_name VARCHAR(100) NOT NULL,
    description TEXT,
    data_category VARCHAR(50) NOT NULL, -- 'trip_locations', 'crowdsourced_locations', 'location_history'
    retention_period_days INTEGER NOT NULL,
    anonymization_required BOOLEAN DEFAULT false,
    anonymization_method VARCHAR(50),
    legal_basis VARCHAR(100),
    applicable_regions TEXT[], -- Array of country/region codes
    is_active BOOLEAN DEFAULT true,
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Privacy: Data anonymization logs
CREATE TABLE data_anonymization_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    data_type VARCHAR(50) NOT NULL, -- 'location', 'trip', 'profile'
    original_record_id UUID,
    anonymization_method VARCHAR(50) NOT NULL,
    fields_anonymized TEXT[],
    anonymized_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    retention_expires_at TIMESTAMP WITH TIME ZONE,
    legal_basis VARCHAR(100),
    performed_by UUID REFERENCES users(id),
    reversible BOOLEAN DEFAULT false,
    reversal_key_hash VARCHAR(128), -- For reversible anonymization
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Rate limiting and DDoS protection
CREATE TABLE rate_limits (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    identifier VARCHAR(255) NOT NULL, -- user:id, ip:address, api_key:key
    identifier_type VARCHAR(20) DEFAULT 'ip' CHECK (identifier_type IN ('user', 'ip', 'api_key', 'device')),
    route VARCHAR(255) NOT NULL, -- GET /api/users, POST /api/auth/login
    method VARCHAR(10) NOT NULL, -- GET, POST, PUT, DELETE
    window_start TIMESTAMP WITH TIME ZONE NOT NULL,
    window_end TIMESTAMP WITH TIME ZONE NOT NULL,
    request_count INTEGER DEFAULT 0,
    limit_exceeded BOOLEAN DEFAULT false,
    blocked_until TIMESTAMP WITH TIME ZONE,
    last_request_at TIMESTAMP WITH TIME ZONE,
    user_agent TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(identifier, route, method, window_start)
);

-- Security: DDoS attack detection and mitigation
CREATE TABLE ddos_attacks (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    attack_type VARCHAR(50) NOT NULL, -- 'syn_flood', 'http_flood', 'slowloris', 'botnet'
    severity VARCHAR(20) DEFAULT 'low' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    status VARCHAR(20) DEFAULT 'detected' CHECK (status IN ('detected', 'mitigating', 'mitigated', 'false_positive')),
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    mitigated_at TIMESTAMP WITH TIME ZONE,
    source_ips TEXT[], -- Array of attacking IP addresses
    target_routes TEXT[], -- Array of targeted routes/endpoints
    attack_signature JSONB, -- Attack pattern characteristics
    mitigation_actions JSONB, -- Actions taken to mitigate
    false_positive BOOLEAN DEFAULT false,
    reported_by VARCHAR(50), -- Detection system that identified the attack
    notes TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: IP blocking and whitelisting
CREATE TABLE ip_blocks (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    ip_address INET NOT NULL,
    ip_range CIDR, -- For blocking entire ranges
    block_type VARCHAR(20) DEFAULT 'manual' CHECK (block_type IN ('manual', 'automatic', 'temporary')),
    reason VARCHAR(100) NOT NULL, -- 'ddos_attack', 'brute_force', 'spam', 'abuse'
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    blocked_by UUID REFERENCES users(id),
    blocked_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP WITH TIME ZONE, -- NULL for permanent blocks
    unblocked_at TIMESTAMP WITH TIME ZONE,
    unblocked_by UUID REFERENCES users(id),
    hit_count INTEGER DEFAULT 0, -- Number of times this IP tried to access
    last_hit_at TIMESTAMP WITH TIME ZONE,
    notes TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Rate limiting rules and policies
CREATE TABLE rate_limit_policies (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) NOT NULL,
    description TEXT,
    algorithm VARCHAR(20) DEFAULT 'fixed_window' CHECK (algorithm IN ('fixed_window', 'sliding_window', 'token_bucket', 'leaky_bucket')),
    requests_per_window INTEGER NOT NULL,
    window_seconds INTEGER NOT NULL, -- Size of the time window
    burst_limit INTEGER, -- For token bucket: maximum burst capacity
    refill_rate INTEGER, -- For token bucket: tokens added per second
    applies_to VARCHAR(20) DEFAULT 'ip' CHECK (applies_to IN ('ip', 'user', 'api_key', 'device', 'global')),
    routes TEXT[], -- Array of route patterns this policy applies to
    methods TEXT[], -- Array of HTTP methods this policy applies to
    user_roles TEXT[], -- Array of user roles this policy applies to
    is_active BOOLEAN DEFAULT true,
    priority INTEGER DEFAULT 1, -- Higher priority policies override lower ones
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Request throttling and queuing
CREATE TABLE request_queue (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    identifier VARCHAR(255) NOT NULL,
    route VARCHAR(255) NOT NULL,
    method VARCHAR(10) NOT NULL,
    request_data JSONB, -- Serialized request data
    queued_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP WITH TIME ZONE,
    priority INTEGER DEFAULT 1,
    retry_count INTEGER DEFAULT 0,
    max_retries INTEGER DEFAULT 3,
    status VARCHAR(20) DEFAULT 'queued' CHECK (status IN ('queued', 'processing', 'completed', 'failed', 'expired')),
    error_message TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Security events and monitoring
CREATE TABLE security_events (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    event_type VARCHAR(50) NOT NULL, -- 'rate_limit_exceeded', 'ddos_detected', 'ip_blocked', 'brute_force'
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    source_ip INET,
    user_id UUID REFERENCES users(id),
    route VARCHAR(255),
    method VARCHAR(10),
    user_agent TEXT,
    details JSONB,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP WITH TIME ZONE,
    resolution TEXT,
    alert_sent BOOLEAN DEFAULT false,
    alert_sent_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Input validation rules
CREATE TABLE validation_rules (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) NOT NULL,
    description TEXT,
    field_name VARCHAR(100) NOT NULL,
    rule_type VARCHAR(50) NOT NULL, -- 'regex', 'length', 'range', 'format', 'custom'
    rule_value TEXT NOT NULL, -- JSON for complex rules
    error_message VARCHAR(255),
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    is_active BOOLEAN DEFAULT true,
    applies_to TEXT[], -- Array of routes/controllers this rule applies to
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Input validation logs
CREATE TABLE validation_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    source_ip INET,
    route VARCHAR(255) NOT NULL,
    method VARCHAR(10) NOT NULL,
    field_name VARCHAR(100),
    input_value TEXT,
    validation_rule VARCHAR(100),
    validation_result VARCHAR(20) NOT NULL CHECK (validation_result IN ('passed', 'failed', 'sanitized', 'blocked')),
    error_message TEXT,
    severity VARCHAR(20) DEFAULT 'low' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    user_agent TEXT,
    request_headers JSONB,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: File upload validation
CREATE TABLE file_validation_rules (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(100) NOT NULL,
    description TEXT,
    allowed_mime_types TEXT[], -- Array of allowed MIME types
    max_file_size INTEGER, -- In bytes
    allowed_extensions TEXT[], -- Array of allowed file extensions
    virus_scan_required BOOLEAN DEFAULT false,
    content_validation TEXT, -- Regex or custom validation rules
    quarantine_required BOOLEAN DEFAULT false,
    is_active BOOLEAN DEFAULT true,
    applies_to TEXT[], -- Array of upload endpoints
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: File upload logs
CREATE TABLE file_upload_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    source_ip INET,
    original_filename VARCHAR(255) NOT NULL,
    stored_filename VARCHAR(255),
    file_path VARCHAR(500),
    mime_type VARCHAR(100),
    file_size INTEGER,
    upload_result VARCHAR(20) NOT NULL CHECK (upload_result IN ('success', 'failed', 'quarantined', 'rejected')),
    validation_errors TEXT[],
    virus_scan_result VARCHAR(20) CHECK (virus_scan_result IN ('clean', 'infected', 'unknown', 'pending')),
    checksum VARCHAR(128),
    uploaded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: Content security policy violations
CREATE TABLE csp_violations (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    source_ip INET,
    user_agent TEXT,
    document_uri VARCHAR(500),
    violated_directive VARCHAR(100),
    original_policy VARCHAR(500),
    blocked_uri VARCHAR(500),
    status_code INTEGER,
    violation_details JSONB,
    reported_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: SQL injection attempts
CREATE TABLE sql_injection_attempts (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    source_ip INET,
    route VARCHAR(255),
    method VARCHAR(10),
    query_string TEXT,
    post_data TEXT,
    user_agent TEXT,
    detected_patterns TEXT[],
    severity VARCHAR(20) DEFAULT 'high' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    blocked BOOLEAN DEFAULT true,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Security: XSS attack attempts
CREATE TABLE xss_attempts (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    source_ip INET,
    route VARCHAR(255),
    method VARCHAR(10),
    input_field VARCHAR(100),
    input_value TEXT,
    detected_patterns TEXT[],
    attack_vector VARCHAR(50), -- 'script_tag', 'event_handler', 'javascript_url', etc.
    severity VARCHAR(20) DEFAULT 'high' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    sanitized BOOLEAN DEFAULT false,
    blocked BOOLEAN DEFAULT true,
    detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: API keys for third-party integrations
CREATE TABLE api_keys (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    description TEXT,
    key_hash VARCHAR(128) NOT NULL UNIQUE,
    key_prefix VARCHAR(8) NOT NULL, -- First 8 characters for quick lookup
    user_id UUID REFERENCES users(id),
    permissions TEXT[], -- Array of allowed permissions
    rate_limit INTEGER DEFAULT 1000, -- Requests per hour
    is_active BOOLEAN DEFAULT true,
    expires_at TIMESTAMP WITH TIME ZONE,
    last_used_at TIMESTAMP WITH TIME ZONE,
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: JWT refresh tokens
CREATE TABLE refresh_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    device_fingerprint VARCHAR(128),
    ip_address INET,
    user_agent TEXT,
    is_valid BOOLEAN DEFAULT true,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    last_used_at TIMESTAMP WITH TIME ZONE,
    revoked_at TIMESTAMP WITH TIME ZONE,
    revoked_reason TEXT
);

-- Authentication: User sessions
CREATE TABLE user_sessions (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    session_token VARCHAR(128) NOT NULL UNIQUE,
    device_info JSONB,
    ip_address INET,
    user_agent TEXT,
    location_data JSONB, -- Geographic location if available
    is_active BOOLEAN DEFAULT true,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    last_activity TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    terminated_at TIMESTAMP WITH TIME ZONE,
    termination_reason TEXT
);

-- Authentication: OAuth2 applications
CREATE TABLE oauth_applications (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    description TEXT,
    client_id VARCHAR(64) NOT NULL UNIQUE,
    client_secret_hash VARCHAR(128) NOT NULL,
    redirect_uris TEXT[], -- Array of allowed redirect URIs
    scopes TEXT[], -- Array of available scopes
    grant_types TEXT[], -- Array of supported grant types
    user_id UUID REFERENCES users(id), -- Owner of the application
    is_confidential BOOLEAN DEFAULT true, -- Public vs confidential client
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: OAuth2 authorization codes
CREATE TABLE oauth_authorization_codes (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    code VARCHAR(128) NOT NULL UNIQUE,
    client_id VARCHAR(64) NOT NULL,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    redirect_uri VARCHAR(500),
    scopes TEXT[],
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    used BOOLEAN DEFAULT false,
    used_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: OAuth2 access tokens
CREATE TABLE oauth_access_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    refresh_token_hash VARCHAR(128),
    client_id VARCHAR(64) NOT NULL,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    scopes TEXT[],
    token_type VARCHAR(20) DEFAULT 'Bearer',
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    revoked BOOLEAN DEFAULT false,
    revoked_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Multi-factor authentication
CREATE TABLE mfa_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    mfa_type VARCHAR(20) NOT NULL CHECK (mfa_type IN ('totp', 'sms', 'email', 'push')),
    secret_key VARCHAR(255), -- For TOTP
    backup_codes TEXT[], -- Array of backup codes
    phone_number VARCHAR(20), -- For SMS
    email_address VARCHAR(255), -- For email
    device_token VARCHAR(255), -- For push notifications
    is_active BOOLEAN DEFAULT true,
    verified BOOLEAN DEFAULT false,
    verified_at TIMESTAMP WITH TIME ZONE,
    last_used_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, mfa_type)
);

-- Authentication: MFA verification attempts
CREATE TABLE mfa_attempts (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    mfa_type VARCHAR(20) NOT NULL,
    code VARCHAR(10),
    ip_address INET,
    user_agent TEXT,
    success BOOLEAN DEFAULT false,
    failure_reason TEXT,
    attempted_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Login attempts and brute force protection
CREATE TABLE login_attempts (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    identifier VARCHAR(255) NOT NULL, -- Email or username
    ip_address INET NOT NULL,
    user_agent TEXT,
    success BOOLEAN DEFAULT false,
    failure_reason TEXT,
    device_fingerprint VARCHAR(128),
    location_data JSONB,
    attempted_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Account lockouts
CREATE TABLE account_lockouts (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE CASCADE,
    identifier VARCHAR(255), -- Email/username if user_id is null
    lockout_reason VARCHAR(100) NOT NULL,
    failed_attempts INTEGER DEFAULT 0,
    lockout_duration_minutes INTEGER NOT NULL,
    locked_until TIMESTAMP WITH TIME ZONE NOT NULL,
    ip_address INET,
    user_agent TEXT,
    is_active BOOLEAN DEFAULT true,
    unlocked_at TIMESTAMP WITH TIME ZONE,
    unlocked_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Password reset tokens
CREATE TABLE password_reset_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    used BOOLEAN DEFAULT false,
    used_at TIMESTAMP WITH TIME ZONE,
    ip_address INET,
    user_agent TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Email verification tokens
CREATE TABLE email_verification_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    email_address VARCHAR(255) NOT NULL,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    verified BOOLEAN DEFAULT false,
    verified_at TIMESTAMP WITH TIME ZONE,
    verification_attempts INTEGER DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Authentication: Device trust and remember me tokens
CREATE TABLE trusted_devices (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    device_fingerprint VARCHAR(128) NOT NULL,
    device_name VARCHAR(255),
    device_info JSONB,
    ip_address INET,
    location_data JSONB,
    is_trusted BOOLEAN DEFAULT false,
    trust_expires_at TIMESTAMP WITH TIME ZONE,
    last_login_at TIMESTAMP WITH TIME ZONE,
    login_count INTEGER DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, device_fingerprint)
);

-- Authentication: Remember me tokens
CREATE TABLE remember_me_tokens (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    device_fingerprint VARCHAR(128),
    ip_address INET,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    last_used_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: Comprehensive audit logging
CREATE TABLE audit_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    event_type VARCHAR(100) NOT NULL,
    event_category VARCHAR(50) NOT NULL, -- 'security', 'user_action', 'system', 'data_access', 'admin'
    severity VARCHAR(20) DEFAULT 'info' CHECK (severity IN ('debug', 'info', 'warning', 'error', 'critical')),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    session_id UUID,
    ip_address INET,
    user_agent TEXT,
    location_data JSONB, -- Geographic location if available
    device_fingerprint VARCHAR(128),
    resource_type VARCHAR(50), -- 'user', 'trip', 'payment', 'group', 'role', etc.
    resource_id UUID,
    action VARCHAR(50) NOT NULL, -- 'create', 'read', 'update', 'delete', 'login', 'logout', etc.
    old_values JSONB,
    new_values JSONB,
    metadata JSONB, -- Additional context-specific data
    api_endpoint VARCHAR(255),
    http_method VARCHAR(10),
    response_status INTEGER,
    processing_time_ms INTEGER,
    error_message TEXT,
    compliance_flags TEXT[], -- GDPR, CCPA, SOX, etc.
    retention_period_days INTEGER DEFAULT 2555, -- 7 years default
    is_compliance_event BOOLEAN DEFAULT false,
    requires_review BOOLEAN DEFAULT false,
    reviewed_by UUID REFERENCES users(id),
    reviewed_at TIMESTAMP WITH TIME ZONE,
    review_notes TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP WITH TIME ZONE
);

-- Audit: Data access logs for GDPR compliance
CREATE TABLE data_access_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    accessor_id UUID REFERENCES users(id), -- Who accessed the data
    accessor_role VARCHAR(50), -- Role of the person accessing data
    data_subject_id UUID NOT NULL, -- Whose data was accessed
    data_category VARCHAR(50) NOT NULL, -- 'personal', 'financial', 'location', 'trip_history'
    access_type VARCHAR(20) NOT NULL CHECK (access_type IN ('read', 'export', 'delete', 'modify')),
    access_reason VARCHAR(100), -- 'user_request', 'legal', 'support', 'admin', 'system'
    legal_basis VARCHAR(100), -- GDPR legal basis for access
    ip_address INET,
    user_agent TEXT,
    location_data JSONB,
    records_accessed INTEGER DEFAULT 1,
    fields_accessed TEXT[], -- Array of field names accessed
    access_duration_seconds INTEGER,
    was_consented BOOLEAN DEFAULT false,
    consent_reference VARCHAR(100),
    compliance_officer_notified BOOLEAN DEFAULT false,
    incident_reported BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: Security incident logs
CREATE TABLE security_incidents (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    incident_type VARCHAR(50) NOT NULL, -- 'brute_force', 'suspicious_login', 'data_breach', 'unauthorized_access'
    severity VARCHAR(20) DEFAULT 'medium' CHECK (severity IN ('low', 'medium', 'high', 'critical')),
    status VARCHAR(20) DEFAULT 'detected' CHECK (status IN ('detected', 'investigating', 'resolved', 'false_positive')),
    title VARCHAR(255) NOT NULL,
    description TEXT,
    affected_users INTEGER DEFAULT 0,
    affected_records INTEGER DEFAULT 0,
    detection_method VARCHAR(50), -- 'automated', 'manual', 'user_report'
    primary_actor_id UUID REFERENCES users(id), -- If user-related
    ip_addresses TEXT[], -- Involved IP addresses
    user_agents TEXT[], -- Involved user agents
    indicators_of_compromise JSONB, -- Technical indicators
    mitigation_actions JSONB, -- Actions taken to mitigate
    reported_to_authorities BOOLEAN DEFAULT false,
    authority_reference VARCHAR(100),
    data_breach_declaration BOOLEAN DEFAULT false,
    breach_notification_sent BOOLEAN DEFAULT false,
    breach_notification_date TIMESTAMP WITH TIME ZONE,
    assigned_investigator UUID REFERENCES users(id),
    investigation_started TIMESTAMP WITH TIME ZONE,
    investigation_completed TIMESTAMP WITH TIME ZONE,
    investigation_findings TEXT,
    lessons_learned TEXT,
    preventive_measures TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: Compliance audit trails
CREATE TABLE compliance_audits (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    audit_type VARCHAR(50) NOT NULL, -- 'gdpr', 'ccpa', 'sox', 'pci_dss', 'hipaa'
    audit_period_start TIMESTAMP WITH TIME ZONE NOT NULL,
    audit_period_end TIMESTAMP WITH TIME ZONE NOT NULL,
    auditor_name VARCHAR(255),
    auditor_organization VARCHAR(255),
    audit_scope TEXT,
    audit_objectives TEXT,
    audit_methodology TEXT,
    findings JSONB,
    recommendations JSONB,
    compliance_status VARCHAR(20) DEFAULT 'pending' CHECK (compliance_status IN ('pending', 'in_progress', 'passed', 'failed', 'remediated')),
    remediation_plan TEXT,
    remediation_deadline TIMESTAMP WITH TIME ZONE,
    remediation_completed TIMESTAMP WITH TIME ZONE,
    next_audit_date TIMESTAMP WITH TIME ZONE,
    audit_report_url VARCHAR(500),
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: Data retention policies
CREATE TABLE data_retention_policies (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    data_category VARCHAR(50) NOT NULL,
    retention_period_days INTEGER NOT NULL,
    retention_reason VARCHAR(100),
    legal_basis VARCHAR(100),
    applicable_regulations TEXT[],
    auto_delete BOOLEAN DEFAULT true,
    deletion_method VARCHAR(20) DEFAULT 'anonymize' CHECK (deletion_method IN ('delete', 'anonymize', 'archive')),
    notification_days_before INTEGER DEFAULT 30,
    override_allowed BOOLEAN DEFAULT false,
    created_by UUID REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: Audit log retention tracking
CREATE TABLE audit_retention_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    retention_policy_id UUID REFERENCES data_retention_policies(id),
    records_deleted INTEGER DEFAULT 0,
    records_anonymized INTEGER DEFAULT 0,
    records_archived INTEGER DEFAULT 0,
    data_category VARCHAR(50),
    retention_period_applied INTEGER,
    deletion_method_used VARCHAR(20),
    executed_by UUID REFERENCES users(id),
    execution_reason TEXT,
    verification_hash VARCHAR(128), -- Hash of deleted record IDs for verification
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: User consent audit trail
CREATE TABLE consent_audit_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    consent_type VARCHAR(100) NOT NULL,
    action VARCHAR(20) NOT NULL CHECK (action IN ('granted', 'withdrawn', 'updated', 'expired')),
    previous_consent BOOLEAN,
    new_consent BOOLEAN,
    consent_version VARCHAR(20),
    ip_address INET,
    user_agent TEXT,
    location_data JSONB,
    consent_text_hash VARCHAR(128), -- Hash of the consent text shown
    legal_basis VARCHAR(100),
    processing_purposes TEXT[],
    third_parties_involved TEXT[],
    retention_period_days INTEGER,
    withdrawal_allowed BOOLEAN DEFAULT true,
    withdrawal_deadline TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: System configuration changes
CREATE TABLE config_change_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    config_key VARCHAR(255) NOT NULL,
    config_section VARCHAR(100),
    old_value TEXT,
    new_value TEXT,
    change_reason TEXT,
    changed_by UUID REFERENCES users(id),
    ip_address INET,
    user_agent TEXT,
    requires_restart BOOLEAN DEFAULT false,
    security_impact VARCHAR(20) CHECK (security_impact IN ('none', 'low', 'medium', 'high', 'critical')),
    compliance_impact TEXT,
    rollback_instructions TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: API usage analytics
CREATE TABLE api_usage_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    api_key_id UUID REFERENCES api_keys(id),
    user_id UUID REFERENCES users(id),
    endpoint VARCHAR(255) NOT NULL,
    method VARCHAR(10) NOT NULL,
    response_status INTEGER,
    response_size_bytes INTEGER,
    processing_time_ms INTEGER,
    ip_address INET,
    user_agent TEXT,
    location_data JSONB,
    rate_limit_hit BOOLEAN DEFAULT false,
    cached_response BOOLEAN DEFAULT false,
    api_version VARCHAR(10),
    client_version VARCHAR(20),
    device_type VARCHAR(20),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Audit: File access logs
CREATE TABLE file_access_logs (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(id),
    file_id UUID, -- Reference to file storage system
    file_path VARCHAR(500),
    file_name VARCHAR(255),
    file_size_bytes INTEGER,
    mime_type VARCHAR(100),
    access_type VARCHAR(20) NOT NULL CHECK (access_type IN ('upload', 'download', 'view', 'delete', 'share')),
    ip_address INET,
    user_agent TEXT,
    location_data JSONB,
    download_completed BOOLEAN DEFAULT false,
    bytes_transferred INTEGER,
    access_duration_seconds INTEGER,
    security_scan_result VARCHAR(20) CHECK (security_scan_result IN ('clean', 'infected', 'unknown', 'pending')),
    encryption_used BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Indexes for performance
CREATE INDEX idx_users_email ON users(email);
CREATE INDEX idx_users_active ON users(is_active);
CREATE INDEX idx_groups_owner ON groups(owner_id);
CREATE INDEX idx_group_members_group_user ON group_members(group_id, user_id);
CREATE INDEX idx_group_members_user ON group_members(user_id);
CREATE INDEX idx_group_members_role ON group_members(role);
CREATE INDEX idx_group_members_active ON group_members(is_active);
CREATE INDEX idx_group_members_invited_by ON group_members(invited_by);
CREATE INDEX idx_group_members_removed_by ON group_members(removed_by);
CREATE INDEX idx_group_invitations_group ON group_invitations(group_id);
CREATE INDEX idx_group_invitations_invitee ON group_invitations(invitee_email);
CREATE INDEX idx_group_invitations_invited_by ON group_invitations(invited_by);
CREATE INDEX idx_group_invitations_token ON group_invitations(invitation_token);
CREATE INDEX idx_group_invitations_status ON group_invitations(status);
CREATE INDEX idx_group_invitations_expires ON group_invitations(expires_at);
CREATE INDEX idx_balances_user ON balances(user_id);
CREATE INDEX idx_balances_group ON balances(group_id);
CREATE INDEX idx_routes_provider ON routes(provider_id);
CREATE INDEX idx_trips_user ON trips(user_id);
CREATE INDEX idx_trips_status ON trips(status);
CREATE INDEX idx_trips_start_time ON trips(start_time);
CREATE INDEX idx_trip_locations_trip ON trip_locations(trip_id);
CREATE INDEX idx_trip_locations_recorded_at ON trip_locations(recorded_at);
CREATE INDEX idx_transactions_user ON transactions(user_id);
CREATE INDEX idx_transactions_status ON transactions(status);
CREATE INDEX idx_transactions_ip_address ON transactions(ip_address);
CREATE INDEX idx_transactions_device_fingerprint ON transactions(device_fingerprint);
CREATE INDEX idx_fraud_analysis_results_transaction ON fraud_analysis_results(transaction_id);
CREATE INDEX idx_fraud_analysis_results_user ON fraud_analysis_results(user_id);
CREATE INDEX idx_fraud_analysis_results_group ON fraud_analysis_results(group_id);
CREATE INDEX idx_fraud_analysis_results_risk_score ON fraud_analysis_results(risk_score);
CREATE INDEX idx_fraud_analysis_results_risk_level ON fraud_analysis_results(risk_level);
CREATE INDEX idx_fraud_analysis_results_requires_review ON fraud_analysis_results(requires_review);
CREATE INDEX idx_fraud_analysis_results_should_block ON fraud_analysis_results(should_block);
CREATE INDEX idx_fraud_analysis_results_reviewed_by ON fraud_analysis_results(reviewed_by);
CREATE INDEX idx_fraud_analysis_results_created_at ON fraud_analysis_results(created_at);
CREATE INDEX idx_device_sharing_analysis_user ON device_sharing_analysis(user_id);
CREATE INDEX idx_device_sharing_analysis_fingerprint ON device_sharing_analysis(device_fingerprint);
CREATE INDEX idx_device_sharing_analysis_risk_score ON device_sharing_analysis(risk_score);
CREATE INDEX idx_device_sharing_analysis_risk_level ON device_sharing_analysis(risk_level);
CREATE INDEX idx_device_sharing_analysis_shared_account ON device_sharing_analysis(is_shared_account);
CREATE INDEX idx_device_sharing_analysis_confidence ON device_sharing_analysis(confidence);
CREATE INDEX idx_device_sharing_analysis_reviewed_by ON device_sharing_analysis(reviewed_by);
CREATE INDEX idx_device_sharing_analysis_created_at ON device_sharing_analysis(created_at);
CREATE INDEX idx_qr_codes_user ON qr_codes(user_id);
CREATE INDEX idx_qr_codes_trip ON qr_codes(trip_id);
CREATE INDEX idx_qr_codes_token_hash ON qr_codes(token_hash);
CREATE INDEX idx_qr_codes_expires ON qr_codes(expires_at);
CREATE INDEX idx_qr_codes_used ON qr_codes(is_used);
CREATE INDEX idx_qr_codes_revoked ON qr_codes(is_revoked);
CREATE INDEX idx_qr_codes_type ON qr_codes(qr_type);
CREATE INDEX idx_qr_codes_version ON qr_codes(version);
CREATE INDEX idx_qr_codes_seq_num ON qr_codes(seq_num);
CREATE INDEX idx_qr_codes_ip_address ON qr_codes(ip_address);
CREATE INDEX idx_qr_codes_device_fingerprint ON qr_codes(device_fingerprint);
CREATE INDEX idx_qr_codes_created_at ON qr_codes(created_at);
CREATE INDEX idx_qr_code_scans_qr_code ON qr_code_scans(qr_code_id);
CREATE INDEX idx_qr_code_scans_user ON qr_code_scans(user_id);
CREATE INDEX idx_qr_code_scans_ip ON qr_code_scans(ip_address);
CREATE INDEX idx_qr_code_scans_result ON qr_code_scans(scan_result);
CREATE INDEX idx_qr_code_scans_risk_score ON qr_code_scans(risk_score);
CREATE INDEX idx_qr_code_scans_scanned_at ON qr_code_scans(scanned_at);
CREATE INDEX idx_qr_code_security_events_qr_code ON qr_code_security_events(qr_code_id);
CREATE INDEX idx_qr_code_security_events_type ON qr_code_security_events(event_type);
CREATE INDEX idx_qr_code_security_events_severity ON qr_code_security_events(severity);
CREATE INDEX idx_qr_code_security_events_detected ON qr_code_security_events(detected_at);

-- Support system indexes
CREATE INDEX idx_support_categories_active ON support_categories(is_active);
CREATE INDEX idx_support_categories_priority ON support_categories(priority);
CREATE INDEX idx_support_tickets_user ON support_tickets(user_id);
CREATE INDEX idx_support_tickets_status ON support_tickets(status);
CREATE INDEX idx_support_tickets_priority ON support_tickets(priority);
CREATE INDEX idx_support_tickets_assigned_to ON support_tickets(assigned_to);
CREATE INDEX idx_support_tickets_category ON support_tickets(category_id);
CREATE INDEX idx_support_tickets_created_at ON support_tickets(created_at);
CREATE INDEX idx_support_tickets_sla_deadline ON support_tickets(sla_deadline);
CREATE INDEX idx_support_tickets_tags ON support_tickets USING GIN (tags);
CREATE INDEX idx_support_ticket_messages_ticket ON support_ticket_messages(ticket_id);
CREATE INDEX idx_support_ticket_messages_user ON support_ticket_messages(user_id);
CREATE INDEX idx_support_ticket_messages_created_at ON support_ticket_messages(created_at);
CREATE INDEX idx_support_agent_capacity_agent ON support_agent_capacity(agent_id);
CREATE INDEX idx_support_agent_capacity_available ON support_agent_capacity(is_available);
CREATE INDEX idx_support_assignment_rules_active ON support_assignment_rules(is_active);
CREATE INDEX idx_support_assignment_rules_priority ON support_assignment_rules(priority);
CREATE INDEX idx_support_ticket_assignments_ticket ON support_ticket_assignments(ticket_id);
CREATE INDEX idx_support_ticket_assignments_agent ON support_ticket_assignments(assigned_to);
CREATE INDEX idx_support_ticket_assignments_assigned_at ON support_ticket_assignments(assigned_at);
CREATE INDEX idx_support_ticket_attachments_ticket ON support_ticket_attachments(ticket_id);
CREATE INDEX idx_support_ticket_attachments_message ON support_ticket_attachments(message_id);
CREATE INDEX idx_support_canned_responses_category ON support_canned_responses(category_id);
CREATE INDEX idx_support_canned_responses_active ON support_canned_responses(is_active);
CREATE INDEX idx_support_canned_responses_tags ON support_canned_responses USING GIN (tags);
CREATE INDEX idx_support_kb_articles_category ON support_kb_articles(category_id);
CREATE INDEX idx_support_kb_articles_published ON support_kb_articles(is_published);
CREATE INDEX idx_support_kb_articles_tags ON support_kb_articles USING GIN (tags);
CREATE INDEX idx_crowdsourced_locations_route ON crowdsourced_locations(route_id);
CREATE INDEX idx_crowdsourced_locations_expires ON crowdsourced_locations(expires_at);
CREATE INDEX idx_rate_limits_identifier ON rate_limits(identifier);
CREATE INDEX idx_rate_limits_route ON rate_limits(route);
CREATE INDEX idx_rate_limits_created_at ON rate_limits(created_at);
CREATE INDEX idx_audit_log_user ON audit_log(user_id);
CREATE INDEX idx_audit_log_created_at ON audit_log(created_at);

-- Security indexes
CREATE INDEX idx_location_history_user ON location_history(user_id);
CREATE INDEX idx_location_history_timestamp ON location_history(timestamp);
CREATE INDEX idx_location_analysis_user ON location_analysis(user_id);
CREATE INDEX idx_location_analysis_risk ON location_analysis(risk_level);
CREATE INDEX idx_location_analysis_timestamp ON location_analysis(timestamp);
CREATE INDEX idx_user_devices_user ON user_devices(user_id);
CREATE INDEX idx_user_devices_fingerprint ON user_devices(fingerprint);
CREATE INDEX idx_user_devices_blocked ON user_devices(is_blocked);
CREATE INDEX idx_suspicious_activity_user ON suspicious_activity(user_id);
CREATE INDEX idx_suspicious_activity_type ON suspicious_activity(activity_type);
CREATE INDEX idx_suspicious_activity_severity ON suspicious_activity(severity);
CREATE INDEX idx_suspicious_activity_detected ON suspicious_activity(detected_at);

-- GDPR indexes
CREATE INDEX idx_user_consents_user ON user_consents(user_id);
CREATE INDEX idx_user_consents_type ON user_consents(consent_type);
CREATE INDEX idx_user_consents_consented ON user_consents(consented);
CREATE INDEX idx_data_processing_records_user ON data_processing_records(user_id);
CREATE INDEX idx_data_processing_records_type ON data_processing_records(processing_type);
CREATE INDEX idx_data_subject_requests_user ON data_subject_requests(user_id);
CREATE INDEX idx_data_subject_requests_type ON data_subject_requests(request_type);
CREATE INDEX idx_data_subject_requests_status ON data_subject_requests(status);
CREATE INDEX idx_data_subject_requests_token ON data_subject_requests(verification_token);
CREATE INDEX idx_data_export_logs_user ON data_export_logs(user_id);
CREATE INDEX idx_data_export_logs_token ON data_export_logs(download_token);
CREATE INDEX idx_data_deletion_logs_user ON data_deletion_logs(user_id);
CREATE INDEX idx_data_deletion_logs_token ON data_deletion_logs(verification_token);

-- Privacy indexes
CREATE INDEX idx_location_privacy_settings_user ON location_privacy_settings(user_id);
CREATE INDEX idx_location_privacy_settings_enabled ON location_privacy_settings(location_sharing_enabled);
CREATE INDEX idx_location_sharing_logs_user ON location_sharing_logs(user_id);
CREATE INDEX idx_location_sharing_logs_recipient ON location_sharing_logs(recipient_id);
CREATE INDEX idx_location_sharing_logs_shared_at ON location_sharing_logs(shared_at);
CREATE INDEX idx_location_sharing_logs_expires ON location_sharing_logs(expires_at);
CREATE INDEX idx_location_retention_policies_active ON location_retention_policies(is_active);
CREATE INDEX idx_location_retention_policies_category ON location_retention_policies(data_category);
CREATE INDEX idx_data_anonymization_logs_user ON data_anonymization_logs(user_id);
CREATE INDEX idx_data_anonymization_logs_type ON data_anonymization_logs(data_type);
CREATE INDEX idx_data_anonymization_logs_expires ON data_anonymization_logs(retention_expires_at);

-- Rate limiting and DDoS indexes
CREATE INDEX idx_rate_limits_identifier ON rate_limits(identifier);
CREATE INDEX idx_rate_limits_identifier_type ON rate_limits(identifier_type);
CREATE INDEX idx_rate_limits_route ON rate_limits(route);
CREATE INDEX idx_rate_limits_method ON rate_limits(method);
CREATE INDEX idx_rate_limits_window_start ON rate_limits(window_start);
CREATE INDEX idx_rate_limits_window_end ON rate_limits(window_end);
CREATE INDEX idx_rate_limits_limit_exceeded ON rate_limits(limit_exceeded);
CREATE INDEX idx_rate_limits_blocked_until ON rate_limits(blocked_until);
CREATE INDEX idx_ddos_attacks_type ON ddos_attacks(attack_type);
CREATE INDEX idx_ddos_attacks_severity ON ddos_attacks(severity);
CREATE INDEX idx_ddos_attacks_status ON ddos_attacks(status);
CREATE INDEX idx_ddos_attacks_detected ON ddos_attacks(detected_at);
CREATE INDEX idx_ip_blocks_ip_address ON ip_blocks(ip_address);
CREATE INDEX idx_ip_blocks_ip_range ON ip_blocks(ip_range);
CREATE INDEX idx_ip_blocks_block_type ON ip_blocks(block_type);
CREATE INDEX idx_ip_blocks_expires ON ip_blocks(expires_at);
CREATE INDEX idx_rate_limit_policies_active ON rate_limit_policies(is_active);
CREATE INDEX idx_rate_limit_policies_priority ON rate_limit_policies(priority);
CREATE INDEX idx_rate_limit_policies_applies_to ON rate_limit_policies(applies_to);
CREATE INDEX idx_request_queue_identifier ON request_queue(identifier);
CREATE INDEX idx_request_queue_status ON request_queue(status);
CREATE INDEX idx_request_queue_queued_at ON request_queue(queued_at);
CREATE INDEX idx_request_queue_priority ON request_queue(priority);
CREATE INDEX idx_security_events_type ON security_events(event_type);
CREATE INDEX idx_security_events_severity ON security_events(severity);
CREATE INDEX idx_security_events_detected ON security_events(detected_at);
CREATE INDEX idx_security_events_source_ip ON security_events(source_ip);

-- Input validation and sanitization indexes
CREATE INDEX idx_validation_rules_active ON validation_rules(is_active);
CREATE INDEX idx_validation_rules_field ON validation_rules(field_name);
CREATE INDEX idx_validation_rules_type ON validation_rules(rule_type);
CREATE INDEX idx_validation_logs_user ON validation_logs(user_id);
CREATE INDEX idx_validation_logs_route ON validation_logs(route);
CREATE INDEX idx_validation_logs_result ON validation_logs(validation_result);
CREATE INDEX idx_validation_logs_detected ON validation_logs(detected_at);
CREATE INDEX idx_file_validation_rules_active ON file_validation_rules(is_active);
CREATE INDEX idx_file_upload_logs_user ON file_upload_logs(user_id);
CREATE INDEX idx_file_upload_logs_result ON file_upload_logs(upload_result);
CREATE INDEX idx_file_upload_logs_uploaded ON file_upload_logs(uploaded_at);
CREATE INDEX idx_csp_violations_user ON csp_violations(user_id);
CREATE INDEX idx_csp_violations_directive ON csp_violations(violated_directive);
CREATE INDEX idx_csp_violations_reported ON csp_violations(reported_at);
CREATE INDEX idx_sql_injection_attempts_user ON sql_injection_attempts(user_id);
CREATE INDEX idx_sql_injection_attempts_ip ON sql_injection_attempts(source_ip);
CREATE INDEX idx_sql_injection_attempts_detected ON sql_injection_attempts(detected_at);
CREATE INDEX idx_xss_attempts_user ON xss_attempts(user_id);
CREATE INDEX idx_xss_attempts_ip ON xss_attempts(source_ip);
CREATE INDEX idx_xss_attempts_field ON xss_attempts(input_field);
CREATE INDEX idx_xss_attempts_detected ON xss_attempts(detected_at);

-- Authentication indexes
CREATE INDEX idx_api_keys_key_hash ON api_keys(key_hash);
CREATE INDEX idx_api_keys_key_prefix ON api_keys(key_prefix);
CREATE INDEX idx_api_keys_user ON api_keys(user_id);
CREATE INDEX idx_api_keys_active ON api_keys(is_active);
CREATE INDEX idx_api_keys_expires ON api_keys(expires_at);
CREATE INDEX idx_refresh_tokens_token_hash ON refresh_tokens(token_hash);
CREATE INDEX idx_refresh_tokens_user ON refresh_tokens(user_id);
CREATE INDEX idx_refresh_tokens_valid ON refresh_tokens(is_valid);
CREATE INDEX idx_refresh_tokens_expires ON refresh_tokens(expires_at);
CREATE INDEX idx_user_sessions_token ON user_sessions(session_token);
CREATE INDEX idx_user_sessions_user ON user_sessions(user_id);
CREATE INDEX idx_user_sessions_active ON user_sessions(is_active);
CREATE INDEX idx_user_sessions_expires ON user_sessions(expires_at);
CREATE INDEX idx_oauth_applications_client_id ON oauth_applications(client_id);
CREATE INDEX idx_oauth_applications_user ON oauth_applications(user_id);
CREATE INDEX idx_oauth_applications_active ON oauth_applications(is_active);
CREATE INDEX idx_oauth_authorization_codes_code ON oauth_authorization_codes(code);
CREATE INDEX idx_oauth_authorization_codes_client ON oauth_authorization_codes(client_id);
CREATE INDEX idx_oauth_authorization_codes_user ON oauth_authorization_codes(user_id);
CREATE INDEX idx_oauth_authorization_codes_expires ON oauth_authorization_codes(expires_at);
CREATE INDEX idx_oauth_access_tokens_token_hash ON oauth_access_tokens(token_hash);
CREATE INDEX idx_oauth_access_tokens_client ON oauth_access_tokens(client_id);
CREATE INDEX idx_oauth_access_tokens_user ON oauth_access_tokens(user_id);
CREATE INDEX idx_oauth_access_tokens_expires ON oauth_access_tokens(expires_at);
CREATE INDEX idx_oauth_access_tokens_revoked ON oauth_access_tokens(revoked);
CREATE INDEX idx_mfa_tokens_user ON mfa_tokens(user_id);
CREATE INDEX idx_mfa_tokens_type ON mfa_tokens(mfa_type);
CREATE INDEX idx_mfa_tokens_active ON mfa_tokens(is_active);
CREATE INDEX idx_mfa_attempts_user ON mfa_attempts(user_id);
CREATE INDEX idx_mfa_attempts_attempted ON mfa_attempts(attempted_at);
CREATE INDEX idx_login_attempts_identifier ON login_attempts(identifier);
CREATE INDEX idx_login_attempts_ip ON login_attempts(ip_address);
CREATE INDEX idx_login_attempts_success ON login_attempts(success);
CREATE INDEX idx_login_attempts_attempted ON login_attempts(attempted_at);
CREATE INDEX idx_account_lockouts_user ON account_lockouts(user_id);
CREATE INDEX idx_account_lockouts_identifier ON account_lockouts(identifier);
CREATE INDEX idx_account_lockouts_active ON account_lockouts(is_active);
CREATE INDEX idx_account_lockouts_locked_until ON account_lockouts(locked_until);
CREATE INDEX idx_password_reset_tokens_token_hash ON password_reset_tokens(token_hash);
CREATE INDEX idx_password_reset_tokens_user ON password_reset_tokens(user_id);
CREATE INDEX idx_password_reset_tokens_expires ON password_reset_tokens(expires_at);
CREATE INDEX idx_email_verification_tokens_token_hash ON email_verification_tokens(token_hash);
CREATE INDEX idx_email_verification_tokens_user ON email_verification_tokens(user_id);
CREATE INDEX idx_email_verification_tokens_expires ON email_verification_tokens(expires_at);
CREATE INDEX idx_trusted_devices_user ON trusted_devices(user_id);
CREATE INDEX idx_trusted_devices_fingerprint ON trusted_devices(device_fingerprint);
CREATE INDEX idx_trusted_devices_trusted ON trusted_devices(is_trusted);
CREATE INDEX idx_trusted_devices_expires ON trusted_devices(trust_expires_at);
CREATE INDEX idx_remember_me_tokens_token_hash ON remember_me_tokens(token_hash);
CREATE INDEX idx_remember_me_tokens_user ON remember_me_tokens(user_id);
CREATE INDEX idx_remember_me_tokens_expires ON remember_me_tokens(expires_at);

-- Audit logging indexes
CREATE INDEX idx_audit_logs_event_type ON audit_logs(event_type);
CREATE INDEX idx_audit_logs_event_category ON audit_logs(event_category);
CREATE INDEX idx_audit_logs_severity ON audit_logs(severity);
CREATE INDEX idx_audit_logs_user ON audit_logs(user_id);
CREATE INDEX idx_audit_logs_session ON audit_logs(session_id);
CREATE INDEX idx_audit_logs_resource_type ON audit_logs(resource_type);
CREATE INDEX idx_audit_logs_resource_id ON audit_logs(resource_id);
CREATE INDEX idx_audit_logs_action ON audit_logs(action);
CREATE INDEX idx_audit_logs_created_at ON audit_logs(created_at);
CREATE INDEX idx_audit_logs_expires_at ON audit_logs(expires_at);
CREATE INDEX idx_audit_logs_api_endpoint ON audit_logs(api_endpoint);
CREATE INDEX idx_audit_logs_http_method ON audit_logs(http_method);
CREATE INDEX idx_audit_logs_response_status ON audit_logs(response_status);
CREATE INDEX idx_audit_logs_requires_review ON audit_logs(requires_review);
CREATE INDEX idx_audit_logs_reviewed_by ON audit_logs(reviewed_by);
CREATE INDEX idx_audit_logs_compliance_flags ON audit_logs USING GIN (compliance_flags);
CREATE INDEX idx_data_access_logs_user ON data_access_logs(user_id);
CREATE INDEX idx_data_access_logs_accessor ON data_access_logs(accessor_id);
CREATE INDEX idx_data_access_logs_subject ON data_access_logs(data_subject_id);
CREATE INDEX idx_data_access_logs_category ON data_access_logs(data_category);
CREATE INDEX idx_data_access_logs_type ON data_access_logs(access_type);
CREATE INDEX idx_data_access_logs_created_at ON data_access_logs(created_at);
CREATE INDEX idx_security_incidents_type ON security_incidents(incident_type);
CREATE INDEX idx_security_incidents_severity ON security_incidents(severity);
CREATE INDEX idx_security_incidents_status ON security_incidents(status);
CREATE INDEX idx_security_incidents_actor ON security_incidents(primary_actor_id);
CREATE INDEX idx_security_incidents_created_at ON security_incidents(created_at);
CREATE INDEX idx_security_incidents_investigator ON security_incidents(assigned_investigator);
CREATE INDEX idx_compliance_audits_type ON compliance_audits(audit_type);
CREATE INDEX idx_compliance_audits_status ON compliance_audits(compliance_status);
CREATE INDEX idx_compliance_audits_created_by ON compliance_audits(created_by);
CREATE INDEX idx_compliance_audits_period_start ON compliance_audits(audit_period_start);
CREATE INDEX idx_compliance_audits_period_end ON compliance_audits(audit_period_end);
CREATE INDEX idx_data_retention_policies_category ON data_retention_policies(data_category);
CREATE INDEX idx_data_retention_policies_active ON data_retention_policies(is_active);
CREATE INDEX idx_data_retention_policies_created_by ON data_retention_policies(created_by);
CREATE INDEX idx_audit_retention_logs_policy ON audit_retention_logs(retention_policy_id);
CREATE INDEX idx_audit_retention_logs_executed_by ON audit_retention_logs(executed_by);
CREATE INDEX idx_audit_retention_logs_created_at ON audit_retention_logs(created_at);
CREATE INDEX idx_consent_audit_logs_user ON consent_audit_logs(user_id);
CREATE INDEX idx_consent_audit_logs_type ON consent_audit_logs(consent_type);
CREATE INDEX idx_consent_audit_logs_action ON consent_audit_logs(action);
CREATE INDEX idx_consent_audit_logs_created_at ON consent_audit_logs(created_at);
CREATE INDEX idx_config_change_logs_key ON config_change_logs(config_key);
CREATE INDEX idx_config_change_logs_section ON config_change_logs(config_section);
CREATE INDEX idx_config_change_logs_changed_by ON config_change_logs(changed_by);
CREATE INDEX idx_config_change_logs_created_at ON config_change_logs(created_at);
CREATE INDEX idx_api_usage_logs_key ON api_usage_logs(api_key_id);
CREATE INDEX idx_api_usage_logs_user ON api_usage_logs(user_id);
CREATE INDEX idx_api_usage_logs_endpoint ON api_usage_logs(endpoint);
CREATE INDEX idx_api_usage_logs_method ON api_usage_logs(method);
CREATE INDEX idx_api_usage_logs_status ON api_usage_logs(response_status);
CREATE INDEX idx_api_usage_logs_created_at ON api_usage_logs(created_at);
CREATE INDEX idx_file_access_logs_user ON file_access_logs(user_id);
CREATE INDEX idx_file_access_logs_file ON file_access_logs(file_id);
CREATE INDEX idx_file_access_logs_type ON file_access_logs(access_type);
CREATE INDEX idx_file_access_logs_created_at ON file_access_logs(created_at);

-- Spatial indexes
CREATE INDEX idx_routes_geometry ON routes USING GIST (route_geometry);
CREATE INDEX idx_trips_start_location ON trips USING GIST (start_location);
CREATE INDEX idx_trips_end_location ON trips USING GIST (end_location);
CREATE INDEX idx_trip_locations_location ON trip_locations USING GIST (location);
CREATE INDEX idx_crowdsourced_locations_location ON crowdsourced_locations USING GIST (location);

-- Encryption system tables
CREATE TABLE encryption_keys (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    version INTEGER NOT NULL UNIQUE,
    key_data TEXT NOT NULL, -- Encrypted with master key
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) DEFAULT 'system',
    expires_at TIMESTAMP WITH TIME ZONE,
    algorithm VARCHAR(50) DEFAULT 'aes-256-gcm',
    key_strength INTEGER DEFAULT 256
);

-- Encrypted files metadata
CREATE TABLE encrypted_files (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    file_path VARCHAR(500) NOT NULL UNIQUE,
    original_filename VARCHAR(255) NOT NULL,
    file_size BIGINT NOT NULL,
    mime_type VARCHAR(100),
    encryption_version INTEGER NOT NULL,
    uploaded_by UUID REFERENCES users(id),
    uploaded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    metadata JSONB,
    checksum VARCHAR(128),
    retention_period_days INTEGER DEFAULT 365,
    expires_at TIMESTAMP WITH TIME ZONE,
    is_deleted BOOLEAN DEFAULT false,
    deleted_at TIMESTAMP WITH TIME ZONE,
    deleted_by UUID REFERENCES users(id)
);

-- Indexes for encryption tables
CREATE INDEX idx_encryption_keys_version ON encryption_keys(version);
CREATE INDEX idx_encryption_keys_active ON encryption_keys(is_active);
CREATE INDEX idx_encryption_keys_created ON encryption_keys(created_at);
CREATE INDEX idx_encrypted_files_path ON encrypted_files(file_path);
CREATE INDEX idx_encrypted_files_uploaded_by ON encrypted_files(uploaded_by);
CREATE INDEX idx_encrypted_files_uploaded_at ON encrypted_files(uploaded_at);
CREATE INDEX idx_encrypted_files_expires ON encrypted_files(expires_at);
CREATE INDEX idx_encrypted_files_deleted ON encrypted_files(is_deleted);

-- Triggers for updated_at
CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ language 'plpgsql';

CREATE TRIGGER update_users_updated_at BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_groups_updated_at BEFORE UPDATE ON groups FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_balances_updated_at BEFORE UPDATE ON balances FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_transport_providers_updated_at BEFORE UPDATE ON transport_providers FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_routes_updated_at BEFORE UPDATE ON routes FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_fare_schemes_updated_at BEFORE UPDATE ON fare_schemes FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_trips_updated_at BEFORE UPDATE ON trips FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
CREATE TRIGGER update_user_devices_updated_at BEFORE UPDATE ON user_devices FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();
