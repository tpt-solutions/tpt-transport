<?php

use TPT\Core\Database;

/**
 * Anonymised trajectories that passengers and drivers submit (CrowdsourcedDataController::submitTrajectory).
 * The trajectory is a LineString, which the ETA uses to take observed speeds (CrowdsourcedEta).
 * Re-running is safe.
 */
class CreateCrowdsourcedTrajectories
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS crowdsourced_trajectories (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                trajectory geometry(LineString, 4326) NOT NULL,
                start_time TIMESTAMP WITH TIME ZONE NOT NULL,
                end_time TIMESTAMP WITH TIME ZONE NOT NULL,
                duration_seconds INTEGER NOT NULL CHECK (duration_seconds > 0),
                distance_km NUMERIC(10, 3) NOT NULL CHECK (distance_km >= 0),
                transport_mode VARCHAR(20),
                route_id UUID REFERENCES routes(id) ON DELETE SET NULL,
                is_anonymized BOOLEAN NOT NULL DEFAULT true,
                submitted_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK (end_time > start_time)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_crowd_traj_trajectory ON crowdsourced_trajectories USING GIST (trajectory)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_crowd_traj_mode_time ON crowdsourced_trajectories (transport_mode, submitted_at)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS crowdsourced_trajectories");
    }
}
