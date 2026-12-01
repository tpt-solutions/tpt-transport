<?php

namespace TPT\Core\Analytics;

use TPT\Core\Database;
use TPT\Core\Logger;
use PDO;

/**
 * Monetization Tracking and Optimization System
 * Tracks monetization metrics and provides revenue optimization insights
 */
class MonetizationTracker
{
    private $db;
    private $logger;
    private $cache = [];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new \TPT\Core\Logger();
    }

    /**
     * Get comprehensive monetization analytics
     *
     * @param string $startDate Start date (Y-m-d)
     * @param string $endDate End date (Y-m-d)
     * @param array $filters Additional filters
     * @return array Monetization analytics data
     */
    public function getMonetizationAnalytics(string $startDate, string $endDate, array $filters = []): array
    {
        $cacheKey = "monetization_analytics_{$startDate}_{$endDate}_" . md5(serialize($filters));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $analytics = [
            'revenue_metrics' => $this->getRevenueMetrics($startDate, $endDate, $filters),
            'pricing_optimization' => $this->getPricingOptimization($startDate, $endDate, $filters),
            'customer_lifetime_value' => $this->getCustomerLifetimeValue($startDate, $endDate, $filters),
            'market_basket_analysis' => $this->getMarketBasketAnalysis($startDate, $endDate, $filters),
            'seasonal_trends' => $this->getSeasonalTrends($startDate, $endDate, $filters),
            'competitor_analysis' => $this->getCompetitorAnalysis($startDate, $endDate, $filters),
            'recommendations' => $this->generateRecommendations($startDate, $endDate, $filters)
        ];

        $this->cache[$cacheKey] = $analytics;
        return $analytics;
    }

    /**
     * Get detailed revenue metrics
     */
    private function getRevenueMetrics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                -- Basic revenue metrics
                SUM(amount) as total_revenue,
                COUNT(*) as total_transactions,
                AVG(amount) as avg_transaction_value,
                COUNT(DISTINCT user_id) as paying_users,

                -- Revenue concentration
                SUM(CASE WHEN amount >= PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY amount) THEN amount END) as top_5_percent_revenue,
                COUNT(CASE WHEN amount >= PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY amount) THEN 1 END) as high_value_transactions,

                -- Payment method efficiency
                SUM(CASE WHEN payment_method = 'cash' THEN amount END) as cash_revenue,
                SUM(CASE WHEN payment_method = 'credit_card' THEN amount END) as card_revenue,
                SUM(CASE WHEN payment_method = 'balance' THEN amount END) as balance_revenue,
                COUNT(CASE WHEN payment_method = 'cash' THEN 1 END) as cash_transactions,
                COUNT(CASE WHEN payment_method = 'credit_card' THEN 1 END) as card_transactions,
                COUNT(CASE WHEN payment_method = 'balance' THEN 1 END) as balance_transactions,

                -- Time-based revenue
                SUM(CASE WHEN EXTRACT(HOUR FROM created_at) BETWEEN 6 AND 11 THEN amount END) as morning_revenue,
                SUM(CASE WHEN EXTRACT(HOUR FROM created_at) BETWEEN 12 AND 17 THEN amount END) as afternoon_revenue,
                SUM(CASE WHEN EXTRACT(HOUR FROM created_at) BETWEEN 18 AND 23 THEN amount END) as evening_revenue,
                SUM(CASE WHEN EXTRACT(HOUR FROM created_at) BETWEEN 0 AND 5 THEN amount END) as night_revenue,

                -- Geographic revenue
                COUNT(DISTINCT CASE WHEN start_location_lat IS NOT NULL THEN CONCAT(ROUND(start_location_lat, 1), ',', ROUND(start_location_lng, 1)) END) as revenue_zones,

                -- Customer segmentation revenue
                SUM(CASE WHEN user_segment = 'high_value' THEN amount END) as high_value_segment_revenue,
                SUM(CASE WHEN user_segment = 'regular' THEN amount END) as regular_segment_revenue,
                SUM(CASE WHEN user_segment = 'occasional' THEN amount END) as occasional_segment_revenue,
                SUM(CASE WHEN user_segment = 'new' THEN amount END) as new_user_segment_revenue

            FROM payments p
            LEFT JOIN user_segments us ON p.user_id = us.user_id
            WHERE {$whereClause} AND p.status = 'completed'
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalRevenue = (float) $result['total_revenue'];
        $totalTransactions = (int) $result['total_transactions'];
        $payingUsers = (int) $result['paying_users'];

        return [
            'total_revenue' => $totalRevenue,
            'total_transactions' => $totalTransactions,
            'average_transaction_value' => $totalTransactions > 0 ? round($totalRevenue / $totalTransactions, 2) : 0,
            'paying_users' => $payingUsers,
            'average_revenue_per_user' => $payingUsers > 0 ? round($totalRevenue / $payingUsers, 2) : 0,

            'revenue_concentration' => [
                'top_5_percent_revenue' => (float) $result['top_5_percent_revenue'],
                'top_5_percent_share' => $totalRevenue > 0 ? round(((float) $result['top_5_percent_revenue'] / $totalRevenue) * 100, 2) : 0,
                'high_value_transaction_count' => (int) $result['high_value_transactions']
            ],

            'payment_method_performance' => [
                'cash' => [
                    'revenue' => (float) $result['cash_revenue'],
                    'transactions' => (int) $result['cash_transactions'],
                    'avg_transaction' => (int) $result['cash_transactions'] > 0 ? round((float) $result['cash_revenue'] / (int) $result['cash_transactions'], 2) : 0
                ],
                'credit_card' => [
                    'revenue' => (float) $result['card_revenue'],
                    'transactions' => (int) $result['card_transactions'],
                    'avg_transaction' => (int) $result['card_transactions'] > 0 ? round((float) $result['card_revenue'] / (int) $result['card_transactions'], 2) : 0
                ],
                'balance' => [
                    'revenue' => (float) $result['balance_revenue'],
                    'transactions' => (int) $result['balance_transactions'],
                    'avg_transaction' => (int) $result['balance_transactions'] > 0 ? round((float) $result['balance_revenue'] / (int) $result['balance_transactions'], 2) : 0
                ]
            ],

            'time_based_revenue' => [
                'morning' => (float) $result['morning_revenue'],
                'afternoon' => (float) $result['afternoon_revenue'],
                'evening' => (float) $result['evening_revenue'],
                'night' => (float) $result['night_revenue']
            ],

            'geographic_metrics' => [
                'revenue_zones' => (int) $result['revenue_zones'],
                'avg_revenue_per_zone' => (int) $result['revenue_zones'] > 0 ? round($totalRevenue / (int) $result['revenue_zones'], 2) : 0
            ],

            'segment_revenue' => [
                'high_value' => (float) $result['high_value_segment_revenue'],
                'regular' => (float) $result['regular_segment_revenue'],
                'occasional' => (float) $result['occasional_segment_revenue'],
                'new_users' => (float) $result['new_user_segment_revenue']
            ]
        ];
    }

    /**
     * Get pricing optimization insights
     */
    private function getPricingOptimization(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Price elasticity analysis
        $elasticityQuery = "
            SELECT
                CASE
                    WHEN fare_amount < 2 THEN '0-2'
                    WHEN fare_amount BETWEEN 2 AND 5 THEN '2-5'
                    WHEN fare_amount BETWEEN 5 AND 10 THEN '5-10'
                    WHEN fare_amount BETWEEN 10 AND 20 THEN '10-20'
                    ELSE '20+'
                END as price_range,
                COUNT(*) as transactions,
                SUM(fare_amount) as total_revenue,
                AVG(fare_amount) as avg_fare,
                COUNT(CASE WHEN status = 'cancelled' THEN 1 END) as cancellations,
                AVG(CASE WHEN distance_km > 0 THEN fare_amount / distance_km END) as avg_price_per_km
            FROM trips
            WHERE {$whereClause} AND status IN ('completed', 'cancelled')
            GROUP BY
                CASE
                    WHEN fare_amount < 2 THEN '0-2'
                    WHEN fare_amount BETWEEN 2 AND 5 THEN '2-5'
                    WHEN fare_amount BETWEEN 5 AND 10 THEN '5-10'
                    WHEN fare_amount BETWEEN 10 AND 20 THEN '10-20'
                    ELSE '20+'
                END
            ORDER BY avg_fare
        ";

        $stmt = $this->db->prepare($elasticityQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $elasticityData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Dynamic pricing opportunities
        $dynamicPricingQuery = "
            SELECT
                DATE(created_at) as date,
                EXTRACT(HOUR FROM created_at) as hour,
                AVG(fare_amount) as avg_fare,
                COUNT(*) as trip_count,
                AVG(CASE WHEN distance_km > 0 THEN fare_amount / distance_km END) as avg_price_per_km,
                STDDEV(fare_amount) as fare_volatility
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY DATE(created_at), EXTRACT(HOUR FROM created_at)
            ORDER BY date, hour
        ";

        $stmt = $this->db->prepare($dynamicPricingQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $dynamicPricingData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Optimal pricing recommendations
        $optimalPricing = $this->calculateOptimalPricing($elasticityData);

        return [
            'price_elasticity' => array_map(function($range) {
                $transactions = (int) $range['transactions'];
                $cancellations = (int) $range['cancellations'];
                return [
                    'price_range' => $range['price_range'],
                    'transactions' => $transactions,
                    'total_revenue' => (float) $range['total_revenue'],
                    'avg_fare' => round((float) $range['avg_fare'], 2),
                    'cancellation_rate' => $transactions > 0 ? round(($cancellations / $transactions) * 100, 2) : 0,
                    'avg_price_per_km' => round((float) $range['avg_price_per_km'], 2)
                ];
            }, $elasticityData),

            'dynamic_pricing_opportunities' => array_map(function($data) {
                return [
                    'date' => $data['date'],
                    'hour' => (int) $data['hour'],
                    'avg_fare' => round((float) $data['avg_fare'], 2),
                    'trip_count' => (int) $data['trip_count'],
                    'avg_price_per_km' => round((float) $data['avg_price_per_km'], 2),
                    'fare_volatility' => round((float) $data['fare_volatility'], 2)
                ];
            }, $dynamicPricingData),

            'optimal_pricing' => $optimalPricing
        ];
    }

    /**
     * Get customer lifetime value analysis
     */
    private function getCustomerLifetimeValue(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Customer lifetime value calculation
        $clvQuery = "
            SELECT
                user_id,
                MIN(DATE(created_at)) as first_purchase_date,
                MAX(DATE(created_at)) as last_purchase_date,
                COUNT(*) as total_purchases,
                SUM(amount) as total_revenue,
                AVG(amount) as avg_order_value,
                EXTRACT(EPOCH FROM (MAX(created_at) - MIN(created_at))) / 86400 as customer_lifespan_days,
                COUNT(DISTINCT DATE(created_at)) as active_days,
                MAX(amount) as max_purchase_amount,
                MIN(amount) as min_purchase_amount
            FROM payments
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY user_id
            HAVING COUNT(*) >= 2
        ";

        $stmt = $this->db->prepare($clvQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $clvData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Calculate CLV metrics
        $clvMetrics = [];
        foreach ($clvData as $customer) {
            $lifespanDays = (float) $customer['customer_lifespan_days'];
            $totalRevenue = (float) $customer['total_revenue'];
            $totalPurchases = (int) $customer['total_purchases'];
            $activeDays = (int) $customer['active_days'];

            $clvMetrics[] = [
                'user_id' => (int) $customer['user_id'],
                'total_revenue' => $totalRevenue,
                'total_purchases' => $totalPurchases,
                'avg_order_value' => round((float) $customer['avg_order_value'], 2),
                'customer_lifespan_days' => round($lifespanDays, 2),
                'active_days' => $activeDays,
                'purchase_frequency' => $lifespanDays > 0 ? round(($totalPurchases / $lifespanDays) * 30, 2) : 0, // Monthly frequency
                'avg_daily_spend' => $activeDays > 0 ? round($totalRevenue / $activeDays, 2) : 0,
                'max_purchase' => (float) $customer['max_purchase_amount'],
                'min_purchase' => (float) $customer['min_purchase_amount'],
                'clv_score' => $this->calculateCLVScore($customer)
            ];
        }

        // Segment customers by CLV
        $clvSegments = $this->segmentCustomersByCLV($clvMetrics);

        return [
            'customer_metrics' => $clvMetrics,
            'clv_segments' => $clvSegments,
            'clv_summary' => [
                'total_customers_analyzed' => count($clvMetrics),
                'avg_clv' => count($clvMetrics) > 0 ? round(array_sum(array_column($clvMetrics, 'total_revenue')) / count($clvMetrics), 2) : 0,
                'median_clv' => $this->calculateMedian(array_column($clvMetrics, 'total_revenue')),
                'clv_distribution' => $this->calculateCLVDistribution($clvMetrics)
            ]
        ];
    }

    /**
     * Get market basket analysis for cross-selling opportunities
     */
    private function getMarketBasketAnalysis(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Analyze transport type combinations (simplified market basket)
        $basketQuery = "
            SELECT
                user_id,
                STRING_AGG(DISTINCT transport_type, ',') as transport_types,
                COUNT(DISTINCT transport_type) as unique_transport_types,
                COUNT(*) as total_trips,
                SUM(fare_amount) as total_spent,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY user_id
            HAVING COUNT(DISTINCT transport_type) > 1
            ORDER BY total_spent DESC
            LIMIT 100
        ";

        $stmt = $this->db->prepare($basketQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $basketData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Analyze time-based patterns for upselling
        $timePatternQuery = "
            SELECT
                user_id,
                EXTRACT(DOW FROM created_at) as day_of_week,
                EXTRACT(HOUR FROM created_at) as hour,
                transport_type,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY user_id, EXTRACT(DOW FROM created_at), EXTRACT(HOUR FROM created_at), transport_type
            ORDER BY user_id, trip_count DESC
        ";

        $stmt = $this->db->prepare($timePatternQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $timePatterns = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'transport_combinations' => array_map(function($basket) {
                return [
                    'user_id' => (int) $basket['user_id'],
                    'transport_types' => explode(',', $basket['transport_types']),
                    'unique_transport_types' => (int) $basket['unique_transport_types'],
                    'total_trips' => (int) $basket['total_trips'],
                    'total_spent' => (float) $basket['total_spent'],
                    'avg_fare' => round((float) $basket['avg_fare'], 2)
                ];
            }, $basketData),

            'usage_patterns' => array_map(function($pattern) {
                $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                return [
                    'user_id' => (int) $pattern['user_id'],
                    'day_of_week' => $days[(int) $pattern['day_of_week']],
                    'hour' => (int) $pattern['hour'],
                    'transport_type' => $pattern['transport_type'],
                    'trip_count' => (int) $pattern['trip_count'],
                    'avg_fare' => round((float) $pattern['avg_fare'], 2)
                ];
            }, $timePatterns),

            'cross_sell_opportunities' => $this->identifyCrossSellOpportunities($basketData)
        ];
    }

    /**
     * Get seasonal trends and patterns
     */
    private function getSeasonalTrends(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Monthly trends
        $monthlyQuery = "
            SELECT
                EXTRACT(YEAR FROM created_at) as year,
                EXTRACT(MONTH FROM created_at) as month,
                COUNT(*) as trip_count,
                SUM(fare_amount) as total_revenue,
                AVG(fare_amount) as avg_fare,
                COUNT(DISTINCT user_id) as unique_users
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY EXTRACT(YEAR FROM created_at), EXTRACT(MONTH FROM created_at)
            ORDER BY year, month
        ";

        $stmt = $this->db->prepare($monthlyQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $monthlyData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Weekly patterns
        $weeklyQuery = "
            SELECT
                EXTRACT(DOW FROM created_at) as day_of_week,
                COUNT(*) as trip_count,
                SUM(fare_amount) as total_revenue,
                AVG(fare_amount) as avg_fare,
                COUNT(DISTINCT user_id) as unique_users
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY EXTRACT(DOW FROM created_at)
            ORDER BY day_of_week
        ";

        $stmt = $this->db->prepare($weeklyQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $weeklyData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Hourly patterns by day type
        $hourlyQuery = "
            SELECT
                CASE
                    WHEN EXTRACT(DOW FROM created_at) IN (0, 6) THEN 'weekend'
                    ELSE 'weekday'
                END as day_type,
                EXTRACT(HOUR FROM created_at) as hour,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY
                CASE
                    WHEN EXTRACT(DOW FROM created_at) IN (0, 6) THEN 'weekend'
                    ELSE 'weekday'
                END,
                EXTRACT(HOUR FROM created_at)
            ORDER BY day_type, hour
        ";

        $stmt = $this->db->prepare($hourlyQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $hourlyData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'monthly_trends' => array_map(function($month) {
                return [
                    'year' => (int) $month['year'],
                    'month' => (int) $month['month'],
                    'trip_count' => (int) $month['trip_count'],
                    'total_revenue' => (float) $month['total_revenue'],
                    'avg_fare' => round((float) $month['avg_fare'], 2),
                    'unique_users' => (int) $month['unique_users']
                ];
            }, $monthlyData),

            'weekly_patterns' => array_map(function($day) {
                $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                return [
                    'day_of_week' => $days[(int) $day['day_of_week']],
                    'trip_count' => (int) $day['trip_count'],
                    'total_revenue' => (float) $day['total_revenue'],
                    'avg_fare' => round((float) $day['avg_fare'], 2),
                    'unique_users' => (int) $day['unique_users']
                ];
            }, $weeklyData),

            'hourly_patterns' => array_map(function($hour) {
                return [
                    'day_type' => $hour['day_type'],
                    'hour' => (int) $hour['hour'],
                    'trip_count' => (int) $hour['trip_count'],
                    'avg_fare' => round((float) $hour['avg_fare'], 2)
                ];
            }, $hourlyData),

            'seasonal_insights' => $this->analyzeSeasonalPatterns($monthlyData, $weeklyData, $hourlyData)
        ];
    }

    /**
     * Get competitor analysis (mock data for demonstration)
     */
    private function getCompetitorAnalysis(string $startDate, string $endDate, array $filters): array
    {
        // In a real implementation, this would pull from competitor data sources
        // For demonstration, we'll use historical data to simulate competitor analysis

        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $competitorQuery = "
            SELECT
                transport_type,
                AVG(fare_amount) as our_avg_fare,
                COUNT(*) as our_trip_count,
                PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY fare_amount) as our_median_fare,
                STDDEV(fare_amount) as our_fare_volatility
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY transport_type
        ";

        $stmt = $this->db->prepare($competitorQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $ourData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Simulate competitor data (in real implementation, this would come from external sources)
        $competitorData = [];
        foreach ($ourData as $ourTransport) {
            $transportType = $ourTransport['transport_type'];
            $ourAvgFare = (float) $ourTransport['our_avg_fare'];

            // Simulate competitor pricing (real implementation would use actual competitor data)
            $competitorData[$transportType] = [
                'our_avg_fare' => round($ourAvgFare, 2),
                'competitor_a_fare' => round($ourAvgFare * (0.9 + rand(-10, 10) / 100), 2),
                'competitor_b_fare' => round($ourAvgFare * (1.05 + rand(-5, 15) / 100), 2),
                'market_average' => round($ourAvgFare * (0.95 + rand(-8, 12) / 100), 2),
                'price_position' => $this->calculatePricePosition($ourAvgFare, $transportType)
            ];
        }

        return [
            'price_comparison' => $competitorData,
            'market_position' => $this->calculateMarketPosition($competitorData),
            'pricing_recommendations' => $this->generatePricingRecommendations($competitorData)
        ];
    }

    /**
     * Generate monetization recommendations
     */
    private function generateRecommendations(string $startDate, string $endDate, array $filters): array
    {
        $analytics = $this->getRevenueMetrics($startDate, $endDate, $filters);
        $pricing = $this->getPricingOptimization($startDate, $endDate, $filters);
        $clv = $this->getCustomerLifetimeValue($startDate, $endDate, $filters);

        $recommendations = [];

        // Revenue optimization recommendations
        if ($analytics['average_transaction_value'] < 3.00) {
            $recommendations[] = [
                'type' => 'pricing',
                'priority' => 'high',
                'title' => 'Increase Average Transaction Value',
                'description' => 'Current average transaction value is below optimal range. Consider implementing upselling strategies.',
                'impact' => 'high',
                'effort' => 'medium'
            ];
        }

        // Payment method optimization
        $cashPercentage = ($analytics['payment_method_performance']['cash']['transactions'] /
                          $analytics['total_transactions']) * 100;
        if ($cashPercentage > 60) {
            $recommendations[] = [
                'type' => 'payment_methods',
                'priority' => 'medium',
                'title' => 'Reduce Cash Dependency',
                'description' => 'High cash payment percentage increases operational costs. Promote digital payment methods.',
                'impact' => 'medium',
                'effort' => 'low'
            ];
        }

        // Customer segmentation recommendations
        if (isset($clv['clv_segments']['high_value']['user_count']) &&
            $clv['clv_segments']['high_value']['user_count'] < 100) {
            $recommendations[] = [
                'type' => 'customer_acquisition',
                'priority' => 'high',
                'title' => 'Focus on High-Value Customer Acquisition',
                'description' => 'Limited high-value customer base. Implement targeted marketing campaigns.',
                'impact' => 'high',
                'effort' => 'high'
            ];
        }

        // Seasonal optimization
        $seasonalData = $this->getSeasonalTrends($startDate, $endDate, $filters);
        $peakMonth = $this->identifyPeakMonth($seasonalData['monthly_trends']);
        if ($peakMonth) {
            $recommendations[] = [
                'type' => 'seasonal_pricing',
                'priority' => 'medium',
                'title' => 'Implement Seasonal Pricing Strategy',
                'description' => "Peak demand in {$peakMonth}. Consider dynamic pricing during high-demand periods.",
                'impact' => 'medium',
                'effort' => 'medium'
            ];
        }

        // Geographic expansion recommendations
        if ($analytics['geographic_metrics']['revenue_zones'] < 10) {
            $recommendations[] = [
                'type' => 'expansion',
                'priority' => 'medium',
                'title' => 'Geographic Expansion Opportunity',
                'description' => 'Limited geographic coverage. Consider expanding to adjacent areas.',
                'impact' => 'high',
                'effort' => 'high'
            ];
        }

        return [
            'immediate_actions' => array_filter($recommendations, fn($r) => $r['priority'] === 'high'),
            'short_term' => array_filter($recommendations, fn($r) => $r['priority'] === 'medium'),
            'long_term' => array_filter($recommendations, fn($r) => $r['priority'] === 'low'),
            'roi_projections' => $this->calculateROIProjections($recommendations, $analytics)
        ];
    }

    /**
     * Helper methods
     */
    private function buildWhereClause(string $startDate, string $endDate, array $filters): string
    {
        $conditions = [
            "created_at >= ?",
            "created_at <= ?"
        ];

        if (isset($filters['payment_method'])) {
            $conditions[] = "payment_method = ?";
        }

        if (isset($filters['transport_type'])) {
            $conditions[] = "EXISTS (SELECT 1 FROM trips t WHERE t.id = payments.trip_id AND t.transport_type = ?)";
        }

        if (isset($filters['user_id'])) {
            $conditions[] = "user_id = ?";
        }

        if (isset($filters['min_amount'])) {
            $conditions[] = "amount >= ?";
        }

        if (isset($filters['max_amount'])) {
            $conditions[] = "amount <= ?";
        }

        return implode(' AND ', $conditions);
    }

    private function buildParams(string $startDate, string $endDate, array $filters): array
    {
        $params = [$startDate . ' 00:00:00', $endDate . ' 23:59:59'];

        if (isset($filters['payment_method'])) {
            $params[] = $filters['payment_method'];
        }

        if (isset($filters['transport_type'])) {
            $params[] = $filters['transport_type'];
        }

        if (isset($filters['user_id'])) {
            $params[] = $filters['user_id'];
        }

        if (isset($filters['min_amount'])) {
            $params[] = $filters['min_amount'];
        }

        if (isset($filters['max_amount'])) {
            $params[] = $filters['max_amount'];
        }

        return $params;
    }

    private function calculateOptimalPricing(array $elasticityData): array
    {
        if (empty($elasticityData)) {
            return ['recommended_price_range' => '2-5', 'confidence' => 0];
        }

        // Find price range with best balance of transactions and revenue
        $bestRange = null;
        $bestScore = 0;

        foreach ($elasticityData as $range) {
            $transactions = (int) $range['transactions'];
            $revenue = (float) $range['total_revenue'];
            $cancellations = (int) $range['cancellations'];

            // Score based on revenue per transaction with cancellation penalty
            $cancellationRate = $transactions > 0 ? $cancellations / $transactions : 0;
            $score = ($revenue / max($transactions, 1)) * (1 - $cancellationRate);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRange = $range['price_range'];
            }
        }

        return [
            'recommended_price_range' => $bestRange,
            'confidence' => 0.75,
            'expected_revenue_impact' => '+15-25%'
        ];
    }

    private function calculateCLVScore(array $customer): float
    {
        $totalRevenue = (float) $customer['total_revenue'];
        $totalPurchases = (int) $customer['total_purchases'];
        $lifespanDays = (float) $customer['customer_lifespan_days'];
        $activeDays = (int) $customer['active_days'];

        // CLV Score calculation (0-100)
        $recencyScore = min($activeDays / 30, 1) * 25; // Recent activity
        $frequencyScore = min($totalPurchases / 10, 1) * 25; // Purchase frequency
        $monetaryScore = min($totalRevenue / 100, 1) * 30; // Monetary value
        $loyaltyScore = min($lifespanDays / 365, 1) * 20; // Customer loyalty

        return round($recencyScore + $frequencyScore + $monetaryScore + $loyaltyScore, 2);
    }

    private function segmentCustomersByCLV(array $clvMetrics): array
    {
        $segments = [
            'high_value' => [],
            'regular' => [],
            'occasional' => [],
            'new' => []
        ];

        foreach ($clvMetrics as $customer) {
            $clvScore = (float) $customer['clv_score'];
            $totalRevenue = (float) $customer['total_revenue'];

            if ($clvScore >= 75 && $totalRevenue >= 200) {
                $segments['high_value'][] = $customer;
            } elseif ($clvScore >= 50 && $totalRevenue >= 50) {
                $segments['regular'][] = $customer;
            } elseif ($clvScore >= 25) {
                $segments['occasional'][] = $customer;
            } else {
                $segments['new'][] = $customer;
            }
        }

        // Calculate segment summaries
        foreach ($segments as $segmentName => &$segmentData) {
            $segmentData = [
                'customers' => $segmentData,
                'user_count' => count($segmentData),
                'avg_clv' => count($segmentData) > 0 ?
                    round(array_sum(array_column($segmentData, 'total_revenue')) / count($segmentData), 2) : 0,
                'total_revenue' => array_sum(array_column($segmentData, 'total_revenue'))
            ];
        }

        return $segments;
    }

    private function calculateMedian(array $values): float
    {
        if (empty($values)) return 0;

        sort($values);
        $count = count($values);
        $middle = floor($count / 2);

        if ($count % 2 === 0) {
            return ($values[$middle - 1] + $values[$middle]) / 2;
        } else {
            return $values[$middle];
        }
    }

    private function calculateCLVDistribution(array $clvMetrics): array
    {
        if (empty($clvMetrics)) return [];

        $revenues = array_column($clvMetrics, 'total_revenue');
        sort($revenues);

        $quartiles = [
            'q1' => $this->calculatePercentile($revenues, 25),
            'q2_median' => $this->calculateMedian($revenues),
            'q3' => $this->calculatePercentile($revenues, 75)
        ];

        return [
            'quartiles' => $quartiles,
            'distribution' => [
                'bottom_25_percent' => round($quartiles['q1'], 2),
                'middle_50_percent' => round($quartiles['q2_median'] - $quartiles['q1'], 2),
                'top_25_percent' => round($quartiles['q3'] - $quartiles['q2_median'], 2)
            ]
        ];
    }

    private function calculatePercentile(array $values, int $percentile): float
    {
        if (empty($values)) return 0;

        sort($values);
        $index = ($percentile / 100) * (count($values) - 1);

        if ($index == floor($index)) {
            return $values[$index];
        } else {
            $lower = floor($index);
            $upper = ceil($index);
            $weight = $index - $lower;
            return $values[$lower] * (1 - $weight) + $values[$upper] * $weight;
        }
    }

    private function identifyCrossSellOpportunities(array $basketData): array
    {
        $opportunities = [];

        // Analyze transport type combinations
        $combinations = [];
        foreach ($basketData as $basket) {
            $types = explode(',', $basket['transport_types']);
            sort($types);
            $key = implode(',', $types);

            if (!isset($combinations[$key])) {
                $combinations[$key] = [
                    'combination' => $types,
                    'count' => 0,
                    'avg_spent' => 0
                ];
            }

            $combinations[$key]['count']++;
            $combinations[$key]['avg_spent'] += (float) $basket['total_spent'];
        }

        // Calculate average spend per combination
        foreach ($combinations as &$combo) {
            $combo['avg_spent'] = round($combo['avg_spent'] / $combo['count'], 2);
        }

        // Identify top opportunities
        uasort($combinations, fn($a, $b) => $b['count'] <=> $a['count']);
        $topCombinations = array_slice($combinations, 0, 5);

        foreach ($topCombinations as $combo) {
            $opportunities[] = [
                'transport_types' => $combo['combination'],
                'user_count' => $combo['count'],
                'avg_spent' => $combo['avg_spent'],
                'recommendation' => $this->generateCrossSellRecommendation($combo)
            ];
        }

        return $opportunities;
    }

    private function generateCrossSellRecommendation(array $combo): string
    {
        $types = $combo['combination'];

        if (in_array('bus', $types) && !in_array('train', $types)) {
            return 'Users who take buses may be interested in train services for longer journeys';
        } elseif (in_array('bus', $types) && !in_array('tram', $types)) {
            return 'Consider promoting tram services to bus users for urban travel';
        } else {
            return 'Users with multiple transport preferences show high engagement - consider bundled offerings';
        }
    }

    private function analyzeSeasonalPatterns(array $monthlyData, array $weeklyData, array $hourlyData): array
    {
        // Identify peak months
        $monthlyTotals = array_column($monthlyData, 'trip_count');
        $maxMonthly = max($monthlyTotals);
        $peakMonthIndex = array_search($maxMonthly, $monthlyTotals);

        // Identify peak days
        $weeklyTotals = array_column($weeklyData, 'trip_count');
        $maxWeekly = max($weeklyTotals);
        $peakDayIndex = array_search($maxWeekly, $weeklyTotals);

        // Identify peak hours
        $weekdayData = array_filter($hourlyData, fn($h) => $h['day_type'] === 'weekday');
        $weekendData = array_filter($hourlyData, fn($h) => $h['day_type'] === 'weekend');

        $weekdayPeak = !empty($weekdayData) ? max(array_column($weekdayData, 'trip_count')) : 0;
        $weekendPeak = !empty($weekendData) ? max(array_column($weekendData, 'trip_count')) : 0;

        return [
            'peak_month' => $peakMonthIndex !== false ? $monthlyData[$peakMonthIndex] : null,
            'peak_day' => $peakDayIndex !== false ? $weeklyData[$peakDayIndex] : null,
            'peak_hours' => [
                'weekday' => $weekdayPeak,
                'weekend' => $weekendPeak
            ],
            'seasonality_index' => $this->calculateSeasonalityIndex($monthlyData),
            'demand_patterns' => [
                'weekday_vs_weekend_ratio' => $weekendPeak > 0 ? round($weekdayPeak / $weekendPeak, 2) : 0,
                'monthly_variation_coefficient' => $this->calculateVariationCoefficient($monthlyTotals)
            ]
        ];
    }

    private function calculateSeasonalityIndex(array $monthlyData): float
    {
        if (empty($monthlyData)) return 0;

        $monthlyTotals = array_column($monthlyData, 'trip_count');
        $mean = array_sum($monthlyTotals) / count($monthlyTotals);
        $variance = array_sum(array_map(fn($x) => pow($x - $mean, 2), $monthlyTotals)) / count($monthlyTotals);
        $stdDev = sqrt($variance);

        return $mean > 0 ? round($stdDev / $mean, 2) : 0;
    }

    private function calculateVariationCoefficient(array $values): float
    {
        if (empty($values)) return 0;

        $mean = array_sum($values) / count($values);
        $variance = array_sum(array_map(fn($x) => pow($x - $mean, 2), $values)) / count($values);
        $stdDev = sqrt($variance);

        return $mean > 0 ? round($stdDev / $mean, 2) : 0;
    }

    private function calculatePricePosition(float $ourFare, string $transportType): string
    {
        // Simplified price positioning logic
        if ($ourFare < 2.00) return 'budget';
        if ($ourFare < 5.00) return 'value';
        if ($ourFare < 10.00) return 'premium';
        return 'luxury';
    }

    private function calculateMarketPosition(array $competitorData): array
    {
        $positions = ['budget' => 0, 'value' => 0, 'premium' => 0, 'luxury' => 0];

        foreach ($competitorData as $transport => $data) {
            $positions[$data['price_position']]++;
        }

        $total = array_sum($positions);
        $dominantPosition = array_keys($positions, max($positions))[0];

        return [
            'dominant_position' => $dominantPosition,
            'position_distribution' => array_map(function($count) use ($total) {
                return $total > 0 ? round(($count / $total) * 100, 2) : 0;
            }, $positions),
            'market_strategy' => $this->recommendMarketStrategy($dominantPosition)
        ];
    }

    private function recommendMarketStrategy(string $dominantPosition): string
    {
        switch ($dominantPosition) {
            case 'budget':
                return 'Focus on volume and cost efficiency. Target price-sensitive customers.';
            case 'value':
                return 'Balance price and quality. Target mainstream customers.';
            case 'premium':
                return 'Emphasize quality and service. Target business travelers.';
            case 'luxury':
                return 'Position as high-end service. Target premium customers.';
            default:
                return 'Diversify pricing strategy across market segments.';
        }
    }

    private function generatePricingRecommendations(array $competitorData): array
    {
        $recommendations = [];

        foreach ($competitorData as $transportType => $data) {
            $ourFare = $data['our_avg_fare'];
            $marketAvg = $data['market_average'];
            $competitorA = $data['competitor_a_fare'];
            $competitorB = $data['competitor_b_fare'];

            if ($ourFare > $marketAvg * 1.1) {
                $recommendations[] = [
                    'transport_type' => $transportType,
                    'action' => 'decrease_price',
                    'reason' => 'Above market average',
                    'suggested_change' => round((($marketAvg - $ourFare) / $ourFare) * 100, 1) . '%',
                    'expected_impact' => '+10-20% volume increase'
                ];
            } elseif ($ourFare < $marketAvg * 0.9) {
                $recommendations[] = [
                    'transport_type' => $transportType,
                    'action' => 'increase_price',
                    'reason' => 'Below market average',
                    'suggested_change' => round((($marketAvg - $ourFare) / $ourFare) * 100, 1) . '%',
                    'expected_impact' => '+5-15% margin improvement'
                ];
            } else {
                $recommendations[] = [
                    'transport_type' => $transportType,
                    'action' => 'maintain_price',
                    'reason' => 'Competitive positioning',
                    'suggested_change' => '0%',
                    'expected_impact' => 'Stable market share'
                ];
            }
        }

        return $recommendations;
    }

    private function calculateROIProjections(array $recommendations, array $analytics): array
    {
        $currentRevenue = $analytics['total_revenue'];
        $projections = [];

        foreach ($recommendations as $rec) {
            $impact = 0;

            switch ($rec['impact']) {
                case 'high':
                    $impact = 0.25; // 25% improvement
                    break;
                case 'medium':
                    $impact = 0.15; // 15% improvement
                    break;
                case 'low':
                    $impact = 0.05; // 5% improvement
                    break;
            }

            $additionalRevenue = $currentRevenue * $impact;
            $effort = $rec['effort'] === 'high' ? 50000 : ($rec['effort'] === 'medium' ? 25000 : 10000);

            $projections[] = [
                'recommendation' => $rec['title'],
                'additional_revenue' => round($additionalRevenue, 2),
                'implementation_cost' => $effort,
                'roi' => $effort > 0 ? round(($additionalRevenue / $effort) * 100, 1) . '%' : 'N/A',
                'payback_period_months' => $additionalRevenue > 0 ? round($effort / ($additionalRevenue / 12), 1) : 'N/A'
            ];
        }

        return $projections;
    }

    private function identifyPeakMonth(array $monthlyData): ?string
    {
        if (empty($monthlyData)) return null;

        $maxTrips = max(array_column($monthlyData, 'trip_count'));
        $peakMonthData = array_filter($monthlyData, fn($m) => $m['trip_count'] === $maxTrips);

        if (!empty($peakMonthData)) {
            $peak = reset($peakMonthData);
            $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June',
                          'July', 'August', 'September', 'October', 'November', 'December'];
            return $monthNames[(int) $peak['month']] . ' ' . $peak['year'];
        }

        return null;
    }

    /**
     * Clear monetization analytics cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->logger->info('Monetization analytics cache cleared');
    }
}
