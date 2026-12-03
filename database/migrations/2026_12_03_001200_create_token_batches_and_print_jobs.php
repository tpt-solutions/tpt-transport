<?php

use TPT\Core\Database;

/**
 * Operator token tools (TokenController): bulk creation writes token_batches and sets physical_tokens.batch_id;
 * printing writes token_print_jobs. Re-running is safe.
 */
class CreateTokenBatchesAndPrintJobs
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS token_batches (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                batch_id VARCHAR(32) NOT NULL UNIQUE,
                batch_name VARCHAR(255),
                token_type VARCHAR(32),
                total_count INTEGER NOT NULL DEFAULT 0,
                created_count INTEGER NOT NULL DEFAULT 0,
                status VARCHAR(16) NOT NULL DEFAULT 'processing'
                    CHECK (status IN ('processing', 'completed', 'failed')),
                created_by UUID REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                completed_at TIMESTAMP WITH TIME ZONE
            )
        ");
        $this->execute("ALTER TABLE physical_tokens ADD COLUMN IF NOT EXISTS batch_id VARCHAR(32)");
        $this->execute("
            DO \$\$ BEGIN
                ALTER TABLE physical_tokens ADD CONSTRAINT physical_tokens_batch_fk
                    FOREIGN KEY (batch_id) REFERENCES token_batches(batch_id) ON DELETE SET NULL;
            EXCEPTION WHEN duplicate_object THEN NULL;
            END \$\$
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS token_print_jobs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
                print_format VARCHAR(16) NOT NULL DEFAULT 'standard'
                    CHECK (print_format IN ('standard', 'large', 'thermal')),
                qr_data TEXT,
                status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'printed', 'failed')),
                requested_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                completed_at TIMESTAMP WITH TIME ZONE,
                metadata TEXT
            )
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS token_print_jobs");
        $this->execute("ALTER TABLE physical_tokens DROP CONSTRAINT IF EXISTS physical_tokens_batch_fk");
        $this->execute("ALTER TABLE physical_tokens DROP COLUMN IF EXISTS batch_id");
        $this->execute("DROP TABLE IF EXISTS token_batches");
    }
}
