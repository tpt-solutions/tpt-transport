<?php
namespace TPT\Core;

use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;

/**
 * Advanced Data Encryption Class
 * Comprehensive encryption for sensitive data with key management, database encryption, and API security
 */
class Encryption
{
    private $db;
    private $auditLogger;
    private $logger;
    private $config;
    private $currentKey;
    private $keyVersion;

    public function __construct($db = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->auditLogger = new AuditLogger();
        $this->logger = new Logger();

        $this->config = [
            'algorithms' => [
                'primary' => 'aes-256-gcm',
                'secondary' => 'aes-256-cbc',
                'hash' => 'sha256'
            ],
            'key_management' => [
                'rotation_days' => 90,
                'key_versions_to_keep' => 5,
                'auto_rotation' => true,
                'key_strength' => 256
            ],
            'database_encryption' => [
                'enabled' => true,
                'sensitive_fields' => [
                    'users' => ['email', 'phone', 'first_name', 'last_name'],
                    'transactions' => ['card_number', 'cvv', 'expiry_date'],
                    'balances' => ['account_number'],
                    'user_consents' => ['consent_text'],
                    'data_subject_requests' => ['request_details']
                ],
                'auto_encrypt' => true,
                'auto_decrypt' => true
            ],
            'api_encryption' => [
                'enabled' => true,
                'encrypt_request_body' => false,
                'encrypt_response_body' => false,
                'encrypt_headers' => ['authorization', 'x-api-key'],
                'compression' => true
            ],
            'file_encryption' => [
                'enabled' => true,
                'allowed_extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'json'],
                'max_file_size' => 50 * 1024 * 1024, // 50MB
                'auto_encrypt' => true
            ],
            'security' => [
                'iv_length' => 16,
                'tag_length' => 16,
                'salt_length' => 32,
                'pbkdf2_iterations' => 10000,
                'hmac_algorithm' => 'sha256'
            ]
        ];

        $this->initializeEncryption();
    }

    /**
     * Initialize encryption system
     */
    private function initializeEncryption()
    {
        $this->currentKey = $this->getCurrentEncryptionKey();
        $this->keyVersion = $this->getCurrentKeyVersion();

        // Check if key rotation is needed
        if ($this->config['key_management']['auto_rotation']) {
            $this->checkKeyRotation();
        }
    }

    /**
     * Get current encryption key with version management
     */
    private function getCurrentEncryptionKey()
    {
        // Try to get from secure key storage first
        $keyData = $this->getKeyFromSecureStorage();

        if ($keyData) {
            return $keyData['key'];
        }

        // Fallback to environment variable
        $key = getenv('ENCRYPTION_KEY');

        if (!$key) {
            // Generate a new key if not set (for development only)
            $key = bin2hex(random_bytes(32));
            putenv("ENCRYPTION_KEY=$key");

            // Store the new key
            $this->storeKeyInSecureStorage($key, 1);
        }

        return substr(hash('sha256', $key, true), 0, 32);
    }

    /**
     * Get current key version
     */
    private function getCurrentKeyVersion()
    {
        $keyData = $this->getKeyFromSecureStorage();
        return $keyData ? $keyData['version'] : 1;
    }

    /**
     * Get key from secure storage
     */
    private function getKeyFromSecureStorage()
    {
        try {
            $result = $this->db->fetchOne("
                SELECT key_data, version, created_at
                FROM encryption_keys
                WHERE is_active = true
                ORDER BY version DESC
                LIMIT 1
            ");

            if ($result) {
                return [
                    'key' => $this->decryptKeyData($result['key_data']),
                    'version' => $result['version'],
                    'created_at' => $result['created_at']
                ];
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to retrieve key from secure storage: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Store key in secure storage
     */
    private function storeKeyInSecureStorage($key, $version)
    {
        try {
            // Encrypt the key itself with a master key
            $masterKey = $this->getMasterKey();
            $encryptedKey = $this->encryptWithKey($key, $masterKey);

            $this->db->insert('encryption_keys', [
                'version' => $version,
                'key_data' => $encryptedKey,
                'is_active' => true,
                'created_at' => date('c'),
                'created_by' => 'system'
            ]);

            // Deactivate old keys if we have too many
            $this->cleanupOldKeys();

        } catch (\Exception $e) {
            $this->logger->error('Failed to store key in secure storage: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get master key for encrypting other keys
     */
    private function getMasterKey()
    {
        $masterKey = getenv('ENCRYPTION_MASTER_KEY');

        // A random per-process fallback made stored keys undecryptable on the next request.
        // Require the key instead; production should source it from a secret store.
        if (!$masterKey) {
            throw new \RuntimeException('ENCRYPTION_MASTER_KEY is not set');
        }

        return substr(hash('sha256', $masterKey, true), 0, 32);
    }

    /**
     * Encrypt data with specific key
     */
    private function encryptWithKey($data, $key)
    {
        $iv = random_bytes($this->config['security']['iv_length']);
        $encrypted = openssl_encrypt(
            $data,
            $this->config['algorithms']['primary'],
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($encrypted === false) {
            throw new \Exception('Key encryption failed');
        }

        return base64_encode($iv . $tag . $encrypted);
    }

    /**
     * Decrypt key data
     */
    private function decryptKeyData($encryptedKeyData)
    {
        $masterKey = $this->getMasterKey();
        return $this->decryptWithKey($encryptedKeyData, $masterKey);
    }

    /**
     * Decrypt data with specific key
     */
    private function decryptWithKey($encryptedData, $key)
    {
        $data = base64_decode($encryptedData);
        $iv = substr($data, 0, $this->config['security']['iv_length']);
        $tag = substr($data, $this->config['security']['iv_length'], $this->config['security']['tag_length']);
        $encrypted = substr($data, $this->config['security']['iv_length'] + $this->config['security']['tag_length']);

        $decrypted = openssl_decrypt(
            $encrypted,
            $this->config['algorithms']['primary'],
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($decrypted === false) {
            throw new \Exception('Key decryption failed');
        }

        return $decrypted;
    }

    /**
     * Check if key rotation is needed
     */
    private function checkKeyRotation()
    {
        try {
            $keyData = $this->getKeyFromSecureStorage();

            if ($keyData) {
                $keyAge = time() - strtotime($keyData['created_at']);
                $maxAge = $this->config['key_management']['rotation_days'] * 24 * 60 * 60;

                if ($keyAge > $maxAge) {
                    $this->rotateEncryptionKey();
                }
            }
        } catch (\Exception $e) {
            $this->logger->warning('Key rotation check failed: ' . $e->getMessage());
        }
    }

    /**
     * Rotate encryption key
     */
    public function rotateEncryptionKey()
    {
        try {
            $newKey = bin2hex(random_bytes(32));
            $newVersion = $this->keyVersion + 1;

            // Store new key
            $this->storeKeyInSecureStorage($newKey, $newVersion);

            // Update current key
            $oldKey = $this->currentKey;
            $this->currentKey = substr(hash('sha256', $newKey, true), 0, 32);
            $this->keyVersion = $newVersion;

            // Re-encrypt sensitive data with new key (this would be done in background)
            $this->scheduleDataReencryption($oldKey, $this->currentKey);

            // Audit the key rotation
            $this->auditLogger->log('encryption_key_rotated', 'security', [
                'old_key_version' => $this->keyVersion - 1,
                'new_key_version' => $this->keyVersion,
                'old_key_hash' => hash('sha256', $oldKey),
                'new_key_hash' => hash('sha256', $this->currentKey),
                'rotation_reason' => 'scheduled_rotation'
            ]);

            return [
                'success' => true,
                'new_version' => $newVersion,
                'old_key_hash' => hash('sha256', $oldKey),
                'new_key_hash' => hash('sha256', $this->currentKey)
            ];

        } catch (\Exception $e) {
            $this->logger->error('Key rotation failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Schedule data re-encryption with new key
     */
    private function scheduleDataReencryption($oldKey, $newKey)
    {
        // In a real implementation, this would queue a background job
        // to re-encrypt all sensitive data with the new key
        $this->logger->info('Data re-encryption scheduled with new key', [
            'old_key_hash' => hash('sha256', $oldKey),
            'new_key_hash' => hash('sha256', $newKey)
        ]);
    }

    /**
     * Clean up old encryption keys
     */
    private function cleanupOldKeys()
    {
        try {
            $keepVersions = $this->config['key_management']['key_versions_to_keep'];

            // Deactivate old keys
            $this->db->execute("
                UPDATE encryption_keys
                SET is_active = false
                WHERE version <= (
                    SELECT MAX(version) - ?
                    FROM encryption_keys
                )
            ", [$keepVersions]);

            // Delete very old keys (keep only last N versions)
            $this->db->execute("
                DELETE FROM encryption_keys
                WHERE version <= (
                    SELECT MAX(version) - ?
                    FROM encryption_keys
                )
            ", [$keepVersions * 2]);

        } catch (\Exception $e) {
            $this->logger->warning('Key cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Advanced data encryption with integrity protection
     */
    public function encrypt($data, $context = null)
    {
        if (empty($data)) {
            return $data;
        }

        try {
            $iv = random_bytes($this->config['security']['iv_length']);
            $salt = random_bytes($this->config['security']['salt_length']);

            // Create additional authenticated data (AAD) for integrity
            $aad = $this->createAAD($context);

            $encrypted = openssl_encrypt(
                $data,
                $this->config['algorithms']['primary'],
                $this->currentKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $aad
            );

            if ($encrypted === false) {
                throw new \Exception('Encryption failed');
            }

            // Create HMAC for additional integrity protection
            $hmacData = $iv . $salt . $aad . $encrypted . $tag;
            $hmac = hash_hmac($this->config['security']['hmac_algorithm'], $hmacData, $this->currentKey, true);

            // Combine all components: version + IV + salt + AAD + encrypted + tag + HMAC
            $result = pack('C', $this->keyVersion) . $iv . $salt . $aad . $encrypted . $tag . $hmac;

            // Audit the encryption operation
            $this->auditLogger->log('data_encrypted', 'security', [
                'data_type' => gettype($data),
                'data_length' => strlen($data),
                'context' => $context,
                'key_version' => $this->keyVersion,
                'encryption_algorithm' => $this->config['algorithms']['primary']
            ]);

            return base64_encode($result);

        } catch (\Exception $e) {
            $this->logger->error('Data encryption failed: ' . $e->getMessage(), [
                'context' => $context,
                'data_length' => strlen($data)
            ]);
            throw new \Exception('Data encryption failed: ' . $e->getMessage());
        }
    }

    /**
     * Advanced data decryption with integrity verification
     */
    public function decrypt($encryptedData, $context = null)
    {
        if (empty($encryptedData)) {
            return $encryptedData;
        }

        try {
            $data = base64_decode($encryptedData);

            if ($data === false || strlen($data) < 1) {
                throw new \Exception('Invalid encrypted data');
            }

            // Extract components
            $version = unpack('C', $data[0])[1];
            $offset = 1;

            $iv = substr($data, $offset, $this->config['security']['iv_length']);
            $offset += $this->config['security']['iv_length'];

            $salt = substr($data, $offset, $this->config['security']['salt_length']);
            $offset += $this->config['security']['salt_length'];

            $aad = substr($data, $offset, 32); // AAD is 32 bytes
            $offset += 32;

            $tag = substr($data, -($this->config['security']['tag_length'] + 32), $this->config['security']['tag_length']);
            $hmac = substr($data, -32);
            $encrypted = substr($data, $offset, -($this->config['security']['tag_length'] + 32));

            // Verify HMAC before decryption
            $hmacData = $iv . $salt . $aad . $encrypted . $tag;
            $expectedHmac = hash_hmac($this->config['security']['hmac_algorithm'], $hmacData, $this->currentKey, true);

            if (!hash_equals($hmac, $expectedHmac)) {
                throw new \Exception('Data integrity check failed');
            }

            // Get the correct key for this version
            $decryptionKey = $this->getKeyForVersion($version);

            // Recreate AAD for verification
            $expectedAad = $this->createAAD($context);

            if (!hash_equals($aad, $expectedAad)) {
                throw new \Exception('AAD verification failed');
            }

            $decrypted = openssl_decrypt(
                $encrypted,
                $this->config['algorithms']['primary'],
                $decryptionKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $expectedAad
            );

            if ($decrypted === false) {
                throw new \Exception('Decryption failed');
            }

            // Audit the decryption operation
            $this->auditLogger->log('data_decrypted', 'security', [
                'data_type' => gettype($decrypted),
                'data_length' => strlen($decrypted),
                'context' => $context,
                'key_version' => $version,
                'decryption_algorithm' => $this->config['algorithms']['primary']
            ]);

            return $decrypted;

        } catch (\Exception $e) {
            $this->logger->error('Data decryption failed: ' . $e->getMessage(), [
                'context' => $context,
                'encrypted_data_length' => strlen($encryptedData)
            ]);
            throw new \Exception('Data decryption failed: ' . $e->getMessage());
        }
    }

    /**
     * Get encryption key for specific version
     */
    private function getKeyForVersion($version)
    {
        if ($version == $this->keyVersion) {
            return $this->currentKey;
        }

        try {
            $result = $this->db->fetchOne("
                SELECT key_data FROM encryption_keys
                WHERE version = ? AND is_active = true
            ", [$version]);

            if ($result) {
                return $this->decryptKeyData($result['key_data']);
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to retrieve key for version ' . $version . ': ' . $e->getMessage());
        }

        throw new \Exception('Encryption key not found for version ' . $version);
    }

    /**
     * Create Additional Authenticated Data (AAD)
     */
    private function createAAD($context)
    {
        // Must be identical on encrypt and decrypt. The middleware's context carries 'operation'
        // (create on write, find on read) and 'timestamp', so binding the whole array broke
        // verification. Bind only what is the same on both sides: the table, else the context.
        if (is_array($context)) {
            $binding = $context['table'] ?? 'general';
        } else {
            $binding = $context ?: 'general';
        }
        $aadData = [
            'context' => $binding,
            'version' => $this->keyVersion
        ];

        return substr(hash($this->config['algorithms']['hash'], json_encode($aadData), true), 0, 32);
    }

    /**
     * Database field-level encryption
     */
    public function encryptDatabaseFields($table, $data)
    {
        if (!$this->config['database_encryption']['enabled'] || !$this->config['database_encryption']['auto_encrypt']) {
            return $data;
        }

        $sensitiveFields = $this->config['database_encryption']['sensitive_fields'][$table] ?? [];

        if (empty($sensitiveFields)) {
            return $data;
        }

        $encrypted = $data;
        $context = ['table' => $table, 'operation' => 'database_encrypt'];

        foreach ($sensitiveFields as $field) {
            if (isset($encrypted[$field]) && !empty($encrypted[$field])) {
                $encrypted[$field] = $this->encrypt($encrypted[$field], $context);
            }
        }

        return $encrypted;
    }

    /**
     * Database field-level decryption
     */
    public function decryptDatabaseFields($table, $data)
    {
        if (!$this->config['database_encryption']['enabled'] || !$this->config['database_encryption']['auto_decrypt']) {
            return $data;
        }

        $sensitiveFields = $this->config['database_encryption']['sensitive_fields'][$table] ?? [];

        if (empty($sensitiveFields)) {
            return $data;
        }

        $decrypted = $data;
        $context = ['table' => $table, 'operation' => 'database_decrypt'];

        foreach ($sensitiveFields as $field) {
            if (isset($decrypted[$field]) && !empty($decrypted[$field])) {
                try {
                    $decrypted[$field] = $this->decrypt($decrypted[$field], $context);
                } catch (\Exception $e) {
                    // Log decryption failure but don't fail the entire operation
                    $this->logger->warning('Database field decryption failed', [
                        'table' => $table,
                        'field' => $field,
                        'error' => $e->getMessage()
                    ]);
                    // Keep encrypted value to prevent data loss
                }
            }
        }

        return $decrypted;
    }

    /**
     * Encrypt sensitive fields in an array
     */
    public function encryptFields($data, $sensitiveFields, $context = null)
    {
        $encrypted = $data;

        foreach ($sensitiveFields as $field) {
            if (isset($encrypted[$field]) && !empty($encrypted[$field])) {
                $encrypted[$field] = $this->encrypt($encrypted[$field], $context);
            }
        }

        return $encrypted;
    }

    /**
     * Decrypt sensitive fields in an array
     */
    public function decryptFields($data, $sensitiveFields, $context = null)
    {
        $decrypted = $data;

        foreach ($sensitiveFields as $field) {
            if (isset($decrypted[$field]) && !empty($decrypted[$field])) {
                try {
                    $decrypted[$field] = $this->decrypt($decrypted[$field], $context);
                } catch (\Exception $e) {
                    // If decryption fails, keep the encrypted value
                    // This prevents data loss if key changes
                    $this->logger->warning('Field decryption failed', [
                        'field' => $field,
                        'context' => $context,
                        'error' => $e->getMessage()
                    ]);
                    $decrypted[$field] = null;
                }
            }
        }

        return $decrypted;
    }

    /**
     * API request/response encryption
     */
    public function encryptApiData($data, $headers = [])
    {
        if (!$this->config['api_encryption']['enabled']) {
            return $data;
        }

        $context = ['type' => 'api_data', 'headers' => $headers];

        if ($this->config['api_encryption']['encrypt_request_body'] && is_array($data)) {
            return $this->encrypt(json_encode($data), $context);
        }

        return $data;
    }

    /**
     * API request/response decryption
     */
    public function decryptApiData($encryptedData, $headers = [])
    {
        if (!$this->config['api_encryption']['enabled']) {
            return $encryptedData;
        }

        $context = ['type' => 'api_data', 'headers' => $headers];

        try {
            $decrypted = $this->decrypt($encryptedData, $context);
            return json_decode($decrypted, true);
        } catch (\Exception $e) {
            return $encryptedData; // Return original if decryption fails
        }
    }

    /**
     * Encrypt API headers
     */
    public function encryptApiHeaders($headers)
    {
        if (!$this->config['api_encryption']['enabled']) {
            return $headers;
        }

        $encryptedHeaders = $headers;
        $encryptHeaders = $this->config['api_encryption']['encrypt_headers'];

        foreach ($encryptHeaders as $headerName) {
            if (isset($encryptedHeaders[$headerName])) {
                $context = ['type' => 'api_header', 'header' => $headerName];
                $encryptedHeaders[$headerName] = $this->encrypt($encryptedHeaders[$headerName], $context);
            }
        }

        return $encryptedHeaders;
    }

    /**
     * Decrypt API headers
     */
    public function decryptApiHeaders($headers)
    {
        if (!$this->config['api_encryption']['enabled']) {
            return $headers;
        }

        $decryptedHeaders = $headers;
        $encryptHeaders = $this->config['api_encryption']['encrypt_headers'];

        foreach ($encryptHeaders as $headerName) {
            if (isset($decryptedHeaders[$headerName])) {
                $context = ['type' => 'api_header', 'header' => $headerName];
                try {
                    $decryptedHeaders[$headerName] = $this->decrypt($decryptedHeaders[$headerName], $context);
                } catch (\Exception $e) {
                    // Keep encrypted header if decryption fails
                }
            }
        }

        return $decryptedHeaders;
    }

    /**
     * Hash data (one-way encryption for passwords)
     */
    public function hash($data, $options = [])
    {
        $cost = $options['cost'] ?? BCRYPT_COST;

        return password_hash($data, PASSWORD_BCRYPT, ['cost' => $cost]);
    }

    /**
     * Verify hashed data
     */
    public function verifyHash($data, $hash)
    {
        return password_verify($data, $hash);
    }

    /**
     * Generate a secure token
     */
    public function generateToken($length = 32)
    {
        return bin2hex(random_bytes($length));
    }

    /**
     * Generate a secure nonce
     */
    public function generateNonce()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Advanced file encryption with streaming support
     */
    public function encryptFile($filePath, $encryptedPath = null, $options = [])
    {
        if (!$this->config['file_encryption']['enabled']) {
            throw new \Exception('File encryption is disabled');
        }

        if (!file_exists($filePath)) {
            throw new \Exception('File not found');
        }

        // Check file size
        $fileSize = filesize($filePath);
        if ($fileSize > $this->config['file_encryption']['max_file_size']) {
            throw new \Exception('File size exceeds maximum allowed size');
        }

        // Check file extension
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($extension, $this->config['file_encryption']['allowed_extensions'])) {
            throw new \Exception('File type not allowed for encryption');
        }

        $outputPath = $encryptedPath ?: $filePath . '.enc';
        $context = ['type' => 'file_encryption', 'file_path' => $filePath, 'file_size' => $fileSize];

        try {
            // For large files, use streaming encryption
            if ($fileSize > 10 * 1024 * 1024) { // 10MB
                return $this->encryptLargeFile($filePath, $outputPath, $context);
            }

            // For smaller files, encrypt in memory
            $content = file_get_contents($filePath);
            $encrypted = $this->encrypt($content, $context);

            // Add file metadata
            $metadata = json_encode([
                'original_filename' => basename($filePath),
                'original_size' => $fileSize,
                'encrypted_at' => time(),
                'encryption_version' => $this->keyVersion
            ]);

            $finalContent = $metadata . "\n---ENCRYPTED_CONTENT---\n" . $encrypted;

            if (file_put_contents($outputPath, $finalContent) === false) {
                throw new \Exception('Failed to write encrypted file');
            }

            // Audit file encryption
            $this->auditLogger->log('file_encrypted', 'security', [
                'file_path' => $filePath,
                'encrypted_path' => $outputPath,
                'file_size' => $fileSize,
                'file_extension' => $extension,
                'encryption_method' => 'memory'
            ]);

            return $outputPath;

        } catch (\Exception $e) {
            $this->logger->error('File encryption failed: ' . $e->getMessage(), [
                'file_path' => $filePath,
                'file_size' => $fileSize
            ]);
            throw $e;
        }
    }

    /**
     * Advanced file decryption with streaming support
     */
    public function decryptFile($encryptedPath, $outputPath = null, $options = [])
    {
        if (!$this->config['file_encryption']['enabled']) {
            throw new \Exception('File encryption is disabled');
        }

        if (!file_exists($encryptedPath)) {
            throw new \Exception('Encrypted file not found');
        }

        try {
            $content = file_get_contents($encryptedPath);

            // Parse file metadata and content
            $parts = explode("\n---ENCRYPTED_CONTENT---\n", $content, 2);

            if (count($parts) !== 2) {
                // No metadata, treat as direct encrypted content
                $encryptedData = $content;
                $metadata = null;
            } else {
                $metadata = json_decode($parts[0], true);
                $encryptedData = $parts[1];
            }

            $context = [
                'type' => 'file_decryption',
                'encrypted_path' => $encryptedPath,
                'metadata' => $metadata
            ];

            $decrypted = $this->decrypt($encryptedData, $context);

            // Determine output path
            if ($outputPath === null) {
                if ($metadata && isset($metadata['original_filename'])) {
                    $outputPath = dirname($encryptedPath) . '/' . $metadata['original_filename'];
                } else {
                    $outputPath = preg_replace('/\.enc$/', '', $encryptedPath);
                }
            }

            if (file_put_contents($outputPath, $decrypted) === false) {
                throw new \Exception('Failed to write decrypted file');
            }

            // Audit file decryption
            $this->auditLogger->log('file_decrypted', 'security', [
                'encrypted_path' => $encryptedPath,
                'output_path' => $outputPath,
                'original_size' => $metadata['original_size'] ?? strlen($decrypted),
                'decryption_method' => 'memory'
            ]);

            return $outputPath;

        } catch (\Exception $e) {
            $this->logger->error('File decryption failed: ' . $e->getMessage(), [
                'encrypted_path' => $encryptedPath
            ]);
            throw $e;
        }
    }

    /**
     * Encrypt large files using streaming
     */
    private function encryptLargeFile($inputPath, $outputPath, $context)
    {
        $inputHandle = fopen($inputPath, 'rb');
        $outputHandle = fopen($outputPath, 'wb');

        if (!$inputHandle || !$outputHandle) {
            throw new \Exception('Failed to open file handles');
        }

        try {
            $bufferSize = 1024 * 1024; // 1MB chunks
            $totalEncrypted = 0;

            while (!feof($inputHandle)) {
                $chunk = fread($inputHandle, $bufferSize);
                if ($chunk === false) {
                    throw new \Exception('Failed to read file chunk');
                }

                $encryptedChunk = $this->encrypt($chunk, array_merge($context, [
                    'chunk_size' => strlen($chunk),
                    'total_encrypted' => $totalEncrypted
                ]));

                if (fwrite($outputHandle, $encryptedChunk . "\n") === false) {
                    throw new \Exception('Failed to write encrypted chunk');
                }

                $totalEncrypted += strlen($chunk);
            }

            // Add file metadata at the end
            $metadata = json_encode([
                'original_filename' => basename($inputPath),
                'original_size' => filesize($inputPath),
                'encrypted_at' => time(),
                'encryption_version' => $this->keyVersion,
                'streaming_encryption' => true,
                'chunk_size' => $bufferSize
            ]);

            fwrite($outputHandle, "---METADATA---\n" . $metadata);

        } finally {
            fclose($inputHandle);
            fclose($outputHandle);
        }

        return $outputPath;
    }

    /**
     * Secure file storage with encryption
     */
    public function storeSecureFile($filePath, $storagePath, $metadata = [])
    {
        if (!$this->config['file_encryption']['enabled'] || !$this->config['file_encryption']['auto_encrypt']) {
            // Just move the file without encryption
            return rename($filePath, $storagePath);
        }

        // Encrypt the file
        $encryptedPath = $this->encryptFile($filePath);

        // Move encrypted file to storage
        $finalPath = $storagePath . '.enc';
        if (!rename($encryptedPath, $finalPath)) {
            throw new \Exception('Failed to move encrypted file to storage');
        }

        // Store file metadata in database
        $this->storeFileMetadata($finalPath, $metadata);

        return $finalPath;
    }

    /**
     * Retrieve secure file with decryption
     */
    public function retrieveSecureFile($storagePath, $outputPath = null)
    {
        if (!$this->config['file_encryption']['enabled']) {
            throw new \Exception('File encryption is disabled');
        }

        if (!file_exists($storagePath)) {
            throw new \Exception('Stored file not found');
        }

        // Decrypt the file
        $decryptedPath = $this->decryptFile($storagePath, $outputPath);

        return $decryptedPath;
    }

    /**
     * Store file metadata in database
     */
    private function storeFileMetadata($filePath, $metadata)
    {
        try {
            $this->db->insert('encrypted_files', [
                'file_path' => $filePath,
                'original_filename' => $metadata['original_filename'] ?? basename($filePath),
                'file_size' => $metadata['file_size'] ?? filesize($filePath),
                'mime_type' => $metadata['mime_type'] ?? 'application/octet-stream',
                'encryption_version' => $this->keyVersion,
                'uploaded_by' => $metadata['uploaded_by'] ?? null,
                'uploaded_at' => date('c'),
                'metadata' => json_encode($metadata)
            ]);
        } catch (\Exception $e) {
            $this->logger->warning('Failed to store file metadata: ' . $e->getMessage());
        }
    }

    /**
     * PBKDF2 key derivation for password-based encryption
     */
    public function deriveKeyFromPassword($password, $salt = null, $iterations = null)
    {
        $iterations = $iterations ?: $this->config['security']['pbkdf2_iterations'];
        $salt = $salt ?: random_bytes($this->config['security']['salt_length']);

        $key = hash_pbkdf2(
            $this->config['algorithms']['hash'],
            $password,
            $salt,
            $iterations,
            $this->config['key_management']['key_strength'] / 8,
            true
        );

        return [
            'key' => $key,
            'salt' => $salt,
            'iterations' => $iterations
        ];
    }

    /**
     * Password-based encryption
     */
    public function encryptWithPassword($data, $password, $context = null)
    {
        $keyData = $this->deriveKeyFromPassword($password);
        $context = array_merge($context ?: [], [
            'encryption_type' => 'password_based',
            'pbkdf2_iterations' => $keyData['iterations']
        ]);

        // Encrypt data with derived key
        $encrypted = $this->encryptWithSpecificKey($data, $keyData['key'], $context);

        // Prepend salt for decryption
        $result = $keyData['salt'] . pack('N', $keyData['iterations']) . $encrypted;

        return base64_encode($result);
    }

    /**
     * Password-based decryption
     */
    public function decryptWithPassword($encryptedData, $password, $context = null)
    {
        $data = base64_decode($encryptedData);

        // Extract salt and iterations
        $salt = substr($data, 0, $this->config['security']['salt_length']);
        $iterations = unpack('N', substr($data, $this->config['security']['salt_length'], 4))[1];
        $encrypted = substr($data, $this->config['security']['salt_length'] + 4);

        // Derive key from password
        $keyData = $this->deriveKeyFromPassword($password, $salt, $iterations);

        $context = array_merge($context ?: [], [
            'decryption_type' => 'password_based',
            'pbkdf2_iterations' => $iterations
        ]);

        return $this->decryptWithSpecificKey($encrypted, $keyData['key'], $context);
    }

    /**
     * Encrypt with specific key (for internal use)
     */
    private function encryptWithSpecificKey($data, $key, $context = null)
    {
        $iv = random_bytes($this->config['security']['iv_length']);
        $aad = $this->createAAD($context);

        $encrypted = openssl_encrypt(
            $data,
            $this->config['algorithms']['primary'],
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($encrypted === false) {
            throw new \Exception('Encryption with specific key failed');
        }

        // Create HMAC
        $hmacData = $iv . $aad . $encrypted . $tag;
        $hmac = hash_hmac($this->config['security']['hmac_algorithm'], $hmacData, $key, true);

        return $iv . $aad . $encrypted . $tag . $hmac;
    }

    /**
     * Decrypt with specific key (for internal use)
     */
    private function decryptWithSpecificKey($data, $key, $context = null)
    {
        $iv = substr($data, 0, $this->config['security']['iv_length']);
        $aad = substr($data, $this->config['security']['iv_length'], 32);
        $tag = substr($data, -($this->config['security']['tag_length'] + 32), $this->config['security']['tag_length']);
        $hmac = substr($data, -32);
        $encrypted = substr($data, $this->config['security']['iv_length'] + 32, -($this->config['security']['tag_length'] + 32));

        // Verify HMAC
        $hmacData = $iv . $aad . $encrypted . $tag;
        $expectedHmac = hash_hmac($this->config['security']['hmac_algorithm'], $hmacData, $key, true);

        if (!hash_equals($hmac, $expectedHmac)) {
            throw new \Exception('HMAC verification failed');
        }

        // Recreate AAD for verification
        $expectedAad = $this->createAAD($context);

        if (!hash_equals($aad, $expectedAad)) {
            throw new \Exception('AAD verification failed');
        }

        $decrypted = openssl_decrypt(
            $encrypted,
            $this->config['algorithms']['primary'],
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $expectedAad
        );

        if ($decrypted === false) {
            throw new \Exception('Decryption with specific key failed');
        }

        return $decrypted;
    }

    /**
     * Create encrypted backup of sensitive data
     */
    public function createEncryptedBackup($data, $backupPath)
    {
        $context = ['type' => 'backup', 'timestamp' => time()];
        $encrypted = $this->encrypt(json_encode($data), $context);

        $metadata = [
            'backup_created' => date('c'),
            'data_type' => gettype($data),
            'encryption_version' => $this->keyVersion,
            'compression' => $this->config['api_encryption']['compression']
        ];

        if ($this->config['api_encryption']['compression']) {
            $encrypted = gzcompress($encrypted);
            $metadata['compressed'] = true;
        }

        $backupContent = json_encode($metadata) . "\n---BACKUP_DATA---\n" . $encrypted;

        if (file_put_contents($backupPath, $backupContent) === false) {
            throw new \Exception('Failed to create encrypted backup');
        }

        // Audit backup creation
        $this->auditLogger->log('backup_created', 'security', [
            'backup_path' => $backupPath,
            'data_size' => strlen(json_encode($data)),
            'compressed' => $this->config['api_encryption']['compression']
        ]);

        return $backupPath;
    }

    /**
     * Restore from encrypted backup
     */
    public function restoreFromEncryptedBackup($backupPath)
    {
        if (!file_exists($backupPath)) {
            throw new \Exception('Backup file not found');
        }

        $content = file_get_contents($backupPath);
        $parts = explode("\n---BACKUP_DATA---\n", $content, 2);

        if (count($parts) !== 2) {
            throw new \Exception('Invalid backup format');
        }

        $metadata = json_decode($parts[0], true);
        $encrypted = $parts[1];

        if ($metadata['compressed'] ?? false) {
            $encrypted = gzuncompress($encrypted);
        }

        $context = ['type' => 'backup_restore', 'metadata' => $metadata];
        $decrypted = $this->decrypt($encrypted, $context);

        // Audit backup restoration
        $this->auditLogger->log('backup_restored', 'security', [
            'backup_path' => $backupPath,
            'backup_created' => $metadata['backup_created'],
            'data_size' => strlen($decrypted)
        ]);

        return json_decode($decrypted, true);
    }

    /**
     * Get encryption statistics
     */
    public function getEncryptionStats()
    {
        try {
            $stats = [
                'key_version' => $this->keyVersion,
                'algorithm' => $this->config['algorithms']['primary'],
                'total_encrypted_files' => 0,
                'total_encrypted_records' => 0,
                'last_key_rotation' => null,
                'encryption_enabled' => $this->config['database_encryption']['enabled'],
                'api_encryption_enabled' => $this->config['api_encryption']['enabled'],
                'file_encryption_enabled' => $this->config['file_encryption']['enabled']
            ];

            // Get file encryption stats
            $fileStats = $this->db->fetchOne("
                SELECT COUNT(*) as total_files,
                       SUM(file_size) as total_size
                FROM encrypted_files
                WHERE created_at >= CURRENT_DATE - INTERVAL '30 days'
            ");

            if ($fileStats) {
                $stats['total_encrypted_files'] = $fileStats['total_files'];
                $stats['total_encrypted_size'] = $fileStats['total_size'];
            }

            // Get key rotation info
            $keyInfo = $this->db->fetchOne("
                SELECT created_at
                FROM encryption_keys
                WHERE is_active = true
                ORDER BY version DESC
                LIMIT 1
            ");

            if ($keyInfo) {
                $stats['last_key_rotation'] = $keyInfo['created_at'];
            }

            return $stats;

        } catch (\Exception $e) {
            $this->logger->warning('Failed to get encryption stats: ' . $e->getMessage());
            return ['error' => 'Failed to retrieve encryption statistics'];
        }
    }

    /**
     * Get encryption configuration
     */
    public function getConfig()
    {
        return $this->config;
    }

    /**
     * Update encryption configuration
     */
    public function updateConfig($newConfig)
    {
        $oldConfig = $this->config;
        $this->config = array_merge($this->config, $newConfig);

        // Audit configuration change
        $this->auditLogger->log('encryption_config_updated', 'security', [
            'old_config' => $oldConfig,
            'new_config' => $this->config,
            'changes' => array_diff_assoc($newConfig, $oldConfig)
        ]);

        return $this->config;
    }

    /**
     * Get encryption info for debugging
     */
    public function getInfo()
    {
        return [
            'current_key_version' => $this->keyVersion,
            'primary_algorithm' => $this->config['algorithms']['primary'],
            'key_hash' => hash('sha256', $this->currentKey),
            'iv_length' => $this->config['security']['iv_length'],
            'tag_length' => $this->config['security']['tag_length'],
            'database_encryption_enabled' => $this->config['database_encryption']['enabled'],
            'api_encryption_enabled' => $this->config['api_encryption']['enabled'],
            'file_encryption_enabled' => $this->config['file_encryption']['enabled'],
            'auto_rotation_enabled' => $this->config['key_management']['auto_rotation'],
            'rotation_days' => $this->config['key_management']['rotation_days']
        ];
    }

    /**
     * Rotate encryption key (re-encrypt all data with new key)
     */
    public function rotateKey($newKey = null)
    {
        if (!$newKey) {
            $newKey = bin2hex(random_bytes(32));
        }

        $oldKey = $this->key;
        $this->key = substr(hash('sha256', $newKey, true), 0, 32);

        // Update environment variable
        putenv("ENCRYPTION_KEY=$newKey");

        return [
            'old_key_hash' => hash('sha256', $oldKey),
            'new_key_hash' => hash('sha256', $this->key),
            'success' => true
        ];
    }

}
