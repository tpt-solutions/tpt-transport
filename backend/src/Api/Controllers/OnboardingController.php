<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;

/**
 * Onboarding Controller
 * Handles user onboarding flow and preferences setup
 */
class OnboardingController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Get user's onboarding status
     */
    public function getOnboardingStatus(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        try {
            $onboarding = $this->db->fetchOne("
                SELECT * FROM user_onboarding
                WHERE user_id = ?
            ", [$userId]);

            if (!$onboarding) {
                // Create initial onboarding record
                $onboarding = [
                    'user_id' => $userId,
                    'current_step' => 'welcome',
                    'completed_steps' => '[]',
                    'is_completed' => false,
                    'started_at' => date('c'),
                    'last_updated' => date('c')
                ];

                $this->db->insert('user_onboarding', $onboarding);
            }

            return Response::success([
                'onboarding' => $onboarding,
                'next_steps' => $this->getNextSteps($onboarding)
            ], 'Onboarding status retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get onboarding status: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update onboarding progress
     */
    public function updateOnboardingProgress(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $validation = $request->validate([
            'current_step' => 'required|string',
            'completed_steps' => 'array',
            'step_data' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $currentStep = $request->input('current_step');
            $completedSteps = $request->input('completed_steps', []);
            $stepData = $request->input('step_data', []);

            // Update onboarding record
            $updateData = [
                'current_step' => $currentStep,
                'completed_steps' => json_encode($completedSteps),
                'last_updated' => date('c')
            ];

            // Check if all steps are completed
            $allSteps = ['welcome', 'profile_setup', 'preferences', 'payment_setup', 'location_permissions', 'tutorial'];
            $isCompleted = count($completedSteps) >= count($allSteps);

            if ($isCompleted) {
                $updateData['is_completed'] = true;
                $updateData['completed_at'] = date('c');
            }

            $this->db->update('user_onboarding',
                $updateData,
                'user_id = ?',
                [$userId]
            );

            // Process step-specific data
            $this->processStepData($userId, $currentStep, $stepData);

            return Response::success([
                'current_step' => $currentStep,
                'completed_steps' => $completedSteps,
                'is_completed' => $isCompleted,
                'next_steps' => $this->getNextSteps($updateData)
            ], 'Onboarding progress updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update onboarding progress: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Skip onboarding
     */
    public function skipOnboarding(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        try {
            $this->db->update('user_onboarding', [
                'is_completed' => true,
                'skipped' => true,
                'completed_at' => date('c'),
                'last_updated' => date('c')
            ], 'user_id = ?', [$userId]);

            return Response::success([
                'status' => 'skipped'
            ], 'Onboarding skipped successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to skip onboarding: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get onboarding content for a specific step
     */
    public function getOnboardingStep(Request $request, $step)
    {
        try {
            $stepContent = $this->getStepContent($step);

            if (!$stepContent) {
                return Response::error('Step not found', 404);
            }

            return Response::success([
                'step' => $step,
                'content' => $stepContent
            ], 'Step content retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get step content: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get user preferences
     */
    public function getUserPreferences(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        try {
            $preferences = $this->db->fetchOne("
                SELECT * FROM user_preferences
                WHERE user_id = ?
            ", [$userId]);

            if (!$preferences) {
                // Create default preferences
                $preferences = $this->createDefaultPreferences($userId);
            }

            return Response::success([
                'preferences' => $preferences
            ], 'User preferences retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get user preferences: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update user preferences
     */
    public function updateUserPreferences(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $validation = $request->validate([
            'theme' => 'in:light,dark,system',
            'language' => 'string|max:10',
            'currency' => 'string|max:3',
            'notifications' => 'array',
            'privacy' => 'array',
            'accessibility' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $preferences = [
                'user_id' => $userId,
                'theme' => $request->input('theme', 'system'),
                'language' => $request->input('language', 'en'),
                'currency' => $request->input('currency', 'USD'),
                'notifications' => json_encode($request->input('notifications', [])),
                'privacy' => json_encode($request->input('privacy', [])),
                'accessibility' => json_encode($request->input('accessibility', [])),
                'updated_at' => date('c')
            ];

            // Check if preferences exist
            $existing = $this->db->fetchOne("
                SELECT id FROM user_preferences WHERE user_id = ?
            ", [$userId]);

            if ($existing) {
                $this->db->update('user_preferences', $preferences, 'user_id = ?', [$userId]);
            } else {
                $this->db->insert('user_preferences', $preferences);
            }

            return Response::success([
                'preferences' => $preferences
            ], 'User preferences updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update user preferences: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get available languages
     */
    public function getAvailableLanguages(Request $request)
    {
        $languages = [
            ['code' => 'en', 'name' => 'English', 'native_name' => 'English'],
            ['code' => 'es', 'name' => 'Spanish', 'native_name' => 'Español'],
            ['code' => 'fr', 'name' => 'French', 'native_name' => 'Français'],
            ['code' => 'de', 'name' => 'German', 'native_name' => 'Deutsch'],
            ['code' => 'it', 'name' => 'Italian', 'native_name' => 'Italiano'],
            ['code' => 'pt', 'name' => 'Portuguese', 'native_name' => 'Português'],
            ['code' => 'ru', 'name' => 'Russian', 'native_name' => 'Русский'],
            ['code' => 'ja', 'name' => 'Japanese', 'native_name' => '日本語'],
            ['code' => 'ko', 'name' => 'Korean', 'native_name' => '한국어'],
            ['code' => 'zh', 'name' => 'Chinese', 'native_name' => '中文']
        ];

        return Response::success([
            'languages' => $languages
        ], 'Available languages retrieved successfully');
    }

    /**
     * Get onboarding analytics
     */
    public function getOnboardingAnalytics(Request $request)
    {
        try {
            $analytics = $this->db->fetchOne("
                SELECT
                    COUNT(*) as total_users,
                    COUNT(CASE WHEN is_completed THEN 1 END) as completed_users,
                    COUNT(CASE WHEN skipped THEN 1 END) as skipped_users,
                    AVG(EXTRACT(EPOCH FROM (completed_at - started_at))/60) as avg_completion_time_minutes,
                    COUNT(CASE WHEN current_step = 'welcome' THEN 1 END) as users_at_welcome,
                    COUNT(CASE WHEN current_step = 'profile_setup' THEN 1 END) as users_at_profile,
                    COUNT(CASE WHEN current_step = 'preferences' THEN 1 END) as users_at_preferences,
                    COUNT(CASE WHEN current_step = 'payment_setup' THEN 1 END) as users_at_payment,
                    COUNT(CASE WHEN current_step = 'location_permissions' THEN 1 END) as users_at_location,
                    COUNT(CASE WHEN current_step = 'tutorial' THEN 1 END) as users_at_tutorial
                FROM user_onboarding
            ");

            return Response::success([
                'analytics' => $analytics
            ], 'Onboarding analytics retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get onboarding analytics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Process step-specific data
     */
    private function processStepData($userId, $step, $data)
    {
        switch ($step) {
            case 'profile_setup':
                $this->processProfileSetup($userId, $data);
                break;
            case 'preferences':
                $this->processPreferencesSetup($userId, $data);
                break;
            case 'payment_setup':
                $this->processPaymentSetup($userId, $data);
                break;
            case 'location_permissions':
                $this->processLocationPermissions($userId, $data);
                break;
        }
    }

    /**
     * Process profile setup data
     */
    private function processProfileSetup($userId, $data)
    {
        if (isset($data['first_name'], $data['last_name'])) {
            $this->db->update('users', [
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'updated_at' => date('c')
            ], 'id = ?', [$userId]);
        }
    }

    /**
     * Process preferences setup data
     */
    private function processPreferencesSetup($userId, $data)
    {
        $preferences = [
            'user_id' => $userId,
            'theme' => $data['theme'] ?? 'system',
            'language' => $data['language'] ?? 'en',
            'currency' => $data['currency'] ?? 'USD',
            'notifications' => json_encode($data['notifications'] ?? []),
            'updated_at' => date('c')
        ];

        $existing = $this->db->fetchOne("SELECT id FROM user_preferences WHERE user_id = ?", [$userId]);
        if ($existing) {
            $this->db->update('user_preferences', $preferences, 'user_id = ?', [$userId]);
        } else {
            $this->db->insert('user_preferences', $preferences);
        }
    }

    /**
     * Process payment setup data
     */
    private function processPaymentSetup($userId, $data)
    {
        // This would typically integrate with payment providers
        // For now, just mark as completed
        $this->db->update('user_onboarding', [
            'payment_setup_completed' => true
        ], 'user_id = ?', [$userId]);
    }

    /**
     * Process location permissions data
     */
    private function processLocationPermissions($userId, $data)
    {
        // Update user privacy settings for location
        $privacySettings = [
            'user_id' => $userId,
            'location_sharing_enabled' => $data['location_sharing'] ?? true,
            'last_updated' => date('c')
        ];

        $existing = $this->db->fetchOne("SELECT id FROM location_privacy_settings WHERE user_id = ?", [$userId]);
        if ($existing) {
            $this->db->update('location_privacy_settings', $privacySettings, 'user_id = ?', [$userId]);
        } else {
            $this->db->insert('location_privacy_settings', $privacySettings);
        }
    }

    /**
     * Get next steps for onboarding
     */
    private function getNextSteps($onboarding)
    {
        $allSteps = ['welcome', 'profile_setup', 'preferences', 'payment_setup', 'location_permissions', 'tutorial'];
        $completedSteps = json_decode($onboarding['completed_steps'] ?? '[]', true);
        $currentStep = $onboarding['current_step'];

        $nextSteps = [];
        foreach ($allSteps as $step) {
            if (!in_array($step, $completedSteps) && $step !== $currentStep) {
                $nextSteps[] = $step;
            }
        }

        return array_slice($nextSteps, 0, 3); // Return next 3 steps
    }

    /**
     * Get step content
     */
    private function getStepContent($step)
    {
        $steps = [
            'welcome' => [
                'title' => 'Welcome to TPT Transport',
                'description' => 'Let\'s get you set up for a seamless transportation experience.',
                'content' => [
                    'type' => 'welcome',
                    'image' => '/images/onboarding/welcome.svg',
                    'features' => [
                        'Real-time trip tracking',
                        'Offline functionality',
                        'Group travel management',
                        'Secure payments'
                    ]
                ]
            ],
            'profile_setup' => [
                'title' => 'Complete Your Profile',
                'description' => 'Help us personalize your experience.',
                'content' => [
                    'type' => 'form',
                    'fields' => [
                        ['name' => 'first_name', 'type' => 'text', 'label' => 'First Name', 'required' => true],
                        ['name' => 'last_name', 'type' => 'text', 'label' => 'Last Name', 'required' => true],
                        ['name' => 'phone', 'type' => 'tel', 'label' => 'Phone Number', 'required' => false]
                    ]
                ]
            ],
            'preferences' => [
                'title' => 'Set Your Preferences',
                'description' => 'Customize the app to your liking.',
                'content' => [
                    'type' => 'preferences',
                    'sections' => [
                        [
                            'title' => 'Appearance',
                            'items' => [
                                ['name' => 'theme', 'type' => 'select', 'options' => ['light', 'dark', 'system'], 'default' => 'system'],
                                ['name' => 'language', 'type' => 'select', 'options' => ['en', 'es', 'fr'], 'default' => 'en']
                            ]
                        ],
                        [
                            'title' => 'Notifications',
                            'items' => [
                                ['name' => 'trip_updates', 'type' => 'toggle', 'default' => true],
                                ['name' => 'payment_alerts', 'type' => 'toggle', 'default' => true],
                                ['name' => 'promotions', 'type' => 'toggle', 'default' => false]
                            ]
                        ]
                    ]
                ]
            ],
            'payment_setup' => [
                'title' => 'Set Up Payments',
                'description' => 'Add a payment method for quick and easy transactions.',
                'content' => [
                    'type' => 'payment',
                    'methods' => ['credit_card', 'paypal', 'apple_pay', 'google_pay']
                ]
            ],
            'location_permissions' => [
                'title' => 'Location Access',
                'description' => 'Allow location access for better trip recommendations.',
                'content' => [
                    'type' => 'permissions',
                    'permissions' => ['geolocation'],
                    'benefits' => [
                        'Real-time route updates',
                        'Nearby transport discovery',
                        'Crowdsourced data contribution'
                    ]
                ]
            ],
            'tutorial' => [
                'title' => 'Quick Tutorial',
                'description' => 'Learn the basics of using TPT Transport.',
                'content' => [
                    'type' => 'tutorial',
                    'steps' => [
                        [
                            'title' => 'Starting a Trip',
                            'description' => 'Tap the start trip button to begin your journey.',
                            'image' => '/images/tutorial/start-trip.svg'
                        ],
                        [
                            'title' => 'QR Code Scanning',
                            'description' => 'Scan QR codes to check in and out of vehicles.',
                            'image' => '/images/tutorial/qr-scan.svg'
                        ],
                        [
                            'title' => 'Offline Mode',
                            'description' => 'The app works offline - your data syncs when you\'re back online.',
                            'image' => '/images/tutorial/offline.svg'
                        ]
                    ]
                ]
            ]
        ];

        return $steps[$step] ?? null;
    }

    /**
     * Create default preferences
     */
    private function createDefaultPreferences($userId)
    {
        $preferences = [
            'user_id' => $userId,
            'theme' => 'system',
            'language' => 'en',
            'currency' => 'USD',
            'notifications' => json_encode([
                'trip_updates' => true,
                'payment_alerts' => true,
                'promotions' => false,
                'system_updates' => true
            ]),
            'privacy' => json_encode([
                'location_sharing' => true,
                'analytics' => true,
                'marketing' => false
            ]),
            'accessibility' => json_encode([
                'high_contrast' => false,
                'large_text' => false,
                'reduced_motion' => false
            ]),
            'created_at' => date('c'),
            'updated_at' => date('c')
        ];

        $this->db->insert('user_preferences', $preferences);
        return $preferences;
    }
}
?>
