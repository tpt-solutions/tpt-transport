<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\FareEngine;

/**
 * Fare Management Controller
 * Handles fare calculations, schemes, and rule management
 */
class FareController
{
    private $db;
    private $fareEngine;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->fareEngine = new FareEngine();
    }

    /**
     * Calculate fare for a trip
     */
    public function calculate(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'user_id' => 'required',
            'distance_km' => 'required|numeric|min:0',
            'start_time' => 'required',
            'route_id' => 'numeric',
            'fare_scheme_id' => 'numeric'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $tripData = [
                'user_id' => $request->input('user_id'),
                'distance_km' => $request->input('distance_km'),
                'start_time' => $request->input('start_time'),
                'route_id' => $request->input('route_id'),
                'fare_scheme_id' => $request->input('fare_scheme_id')
            ];

            $fare = $this->fareEngine->calculateFare($tripData);

            return Response::success([
                'fare' => $fare,
                'currency' => 'USD',
                'trip_data' => $tripData
            ], 'Fare calculated successfully');

        } catch (\Exception $e) {
            return Response::error('Fare calculation failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Simulate fare calculation for testing
     */
    public function simulate(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to simulate fares
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'user_id' => 'numeric',
            'distance_km' => 'numeric|min:0',
            'start_time' => 'required',
            'route_id' => 'numeric',
            'fare_scheme_id' => 'numeric'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $tripData = [
                'user_id' => $request->input('user_id'),
                'distance_km' => $request->input('distance_km', 0),
                'start_time' => $request->input('start_time'),
                'route_id' => $request->input('route_id'),
                'fare_scheme_id' => $request->input('fare_scheme_id')
            ];

            $simulation = $this->fareEngine->simulateFare($tripData);

            return Response::success($simulation, 'Fare simulation completed');

        } catch (\Exception $e) {
            return Response::error('Fare simulation failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get all fare schemes
     */
    public function getSchemes(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        $includeInactive = $userModel->hasPermission($request->user['id'], 'system.admin');

        $schemes = $this->fareEngine->getFareSchemes($includeInactive);

        return Response::success([
            'schemes' => $schemes,
            'count' => count($schemes)
        ], 'Fare schemes retrieved successfully');
    }

    /**
     * Create fare scheme
     */
    public function createScheme(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to manage fare schemes
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'name' => 'required|min:3|max:255',
            'description' => 'max:1000',
            'provider_id' => 'numeric',
            'is_global' => 'boolean',
            'valid_from' => 'date',
            'valid_until' => 'date'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $schemeData = [
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'provider_id' => $request->input('provider_id'),
                'is_global' => $request->input('is_global', false),
                'valid_from' => $request->input('valid_from'),
                'valid_until' => $request->input('valid_until'),
                'is_active' => true
            ];

            $schemeId = $this->db->insert('fare_schemes', $schemeData);

            return Response::created([
                'scheme_id' => $schemeId,
                'scheme' => $schemeData
            ], 'Fare scheme created successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to create fare scheme: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update fare scheme
     */
    public function updateScheme(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $schemeId = $params[0] ?? null;

        if (!$schemeId) {
            return Response::error('Scheme ID is required', 400);
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'name' => 'min:3|max:255',
            'description' => 'max:1000',
            'is_global' => 'boolean',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $updateData = array_filter([
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'is_global' => $request->input('is_global'),
                'valid_from' => $request->input('valid_from'),
                'valid_until' => $request->input('valid_until'),
                'is_active' => $request->input('is_active')
            ]);

            if (empty($updateData)) {
                return Response::error('No valid fields to update', 400);
            }

            $updated = $this->db->update('fare_schemes', $updateData, 'id = ?', [$schemeId]);

            if (!$updated) {
                return Response::error('Failed to update fare scheme', 500);
            }

            return Response::success([], 'Fare scheme updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update fare scheme: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get fare rules for a scheme
     */
    public function getRules(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $schemeId = $params[0] ?? null;

        if (!$schemeId) {
            return Response::error('Scheme ID is required', 400);
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $rules = $this->db->fetchAll("
            SELECT * FROM fare_rules
            WHERE scheme_id = ?
            ORDER BY user_category, created_at DESC
        ", [$schemeId]);

        return Response::success([
            'rules' => $rules,
            'count' => count($rules)
        ], 'Fare rules retrieved successfully');
    }

    /**
     * Create fare rule
     */
    public function createRule(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'scheme_id' => 'required|numeric',
            'user_category' => 'in:adult,child,youth,senior,student',
            'base_fare' => 'required|numeric|min:0',
            'per_km_rate' => 'numeric|min:0',
            'minimum_fare' => 'numeric|min:0',
            'maximum_fare' => 'numeric|min:0',
            'discount_percentage' => 'numeric|min:0|max:100',
            'conditions' => 'json'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $ruleData = [
                'scheme_id' => $request->input('scheme_id'),
                'user_category' => $request->input('user_category'),
                'base_fare' => $request->input('base_fare'),
                'per_km_rate' => $request->input('per_km_rate', 0),
                'minimum_fare' => $request->input('minimum_fare'),
                'maximum_fare' => $request->input('maximum_fare'),
                'discount_percentage' => $request->input('discount_percentage', 0),
                'conditions' => $request->input('conditions'),
                'is_active' => true
            ];

            $ruleId = $this->fareEngine->saveFareRule($ruleData);

            return Response::created([
                'rule_id' => $ruleId,
                'rule' => $ruleData
            ], 'Fare rule created successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to create fare rule: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update fare rule
     */
    public function updateRule(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $ruleId = $params[0] ?? null;

        if (!$ruleId) {
            return Response::error('Rule ID is required', 400);
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'user_category' => 'in:adult,child,youth,senior,student',
            'base_fare' => 'numeric|min:0',
            'per_km_rate' => 'numeric|min:0',
            'minimum_fare' => 'numeric|min:0',
            'maximum_fare' => 'numeric|min:0',
            'discount_percentage' => 'numeric|min:0|max:100',
            'conditions' => 'json',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $updateData = array_filter([
                'user_category' => $request->input('user_category'),
                'base_fare' => $request->input('base_fare'),
                'per_km_rate' => $request->input('per_km_rate'),
                'minimum_fare' => $request->input('minimum_fare'),
                'maximum_fare' => $request->input('maximum_fare'),
                'discount_percentage' => $request->input('discount_percentage'),
                'conditions' => $request->input('conditions'),
                'is_active' => $request->input('is_active')
            ]);

            if (empty($updateData)) {
                return Response::error('No valid fields to update', 400);
            }

            $updated = $this->db->update('fare_rules', $updateData, 'id = ?', [$ruleId]);

            if (!$updated) {
                return Response::error('Failed to update fare rule', 500);
            }

            return Response::success([], 'Fare rule updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update fare rule: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Delete fare rule
     */
    public function deleteRule(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $ruleId = $params[0] ?? null;

        if (!$ruleId) {
            return Response::error('Rule ID is required', 400);
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $deleted = $this->db->delete('fare_rules', 'id = ?', [$ruleId]);

        if (!$deleted) {
            return Response::error('Failed to delete fare rule', 500);
        }

        return Response::success([], 'Fare rule deleted successfully');
    }

    /**
     * Get user's applicable discounts
     */
    public function getUserDiscounts(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $params[0] ?? $request->user['id'];

        // Users can only view their own discounts unless they have admin permissions
        $currentUserId = $request->user['id'];
        $userModel = new \TPT\Models\User();

        if ($userId !== $currentUserId && !$userModel->hasPermission($currentUserId, 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $discounts = $this->db->fetchAll("
            SELECT * FROM discounts
            WHERE user_id = ? AND is_active = true
            AND (valid_from IS NULL OR valid_from <= NOW())
            AND (valid_until IS NULL OR valid_until >= NOW())
            ORDER BY discount_percentage DESC, created_at DESC
        ", [$userId]);

        return Response::success([
            'discounts' => $discounts,
            'count' => count($discounts)
        ], 'User discounts retrieved successfully');
    }

    /**
     * Create discount for user
     */
    public function createDiscount(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'user_id' => 'required|numeric',
            'discount_type' => 'required|in:percentage,fixed',
            'discount_percentage' => 'numeric|min:0|max:100',
            'discount_amount' => 'numeric|min:0',
            'description' => 'required|min:5|max:255',
            'valid_from' => 'date',
            'valid_until' => 'date'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $discountData = [
                'user_id' => $request->input('user_id'),
                'discount_type' => $request->input('discount_type'),
                'discount_percentage' => $request->input('discount_percentage'),
                'discount_amount' => $request->input('discount_amount'),
                'description' => $request->input('description'),
                'valid_from' => $request->input('valid_from'),
                'valid_until' => $request->input('valid_until'),
                'is_active' => true
            ];

            $discountId = $this->db->insert('discounts', $discountData);

            return Response::created([
                'discount_id' => $discountId,
                'discount' => $discountData
            ], 'Discount created successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to create discount: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get fare statistics
     */
    public function getStats(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'analytics.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $stats = [
            'total_schemes' => $this->db->fetchValue("SELECT COUNT(*) FROM fare_schemes WHERE is_active = true"),
            'total_rules' => $this->db->fetchValue("SELECT COUNT(*) FROM fare_rules WHERE is_active = true"),
            'total_discounts' => $this->db->fetchValue("SELECT COUNT(*) FROM discounts WHERE is_active = true"),
            'schemes_by_type' => $this->db->fetchAll("
                SELECT is_global, COUNT(*) as count
                FROM fare_schemes
                WHERE is_active = true
                GROUP BY is_global
            "),
            'rules_by_category' => $this->db->fetchAll("
                SELECT user_category, COUNT(*) as count
                FROM fare_rules
                WHERE is_active = true AND user_category IS NOT NULL
                GROUP BY user_category
                ORDER BY user_category
            ")
        ];

        return Response::success(['stats' => $stats], 'Fare statistics retrieved successfully');
    }
}
?>
