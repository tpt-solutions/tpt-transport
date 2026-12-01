<?php

use TPT\Core\Database;

/**
 * Custom request validation rules loaded by TPT\Core\InputValidator.
 * applies_to lists the routes a rule applies to (TEXT[]).
 */
class CreateValidationRulesTable
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS validation_rules (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                field_name VARCHAR(100) NOT NULL,
                rule_type VARCHAR(50) NOT NULL,
                rule_value TEXT,
                applies_to TEXT[] DEFAULT '{}',
                description TEXT,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_validation_rules_active_field
            ON validation_rules (is_active, field_name)
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS validation_rules");
    }
}
