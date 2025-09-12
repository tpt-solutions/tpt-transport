<?php
namespace TPT\Core\Session;

use Redis;
use RedisException;
use SessionHandlerInterface;

/**
 * Redis Session Handler
 * Stores PHP sessions in Redis for better performance and scalability
 */
class RedisSessionHandler implements SessionHandlerInterface
{
    private $redis;
    private $prefix;
    private $ttl;

    public function __construct($host = 'localhost', $port = 6379, $password = null, $database = 0)
    {
        $this->redis = new Redis();
        $this->prefix = 'tpt:sessions:';
        $this->ttl = ini_get('session.gc_maxlifetime') ?: 1440; // 24 minutes default

        try {
            $this->redis->connect($host, $port);
            if ($password) {
                $this->redis->auth($password);
            }
            $this->redis->select($database);
            
            // Test connection
            $this->redis->ping();
            
        } catch (RedisException $e) {
            error_log('Redis session handler connection failed: ' . $e->getMessage());
            throw new \Exception('Failed to initialize Redis session handler');
        }
    }

    /**
     * Open session
     */
    public function open($savePath, $sessionName): bool
    {
        return true; // Redis connection already established in constructor
    }

    /**
     * Close session
     */
    public function close(): bool
    {
        try {
            $this->redis->close();
            return true;
        } catch (RedisException $e) {
            error_log('Redis session close error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Read session data
     */
    public function read($id): string
    {
        try {
            $data = $this->redis->get($this->prefix . $id);
            return $data !== false ? $data : '';
        } catch (RedisException $e) {
            error_log('Redis session read error: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Write session data
     */
    public function write($id, $data): bool
    {
        try {
            return $this->redis->setex($this->prefix . $id, $this->ttl, $data);
        } catch (RedisException $e) {
            error_log('Redis session write error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Destroy session
     */
    public function destroy($id): bool
    {
        try {
            return $this->redis->del($this->prefix . $id) > 0;
        } catch (RedisException $e) {
            error_log('Redis session destroy error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Garbage collection
     */
    public function gc($maxlifetime): int
    {
        // Redis handles expiration automatically with setex
        return 0;
    }

    /**
     * Update session TTL
     */
    public function updateTtl($id, $ttl = null): bool
    {
        $ttl = $ttl ?? $this->ttl;
        try {
            return $this->redis->expire($this->prefix . $id, $ttl);
        } catch (RedisException $e) {
            error_log('Redis session update TTL error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get session TTL
     */
    public function getTtl($id): int
    {
        try {
            return $this->redis->ttl($this->prefix . $id);
        } catch (RedisException $e) {
            error_log('Redis session get TTL error: ' . $e->getMessage());
            return -1;
        }
    }

    /**
     * Get session statistics
     */
    public function getStats(): array
    {
        try {
            $info = $this->redis->info();
            return [
                'connected_clients' => $info['connected_clients'] ?? 0,
                'used_memory' => $info['used_memory'] ?? 0,
                'used_memory_human' => $info['used_memory_human'] ?? '0B',
                'total_commands_processed' => $info['total_commands_processed'] ?? 0,
                'keyspace_hits' => $info['keyspace_hits'] ?? 0,
                'keyspace_misses' => $info['keyspace_misses'] ?? 0
            ];
        } catch (RedisException $e) {
            error_log('Redis session stats error: ' . $e->getMessage());
            return [];
        }
    }
}