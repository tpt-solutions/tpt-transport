<?php

use TPT\Core\Database;

/**
 * Client-side error reports (ErrorController::trackError, getErrorStats, getErrorTrends).
 * Columns are the ones the controller inserts and reads. Re-running is safe.
 */
class CreateFrontendErrors
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS frontend_errors (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                error_type VARCHAR(100) NOT NULL,
                message TEXT NOT NULL,
                file TEXT,
                line INTEGER,
                column_number INTEGER,
                stack_trace TEXT,
                user_agent TEXT,
                url TEXT,
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                viewport_width INTEGER,
                viewport_height INTEGER,
                connection_type VARCHAR(50),
                environment VARCHAR(50),
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_frontend_errors_created ON frontend_errors (created_at)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS frontend_errors");
    }
}
