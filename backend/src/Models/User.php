<?php
namespace TPT\Models;

use TPT\Core\Model;
use TPT\Core\Encryption;

/**
 * User Model
 * Handles user data operations with encryption for sensitive data
 */
class User extends Model
{
    protected $table = 'users';
    protected $fillable = [
        'email',
        'phone_lookup_hash', // computed in create()/update(); never taken from input
        'password_hash',
        'first_name',
        'last_name',
        'phone',
        'date_of_birth',
        'profile_image_url'
    ];
    protected $hidden = [
        'password_hash'
    ];
    protected $casts = [
        'is_active' => 'boolean',
        'email_verified' => 'boolean',
        'phone_verified' => 'boolean',
        // date_of_birth is encrypted (TEXT column), so it is not cast here; see castAttribute()
        'last_login_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    // Fields that should be encrypted
    protected $encryptedFields = [
        'phone',
        'date_of_birth'
    ];

    private $encryption;

    /**
     * Constructor with encryption initialization
     */
    public function __construct($db = null)
    {
        parent::__construct($db);
        $this->encryption = new Encryption();
    }

    /**
     * Encrypted fields arrive from the database as ciphertext. Casting them
     * (e.g. 'datetime') would try to parse the ciphertext, so they are left
     * untouched during hydration and decrypted afterwards.
     */
    protected function castAttribute($key, $value)
    {
        if (in_array($key, $this->encryptedFields, true)) {
            return $value;
        }

        return parent::castAttribute($key, $value);
    }

    /**
     * Decrypt the encrypted attributes of a hydrated User (or a plain row array).
     * Model::find/findOneBy/findBy return User instances, not arrays, so the
     * decryption has to operate on the instance's attributes.
     */
    private function decryptRecord($record)
    {
        if ($record instanceof Model) {
            foreach ($this->encryptedFields as $field) {
                if (isset($record->$field) && $record->$field !== null && $record->$field !== '') {
                    $record->$field = $this->encryption->decryptFields(
                        [$field => $record->$field],
                        [$field]
                    )[$field];
                }
            }
            return $record;
        }

        if (is_array($record)) {
            return $this->encryption->decryptFields($record, $this->encryptedFields);
        }

        return $record;
    }

    /**
     * Set phone_lookup_hash from a plain phone in $data (overrides anything the caller sent)
     */
    private function withPhoneLookupHash($data)
    {
        if (array_key_exists('phone', $data)) {
            $data['phone_lookup_hash'] = \TPT\Core\PhoneLookup::hash($data['phone']);
        }
        return $data;
    }

    /**
     * Override create method to encrypt sensitive fields
     */
    public function create($data)
    {
        // Lookup hash first, from the plain number; then encrypt the number itself
        $data = $this->withPhoneLookupHash($data);
        $data = $this->encryption->encryptFields($data, $this->encryptedFields);

        return parent::create($data);
    }

    /**
     * Override update method to encrypt sensitive fields
     */
    public function update($id, $data)
    {
        $data = $this->withPhoneLookupHash($data);
        $data = $this->encryption->encryptFields($data, $this->encryptedFields);

        return parent::update($id, $data);
    }

    /**
     * Override find method to decrypt sensitive fields
     */
    public function find($id)
    {
        $result = parent::find($id);

        return $result ? $this->decryptRecord($result) : $result;
    }

    /**
     * Override findOneBy method to decrypt sensitive fields
     */
    public function findOneBy($conditions, $params = [])
    {
        $result = parent::findOneBy($conditions, $params);

        return $result ? $this->decryptRecord($result) : $result;
    }

    /**
     * Override findBy method to decrypt sensitive fields
     */
    public function findBy($conditions, $params = [])
    {
        $results = parent::findBy($conditions, $params);

        foreach ($results as $i => $result) {
            $results[$i] = $this->decryptRecord($result);
        }

        return $results;
    }

    /**
     * Override toArray method to decrypt sensitive fields
     */
    public function toArray()
    {
        // Attributes are already decrypted by find/findOneBy/findBy
        return parent::toArray();
    }

    /**
     * Get user's full name
     */
    public function getFullNameAttribute()
    {
        return trim($this->first_name . ' ' . $this->last_name);
    }

    /**
     * Get user's age
     */
    public function getAgeAttribute()
    {
        if (!$this->date_of_birth) {
            return null;
        }

        $dob = $this->date_of_birth instanceof \DateTimeInterface
            ? $this->date_of_birth
            : new \DateTime((string) $this->date_of_birth);
        $now = new \DateTime();
        $diff = $now->diff($dob);
        return $diff->y;
    }

    /**
     * Check if user is active
     */
    public function isActive()
    {
        return $this->is_active;
    }

    /**
     * Check if email is verified
     */
    public function isEmailVerified()
    {
        return $this->email_verified;
    }

    /**
     * Check if phone is verified
     */
    public function isPhoneVerified()
    {
        return $this->phone_verified;
    }

    /**
     * Get user's groups
     */
    public function getGroups($userId = null)
    {
        $userId = $userId ?: $this->id;
        return $this->db->fetchAll("
            SELECT g.* FROM groups g
            JOIN group_members gm ON g.id = gm.group_id
            WHERE gm.user_id = ?
        ", [$userId]);
    }

    /**
     * Get user's balance
     */
    public function getBalance($userId = null, $currency = 'USD')
    {
        // Callers pass the user id; a fresh model has no $this->id
        $userId = $userId ?: $this->id;
        $balance = $this->db->fetchOne("
            SELECT * FROM balances
            WHERE user_id = ? AND currency = ?
        ", [$userId, $currency]);

        return $balance ?: ['amount' => 0, 'available_amount' => 0];
    }

    /**
     * Get user's trips
     */
    public function getTrips($limit = 50, $offset = 0)
    {
        return $this->db->fetchAll("
            SELECT * FROM trips
            WHERE user_id = ?
            ORDER BY created_at DESC
            LIMIT ? OFFSET ?
        ", [$this->id, $limit, $offset]);
    }

    /**
     * Get user's roles
     */
    public function getRoles($userId = null)
    {
        return $this->db->fetchAll("
            SELECT r.* FROM roles r
            JOIN user_roles ur ON r.id = ur.role_id
            WHERE ur.user_id = ?
        ", [$userId ?: $this->id]);
    }

    /**
     * Get user's permissions
     */
    public function getPermissions($userId = null)
    {
        return $this->db->fetchAll("
            SELECT DISTINCT p.* FROM permissions p
            JOIN role_permissions rp ON p.id = rp.permission_id
            JOIN user_roles ur ON rp.role_id = ur.role_id
            WHERE ur.user_id = ?
        ", [$userId ?: $this->id]);
    }

    /**
     * Check if user has specific role. Callers pass the user id first; a fresh model has no $this->id.
     */
    public function hasRole($userId, $roleName)
    {
        $roles = array_column($this->getRoles($userId), 'name');
        return in_array($roleName, $roles);
    }

    /**
     * Check if user has specific permission. Callers pass the user id first.
     * Delegates to RBAC::hasPermission, the single implementation.
     */
    public function hasPermission($userId, $permissionName)
    {
        return (new \TPT\Core\RBAC($this->db))->hasPermission($userId ?: $this->id, $permissionName);
    }

    /**
     * Update last login
     */
    public function updateLastLogin()
    {
        $this->db->update(
            'users',
            ['last_login_at' => date('c')],
            'id = ?',
            [$this->id]
        );
    }

    /**
     * Verify password
     */
    public function verifyPassword($password)
    {
        return password_verify($password, $this->password_hash);
    }

    /**
     * Set new password
     */
    public function setPassword($password)
    {
        $this->password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
        return $this;
    }

    /**
     * Find user by email
     */
    public static function findByEmail($email)
    {
        $instance = new static();
        return $instance->findOneBy(['email' => $email]);
    }

    /**
     * Find active users
     */
    public static function findActive()
    {
        $instance = new static();
        return $instance->findBy(['is_active' => true]);
    }

    /**
     * Create user with validation
     */
    public static function createUser($data)
    {
        // Validate required fields
        $required = ['email', 'password', 'first_name', 'last_name'];
        foreach ($required as $field) {
            if (empty($data[$field])) {
                throw new \Exception("Field '{$field}' is required");
            }
        }

        // Check if email already exists
        if (self::findByEmail($data['email'])) {
            throw new \Exception("Email already exists");
        }

        // Hash password
        $data['password_hash'] = password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
        unset($data['password']);

        // Create user
        $instance = new static();
        return $instance->create($data);
    }
}
?>
