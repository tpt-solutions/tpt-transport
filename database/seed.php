<?php
/**
 * Database Seeder
 * Populates database with test data
 */

require_once __DIR__ . '/../backend/config/config.php';
require_once __DIR__ . '/../backend/src/autoload.php';

use TPT\Core\Database;
use TPT\Models\User;

try {
    $db = Database::getInstance();

    echo "Starting database seeding...\n";

    // Seed roles
    seedRoles($db);
    echo "✓ Roles seeded\n";

    // Seed permissions
    seedPermissions($db);
    echo "✓ Permissions seeded\n";

    // Seed role permissions
    seedRolePermissions($db);
    echo "✓ Role permissions seeded\n";

    // Seed transport providers
    seedTransportProviders($db);
    echo "✓ Transport providers seeded\n";

    // Seed users
    seedUsers($db);
    echo "✓ Users seeded\n";

    // Seed user roles
    seedUserRoles($db);
    echo "✓ User roles seeded\n";

    // Seed routes
    seedRoutes($db);
    echo "✓ Routes seeded\n";

    // Seed fare schemes
    seedFareSchemes($db);
    echo "✓ Fare schemes seeded\n";

    echo "\nDatabase seeding completed successfully!\n";

} catch (Exception $e) {
    echo "Error seeding database: " . $e->getMessage() . "\n";
    exit(1);
}

function seedRoles($db)
{
    $roles = [
        ['name' => 'admin', 'description' => 'System Administrator', 'is_system_role' => true],
        ['name' => 'transport_operator', 'description' => 'Transport Provider Operator', 'is_system_role' => true],
        ['name' => 'driver', 'description' => 'Transport Driver', 'is_system_role' => true],
        ['name' => 'passenger', 'description' => 'Regular Passenger', 'is_system_role' => true],
        ['name' => 'family_admin', 'description' => 'Family Account Administrator', 'is_system_role' => false],
        ['name' => 'corporate_admin', 'description' => 'Corporate Account Administrator', 'is_system_role' => false],
    ];

    foreach ($roles as $role) {
        $db->insert('roles', $role);
    }
}

function seedPermissions($db)
{
    $permissions = [
        // User management
        ['name' => 'users.view', 'description' => 'View user profiles', 'resource' => 'users', 'action' => 'view'],
        ['name' => 'users.create', 'description' => 'Create new users', 'resource' => 'users', 'action' => 'create'],
        ['name' => 'users.edit', 'description' => 'Edit user profiles', 'resource' => 'users', 'action' => 'edit'],
        ['name' => 'users.delete', 'description' => 'Delete users', 'resource' => 'users', 'action' => 'delete'],

        // Trip management
        ['name' => 'trips.view', 'description' => 'View trip data', 'resource' => 'trips', 'action' => 'view'],
        ['name' => 'trips.create', 'description' => 'Create trips', 'resource' => 'trips', 'action' => 'create'],
        ['name' => 'trips.edit', 'description' => 'Edit trip data', 'resource' => 'trips', 'action' => 'edit'],

        // Payment management
        ['name' => 'payments.view', 'description' => 'View payment data', 'resource' => 'payments', 'action' => 'view'],
        ['name' => 'payments.process', 'description' => 'Process payments', 'resource' => 'payments', 'action' => 'process'],
        ['name' => 'payments.refund', 'description' => 'Process refunds', 'resource' => 'payments', 'action' => 'refund'],

        // Transport management
        ['name' => 'transport.view', 'description' => 'View transport data', 'resource' => 'transport', 'action' => 'view'],
        ['name' => 'transport.edit', 'description' => 'Edit transport data', 'resource' => 'transport', 'action' => 'edit'],
        ['name' => 'transport.manage', 'description' => 'Manage transport operations', 'resource' => 'transport', 'action' => 'manage'],

        // Analytics
        ['name' => 'analytics.view', 'description' => 'View analytics data', 'resource' => 'analytics', 'action' => 'view'],
        ['name' => 'analytics.export', 'description' => 'Export analytics data', 'resource' => 'analytics', 'action' => 'export'],

        // System administration
        ['name' => 'system.admin', 'description' => 'System administration', 'resource' => 'system', 'action' => 'admin'],
        ['name' => 'system.config', 'description' => 'System configuration', 'resource' => 'system', 'action' => 'config'],
    ];

    foreach ($permissions as $permission) {
        $db->insert('permissions', $permission);
    }
}

function seedRolePermissions($db)
{
    // Admin gets all permissions
    $adminRole = $db->fetchOne("SELECT id FROM roles WHERE name = 'admin'");
    $permissions = $db->fetchAll("SELECT id FROM permissions");

    foreach ($permissions as $permission) {
        $db->insert('role_permissions', [
            'role_id' => $adminRole['id'],
            'permission_id' => $permission['id']
        ]);
    }

    // Transport operator permissions
    $operatorRole = $db->fetchOne("SELECT id FROM roles WHERE name = 'transport_operator'");
    $operatorPermissions = ['transport.view', 'transport.edit', 'transport.manage', 'trips.view', 'analytics.view'];

    foreach ($operatorPermissions as $permName) {
        $permission = $db->fetchOne("SELECT id FROM permissions WHERE name = ?", [$permName]);
        if ($permission) {
            $db->insert('role_permissions', [
                'role_id' => $operatorRole['id'],
                'permission_id' => $permission['id']
            ]);
        }
    }

    // Driver permissions
    $driverRole = $db->fetchOne("SELECT id FROM roles WHERE name = 'driver'");
    $driverPermissions = ['trips.view', 'trips.create', 'trips.edit'];

    foreach ($driverPermissions as $permName) {
        $permission = $db->fetchOne("SELECT id FROM permissions WHERE name = ?", [$permName]);
        if ($permission) {
            $db->insert('role_permissions', [
                'role_id' => $driverRole['id'],
                'permission_id' => $permission['id']
            ]);
        }
    }

    // Passenger permissions
    $passengerRole = $db->fetchOne("SELECT id FROM roles WHERE name = 'passenger'");
    $passengerPermissions = ['trips.view', 'trips.create', 'payments.view'];

    foreach ($passengerPermissions as $permName) {
        $permission = $db->fetchOne("SELECT id FROM permissions WHERE name = ?", [$permName]);
        if ($permission) {
            $db->insert('role_permissions', [
                'role_id' => $passengerRole['id'],
                'permission_id' => $permission['id']
            ]);
        }
    }
}

function seedTransportProviders($db)
{
    $providers = [
        [
            'name' => 'City Bus Network',
            'code' => 'CBN',
            'type' => 'bus',
            'website' => 'https://citybus.example.com',
            'contact_email' => 'info@citybus.example.com',
            'contact_phone' => '+1-555-0101',
            'is_active' => true
        ],
        [
            'name' => 'Metro Rail System',
            'code' => 'MRS',
            'type' => 'metro',
            'website' => 'https://metro.example.com',
            'contact_email' => 'info@metro.example.com',
            'contact_phone' => '+1-555-0102',
            'is_active' => true
        ],
        [
            'name' => 'Ferry Services Ltd',
            'code' => 'FSL',
            'type' => 'ferry',
            'website' => 'https://ferry.example.com',
            'contact_email' => 'info@ferry.example.com',
            'contact_phone' => '+1-555-0103',
            'is_active' => true
        ]
    ];

    foreach ($providers as $provider) {
        $db->insert('transport_providers', $provider);
    }
}

function seedUsers($db)
{
    $users = [
        [
            'email' => 'admin@tpt.com',
            'password_hash' => password_hash('admin123', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]),
            'first_name' => 'System',
            'last_name' => 'Administrator',
            'phone' => '+1-555-0001',
            'is_active' => true,
            'email_verified' => true,
            'phone_verified' => true
        ],
        [
            'email' => 'operator@tpt.com',
            'password_hash' => password_hash('operator123', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]),
            'first_name' => 'Transport',
            'last_name' => 'Operator',
            'phone' => '+1-555-0002',
            'is_active' => true,
            'email_verified' => true,
            'phone_verified' => true
        ],
        [
            'email' => 'driver@tpt.com',
            'password_hash' => password_hash('driver123', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]),
            'first_name' => 'John',
            'last_name' => 'Driver',
            'phone' => '+1-555-0003',
            'is_active' => true,
            'email_verified' => true,
            'phone_verified' => true
        ],
        [
            'email' => 'passenger@tpt.com',
            'password_hash' => password_hash('passenger123', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]),
            'first_name' => 'Jane',
            'last_name' => 'Passenger',
            'phone' => '+1-555-0004',
            'is_active' => true,
            'email_verified' => true,
            'phone_verified' => true
        ]
    ];

    foreach ($users as $user) {
        $db->insert('users', $user);
    }
}

function seedUserRoles($db)
{
    $userRoles = [
        ['email' => 'admin@tpt.com', 'role' => 'admin'],
        ['email' => 'operator@tpt.com', 'role' => 'transport_operator'],
        ['email' => 'driver@tpt.com', 'role' => 'driver'],
        ['email' => 'passenger@tpt.com', 'role' => 'passenger']
    ];

    foreach ($userRoles as $userRole) {
        $user = $db->fetchOne("SELECT id FROM users WHERE email = ?", [$userRole['email']]);
        $role = $db->fetchOne("SELECT id FROM roles WHERE name = ?", [$userRole['role']]);

        if ($user && $role) {
            $db->insert('user_roles', [
                'user_id' => $user['id'],
                'role_id' => $role['id']
            ]);
        }
    }
}

function seedRoutes($db)
{
    $busProvider = $db->fetchOne("SELECT id FROM transport_providers WHERE code = 'CBN'");
    $metroProvider = $db->fetchOne("SELECT id FROM transport_providers WHERE code = 'MRS'");

    $routes = [
        [
            'provider_id' => $busProvider['id'],
            'route_code' => 'R1',
            'name' => 'Downtown Express',
            'description' => 'Express route from downtown to airport',
            'start_location' => 'Downtown Terminal',
            'end_location' => 'Airport Terminal',
            'distance_km' => 25.5,
            'estimated_duration_minutes' => 45,
            'is_active' => true
        ],
        [
            'provider_id' => $busProvider['id'],
            'route_code' => 'R2',
            'name' => 'Harbor Line',
            'description' => 'Coastal route along the harbor',
            'start_location' => 'North Harbor',
            'end_location' => 'South Harbor',
            'distance_km' => 15.2,
            'estimated_duration_minutes' => 35,
            'is_active' => true
        ],
        [
            'provider_id' => $metroProvider['id'],
            'route_code' => 'M1',
            'name' => 'Red Line',
            'description' => 'Main metro line through city center',
            'start_location' => 'North Station',
            'end_location' => 'South Station',
            'distance_km' => 12.8,
            'estimated_duration_minutes' => 25,
            'is_active' => true
        ]
    ];

    foreach ($routes as $route) {
        $db->insert('routes', $route);
    }
}

function seedFareSchemes($db)
{
    $schemes = [
        [
            'name' => 'Standard Adult Fare',
            'description' => 'Regular fare for adult passengers',
            'is_global' => true,
            'is_active' => true
        ],
        [
            'name' => 'Student Discount',
            'description' => 'Reduced fare for students',
            'is_global' => true,
            'is_active' => true
        ],
        [
            'name' => 'Senior Citizen',
            'description' => 'Reduced fare for seniors (65+)',
            'is_global' => true,
            'is_active' => true
        ]
    ];

    foreach ($schemes as $scheme) {
        $db->insert('fare_schemes', $scheme);
    }
}
?>
