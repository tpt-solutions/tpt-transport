<?php

use TPT\Core\Database;
use TPT\Core\Encryption;
use TPT\Core\PhoneLookup;

/**
 * Phone login needs a lookup key: users.phone is encrypted with a random IV, so it cannot be
 * matched in WHERE. Adds phone_lookup_hash (keyed hash of the normalised number, see
 * Core/PhoneLookup) and backfills it from every phone that still decrypts. Phones that do not
 * decrypt (for example rows written before the AAD fix) keep a NULL hash; those users re-enter
 * their number. Re-running is safe.
 */
class AddPhoneLookupHash
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone_lookup_hash VARCHAR(64)");
        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_users_phone_lookup_hash
            ON users (phone_lookup_hash)
            WHERE phone_lookup_hash IS NOT NULL
        ");

        $db = Database::getInstance();
        $encryption = new Encryption();
        $rows = $db->fetchAll("SELECT id, phone FROM users WHERE phone IS NOT NULL AND phone_lookup_hash IS NULL");

        $filled = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            try {
                $plain = $encryption->decryptFields(['phone' => $row['phone']], ['phone'])['phone'];
                $hash = PhoneLookup::hash($plain);
            } catch (\Throwable $e) {
                $hash = null;
            }

            if ($hash === null) {
                $skipped++;
                continue;
            }
            $db->update('users', ['phone_lookup_hash' => $hash], 'id = ?', [$row['id']]);
            $filled++;
        }

        echo "phone_lookup_hash backfilled for {$filled} user(s); {$skipped} need the phone re-entered\n";
    }

    public function down()
    {
        $this->execute("DROP INDEX IF EXISTS idx_users_phone_lookup_hash");
        $this->execute("ALTER TABLE users DROP COLUMN IF EXISTS phone_lookup_hash");
    }
}
