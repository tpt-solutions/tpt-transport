<?php
/**
 * Database Seeder
 * Populates database with test data
 */

// Locate the backend: repo layout (database/ beside backend/) or the container layout (backend copied to /var/www/html)
$backendRoot = null;
foreach ([__DIR__ . '/../backend', '/var/www/html'] as $candidate) {
    if (file_exists($candidate . '/config/config.php')) {
        $backendRoot = $candidate;
        break;
    }
}
if ($backendRoot === null) {
    fwrite(STDERR, "Cannot find backend/config/config.php
");
    exit(1);
}

require_once $backendRoot . '/config/config.php';
require_once $backendRoot . '/src/autoload.php';

use TPT\Core\Database;
use TPT\Models\User;

try {
    $db = Database::getInstance();

    // The seed is first-run only: its inserts are not idempotent (roles and permissions are unique by name).
    // Re-running after a successful seed is a no-op, so `make seed` can be repeated safely.
    $alreadySeeded = $db->fetchOne("SELECT 1 FROM roles WHERE name = 'admin'");
    if ($alreadySeeded) {
        echo "Database already seeded (role 'admin' exists); nothing to do.\n";
        exit(0);
    }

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

    // Group and payment grants. The 2025_10_03 migration runs before this seed on a fresh database,
    // when the roles it grants to do not exist yet, so its grants matched nothing. Apply them now.
    require_once __DIR__ . '/migrations/2025_10_03_000000_seed_missing_permissions.php';
    (new SeedMissingPermissions())->up();
    echo "✓ Group and payment grants applied\n";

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

    // Seed cities
    seedCities($db);
    echo "✓ Cities seeded\n";

    // Seed city configurations
    seedCityConfigurations($db);
    echo "✓ City configurations seeded\n";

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

function seedCities($db)
{
    $cities = [
        [
            'name' => 'New York City',
            'code' => 'NYC',
            'country' => 'United States',
            'state_province' => 'New York',
            'timezone' => 'America/New_York',
            'currency' => 'USD',
            'population' => 8500000,
            'area_sq_km' => 783.8,
            'is_active' => true,
            'center_point' => 'POINT(-74.0060 40.7128)',
            'metadata' => json_encode([
                'mayor' => 'Eric Adams',
                'website' => 'https://www.nyc.gov',
                'transport_authority' => 'MTA'
            ])
        ],
        [
            'name' => 'London',
            'code' => 'LON',
            'country' => 'United Kingdom',
            'state_province' => 'England',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'population' => 9000000,
            'area_sq_km' => 1572,
            'is_active' => true,
            'center_point' => 'POINT(-0.1278 51.5074)',
            'metadata' => json_encode([
                'mayor' => 'Sadiq Khan',
                'website' => 'https://www.london.gov.uk',
                'transport_authority' => 'TfL'
            ])
        ],
        [
            'name' => 'Tokyo',
            'code' => 'TOK',
            'country' => 'Japan',
            'state_province' => 'Tokyo',
            'timezone' => 'Asia/Tokyo',
            'currency' => 'JPY',
            'population' => 14000000,
            'area_sq_km' => 2194,
            'is_active' => true,
            'center_point' => 'POINT(139.6917 35.6895)',
            'metadata' => json_encode([
                'governor' => 'Yuriko Koike',
                'website' => 'https://www.metro.tokyo.lg.jp',
                'transport_authority' => 'Tokyo Metro'
            ])
        ],
        [
            'name' => 'Sydney',
            'code' => 'SYD',
            'country' => 'Australia',
            'state_province' => 'New South Wales',
            'timezone' => 'Australia/Sydney',
            'currency' => 'AUD',
            'population' => 5300000,
            'area_sq_km' => 12368,
            'is_active' => true,
            'center_point' => 'POINT(151.2093 -33.8688)',
            'metadata' => json_encode([
                'lord_mayor' => 'Clover Moore',
                'website' => 'https://www.sydney.nsw.gov.au',
                'transport_authority' => 'Transport for NSW'
            ])
        ]
    ];

    foreach ($cities as $city) {
        $db->insert('cities', $city);
    }
}

function seedCityConfigurations($db)
{
    $cities = $db->fetchAll("SELECT id, code FROM cities");

    foreach ($cities as $city) {
        $cityId = $city['id'];
        $cityCode = $city['code'];

        // Base configurations for each city
        $baseConfigs = [
            [
                'city_id' => $cityId,
                'config_key' => 'max_trip_distance_km',
                'config_value' => json_encode(50),
                'config_type' => 'limit',
                'is_active' => true,
                'description' => 'Maximum allowed trip distance in kilometers'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'max_trip_duration_minutes',
                'config_value' => json_encode(180),
                'config_type' => 'limit',
                'is_active' => true,
                'description' => 'Maximum allowed trip duration in minutes'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_night_surcharge',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable night time surcharge'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_weekend_surcharge',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable weekend surcharge'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_peak_surcharge',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable peak hour surcharge'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'night_surcharge_start',
                'config_value' => json_encode('22:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Night surcharge start time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'night_surcharge_end',
                'config_value' => json_encode('06:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Night surcharge end time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'peak_hours_morning_start',
                'config_value' => json_encode('07:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Morning peak hours start time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'peak_hours_morning_end',
                'config_value' => json_encode('09:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Morning peak hours end time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'peak_hours_evening_start',
                'config_value' => json_encode('17:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Evening peak hours start time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'peak_hours_evening_end',
                'config_value' => json_encode('19:00'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Evening peak hours end time'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_group_discounts',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable group/family discounts'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_student_discounts',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable student discounts'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_senior_discounts',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable senior citizen discounts'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'max_group_size',
                'config_value' => json_encode(8),
                'config_type' => 'limit',
                'is_active' => true,
                'description' => 'Maximum group size for discounts'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_crowdsourced_data',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable crowdsourced transport data collection'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_real_time_tracking',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable real-time vehicle tracking'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_qr_payments',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable QR code payments'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'enable_contactless_payments',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable contactless/NFC payments'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'support_multi_language',
                'config_value' => json_encode(true),
                'config_type' => 'feature_flag',
                'is_active' => true,
                'description' => 'Enable multi-language support'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'default_language',
                'config_value' => json_encode('en'),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'Default language for the city'
            ],
            [
                'city_id' => $cityId,
                'config_key' => 'supported_languages',
                'config_value' => json_encode(['en', 'es', 'fr', 'de', 'it', 'pt', 'zh', 'ja', 'ko', 'ar', 'hi']),
                'config_type' => 'setting',
                'is_active' => true,
                'description' => 'List of supported languages'
            ]
        ];

        // City-specific configurations
        $citySpecificConfigs = [];

        switch ($cityCode) {
            case 'NYC':
                $citySpecificConfigs = [
                    [
                        'city_id' => $cityId,
                        'config_key' => 'subway_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable MTA subway integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'bike_share_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Citi Bike integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'traffic_congestion_surcharge',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Manhattan congestion surcharge'
                    ]
                ];
                break;

            case 'LON':
                $citySpecificConfigs = [
                    [
                        'city_id' => $cityId,
                        'config_key' => 'oyster_card_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Oyster card integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'congestion_charge_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable congestion charge integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'ultra_low_emission_zone',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable ULEZ integration'
                    ]
                ];
                break;

            case 'TOK':
                $citySpecificConfigs = [
                    [
                        'city_id' => $cityId,
                        'config_key' => 'ic_card_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable IC card (Suica/Pasmo) integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'shinkansen_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Shinkansen bullet train integration'
                    ]
                ];
                break;

            case 'SYD':
                $citySpecificConfigs = [
                    [
                        'city_id' => $cityId,
                        'config_key' => 'opal_card_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Opal card integration'
                    ],
                    [
                        'city_id' => $cityId,
                        'config_key' => 'ferry_integration',
                        'config_value' => json_encode(true),
                        'config_type' => 'feature_flag',
                        'is_active' => true,
                        'description' => 'Enable Sydney Ferries integration'
                    ]
                ];
                break;
        }

        // Insert all configurations
        $allConfigs = array_merge($baseConfigs, $citySpecificConfigs);

        foreach ($allConfigs as $config) {
            $db->insert('city_configurations', $config);
        }
    }
}
?>
