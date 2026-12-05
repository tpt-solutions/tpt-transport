<?php

use TPT\Core\Database;

/**
 * qr_codes and qr_code_scans: the record behind SecureQRCode (trip and payment QR codes, single use).
 * Columns are the ones SecureQRCode writes and reads. Only a hash of each token is stored.
 * qr_code_scans keeps one row per scan attempt. Re-running is safe.
 */
class CreateQrCodes
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS qr_codes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_hash VARCHAR(64) NOT NULL UNIQUE,
                user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                trip_id UUID,
                action VARCHAR(50),
                amount NUMERIC(12, 2),
                qr_type VARCHAR(30),
                version VARCHAR(10) DEFAULT '1.0',
                seq_num INTEGER,
                metadata JSONB,
                is_used BOOLEAN NOT NULL DEFAULT false,
                used_at TIMESTAMP WITH TIME ZONE,
                used_ip_address VARCHAR(45),
                used_user_agent TEXT,
                used_device_fingerprint VARCHAR(128),
                ip_address VARCHAR(45),
                user_agent TEXT,
                device_fingerprint VARCHAR(128),
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                is_revoked BOOLEAN NOT NULL DEFAULT false,
                revoked_at TIMESTAMP WITH TIME ZONE,
                revoked_by UUID REFERENCES users(id) ON DELETE SET NULL,
                revocation_reason TEXT,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_codes_user_created ON qr_codes (user_id, created_at)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_codes_ip_created ON qr_codes (ip_address, created_at)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_codes_expiry_unused ON qr_codes (expires_at) WHERE is_used = false");

        $this->execute("
            CREATE TABLE IF NOT EXISTS qr_code_scans (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                qr_code_id UUID NOT NULL REFERENCES qr_codes(id) ON DELETE CASCADE,
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                ip_address VARCHAR(45),
                user_agent TEXT,
                device_fingerprint VARCHAR(128),
                scanned_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                scan_result VARCHAR(30) NOT NULL
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_scans_user_time ON qr_code_scans (user_id, scanned_at)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_scans_ip_time ON qr_code_scans (ip_address, scanned_at)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS qr_code_scans");
        $this->execute("DROP TABLE IF EXISTS qr_codes");
    }
}
