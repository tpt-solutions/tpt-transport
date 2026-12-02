<?php

namespace TPT\Core;

/**
 * Lookup hash for phone numbers.
 *
 * users.phone is stored encrypted with a random IV, so the same number never produces the
 * same ciphertext and cannot be used in WHERE. This keyed hash of the normalised number is
 * stored beside it (users.phone_lookup_hash) and is what phone login matches on.
 *
 * Keyed with ENCRYPTION_MASTER_KEY, so the hash cannot be computed from a guessed number
 * without the key.
 */
class PhoneLookup
{
    /**
     * Normalise: keep a leading '+' and the digits; drop spaces, dashes, dots and brackets.
     * Returns null if nothing usable remains.
     */
    public static function normalise($phone): ?string
    {
        if (!is_string($phone)) {
            return null;
        }
        $phone = trim($phone);
        $plus = str_starts_with($phone, '+') ? '+' : '';
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '' || strlen($digits) < 7) {
            return null;
        }
        return $plus . $digits;
    }

    /** Keyed hash (64 hex chars) of the normalised number, or null if the number is unusable */
    public static function hash($phone): ?string
    {
        $normalised = self::normalise($phone);
        if ($normalised === null) {
            return null;
        }
        $key = getenv('ENCRYPTION_MASTER_KEY');
        if (!$key) {
            throw new \RuntimeException('ENCRYPTION_MASTER_KEY is not set');
        }
        return hash_hmac('sha256', $normalised, $key);
    }
}
