<?php

namespace TPT\Core\Analytics;

use TPT\Core\Database;
use TPT\Core\Logger;
use PDO;

/**
 * Revenue Tracking and Reporting System
 * Tracks all revenue streams and generates financial reports
 */
class RevenueTracker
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
     * Get comprehensive revenue analytics
     *
     * @param string $startDate Start date (Y-m-d)
     * @param string $endDate End date (Y-m-d)
     * @param array $filters Additional filters
     * @return array Revenue analytics data
     */
    public function getRevenueAnalytics(string $startDate, string $endDate, array $filters = []): array
    {
        $cacheKey = "revenue_analytics_{$startDate}_{$endDate}_" . md5(serialize($filters));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $analytics = [
            'summary' => $this->getRevenueSummary($startDate, $endDate, $filters),
            'trends' => $this->getRevenueTrends($startDate, $endDate, $filters),
            'breakdown' => $this->getRevenueBreakdown($startDate, $endDate, $filters),
            'forecast' => $this->getRevenueForecast($startDate, $endDate, $filters),
            'comparison' => $this->getPeriodComparison($startDate, $endDate, $filters),
            'metrics' => $this->getRevenueMetrics($startDate, $endDate, $filters)
        ];

        $this->cache[$cacheKey] = $analytics;
        return $analytics;
    }

    /**
     * Get revenue summary statistics
     */
    private function getRevenueSummary(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                SUM(amount) as total_revenue,
                COUNT(*) as total_transactions,
                AVG(amount) as avg_transaction_value,
                MIN(amount) as min_transaction,
                MAX(amount) as max_transaction,
                COUNT(DISTINCT user_id) as paying_users,
                SUM(CASE WHEN payment_method = 'cash' THEN amount ELSE 0 END) as cash_revenue,
                SUM(CASE WHEN payment_method = 'credit_card' THEN amount ELSE 0 END) as card_revenue,
                SUM(CASE WHEN payment_method = 'balance' THEN amount ELSE 0 END) as balance_revenue,
                SUM(CASE WHEN payment_method = 'qr_gift' THEN amount ELSE 0 END) as gift_revenue
            FROM payments
            WHERE {$whereClause} AND status = 'completed'
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate additional metrics
        $totalRevenue = (float) $result['total_revenue'];
        $totalTransactions = (int) $result['total_transactions'];

        return [
            'total_revenue' => $totalRevenue,
            'total_transactions' => $totalTransactions,
            'average_transaction_value' => $totalTransactions > 0 ? round($totalRevenue / $totalTransactions, 2) : 0,
            'min_transaction' => (float) $result['min_transaction'],
            'max_transaction' => (float) $result['max_transaction'],
            'paying_users' => (int) $result['paying_users'],
            'revenue_per_user' => (int) $result['paying_users'] > 0 ?
                round($totalRevenue / (int) $result['paying_users'], 2) : 0,
            'payment_method_breakdown' => [
                'cash' => (float) $result['cash_revenue'],
                'credit_card' => (float) $result['card_revenue'],
                'balance' => (float) $result['balance_revenue'],
                'qr_gift' => (float) $result['gift_revenue']
            ]
        ];
    }

    /**
     * Get revenue trends over time
     */
    private function getRevenueTrends(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                DATE(created_at) as date,
                SUM(amount) as daily_revenue,
                COUNT(*) as daily_transactions,
                COUNT(DISTINCT user_id) as daily_users,
                AVG(amount) as avg_transaction_value
            FROM payments
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY DATE(created_at)
            ORDER BY date
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($row) {
            return [
                'date' => $row['date'],
                'revenue' => (float) $row['daily_revenue'],
                'transactions' => (int) $row['daily_transactions'],
                'users' => (int) $row['daily_users'],
                'avg_transaction' => round((float) $row['avg_transaction_value'], 2)
            ];
        }, $results);
    }

    /**
     * Get detailed revenue breakdown
     */
    private function getRevenueBreakdown(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Revenue by transport type
        $transportQuery = "
            SELECT
                t.transport_type,
                SUM(p.amount) as revenue,
                COUNT(*) as transactions,
                AVG(p.amount) as avg_fare
            FROM payments p
            JOIN trips t ON p.trip_id = t.id
            WHERE {$whereClause} AND p.status = 'completed'
            GROUP BY t.transport_type
            ORDER BY revenue DESC
        ";

        $stmt = $this->db->prepare($transportQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $transportRevenue = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Revenue by fare type
        $fareQuery = "
            SELECT
                CASE
                    WHEN amount < 2 THEN 'micro'
                    WHEN amount BETWEEN 2 AND 5 THEN 'small'
                    WHEN amount BETWEEN 5 AND 10 THEN 'medium'
                    WHEN amount BETWEEN 10 AND 20 THEN 'large'
                    ELSE 'premium'
                END as fare_range,
                COUNT(*) as transaction_count,
                SUM(amount) as total_revenue,
                AVG(amount) as avg_amount
            FROM payments
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY
                CASE
                    WHEN amount < 2 THEN 'micro'
                    WHEN amount BETWEEN 2 AND 5 THEN 'small'
                    WHEN amount BETWEEN 5 AND 10 THEN 'medium'
                    WHEN amount BETWEEN 10 AND 20 THEN 'large'
                    ELSE 'premium'
                END
            ORDER BY total_revenue DESC
        ";

        $stmt = $this->db->prepare($fareQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $fareBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Revenue by time of day
        $timeQuery = "
            SELECT
                CASE
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 6 AND 11 THEN 'morning'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 12 AND 17 THEN 'afternoon'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 18 AND 23 THEN 'evening'
                    ELSE 'night'
                END as time_period,
                SUM(amount) as revenue,
                COUNT(*) as transactions
            FROM payments
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY
                CASE
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 6 AND 11 THEN 'morning'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 12 AND 17 THEN 'afternoon'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 18 AND 23 THEN 'evening'
                    ELSE 'night'
                END
            ORDER BY revenue DESC
        ";

        $stmt = $this->db->prepare($timeQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $timeBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'by_transport_type' => array_map(function($row) {
                return [
                    'transport_type' => $row['transport_type'],
                    'revenue' => (float) $row['revenue'],
                    'transactions' => (int) $row['transactions'],
                    'avg_fare' => round((float) $row['avg_fare'], 2)
                ];
            }, $transportRevenue),
            'by_fare_range' => array_map(function($row) {
                return [
                    'range' => $row['fare_range'],
                    'transactions' => (int) $row['transaction_count'],
                    'revenue' => (float) $row['total_revenue'],
                    'avg_amount' => round((float) $row['avg_amount'], 2)
                ];
            }, $fareBreakdown),
            'by_time_period' => array_map(function($row) {
                return [
                    'period' => $row['time_period'],
                    'revenue' => (float) $row['revenue'],
                    'transactions' => (int) $row['transactions']
                ];
            }, $timeBreakdown)
        ];
    }

    /**
     * Generate revenue forecast
     */
    private function getRevenueForecast(string $startDate, string $endDate, array $filters): array
    {
        // Get historical data for forecasting
        $historicalQuery = "
            SELECT
                DATE(created_at) as date,
                SUM(amount) as revenue,
                COUNT(*) as transactions
            FROM payments
            WHERE created_at >= DATE(?) - INTERVAL '90 days'
                AND created_at <= DATE(?)
                AND status = 'completed'
            GROUP BY DATE(created_at)
            ORDER BY date DESC
            LIMIT 90
        ";

        $stmt = $this->db->prepare($historicalQuery);
        $stmt->execute([$endDate, $endDate]);
        $historicalData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($historicalData)) {
            return [
                'forecast_period' => '30 days',
                'predicted_revenue' => 0,
                'confidence_level' => 0,
                'forecast_data' => []
            ];
        }

        // Simple moving average forecast
        $recentRevenue = array_slice(array_column($historicalData, 'revenue'), 0, 30);
        $avgDailyRevenue = array_sum($recentRevenue) / count($recentRevenue);

        // Calculate trend (simple linear regression)
        $trend = $this->calculateTrend($historicalData);

        // Generate 30-day forecast
        $forecastData = [];
        $currentDate = strtotime($endDate);

        for ($i = 1; $i <= 30; $i++) {
            $forecastDate = date('Y-m-d', strtotime("+{$i} days", $currentDate));
            $predictedRevenue = max(0, $avgDailyRevenue + ($trend * $i));

            $forecastData[] = [
                'date' => $forecastDate,
                'predicted_revenue' => round($predictedRevenue, 2),
                'confidence_interval' => [
                    'lower' => round($predictedRevenue * 0.8, 2),
                    'upper' => round($predictedRevenue * 1.2, 2)
                ]
            ];
        }

        $totalPredicted = array_sum(array_column($forecastData, 'predicted_revenue'));

        return [
            'forecast_period' => '30 days',
            'predicted_revenue' => round($totalPredicted, 2),
            'avg_daily_revenue' => round($avgDailyRevenue, 2),
            'trend_direction' => $trend > 0 ? 'increasing' : ($trend < 0 ? 'decreasing' : 'stable'),
            'confidence_level' => 0.75, // Simplified confidence level
            'forecast_data' => $forecastData
        ];
    }

    /**
     * Compare revenue with previous periods
     */
    private function getPeriodComparison(string $startDate, string $endDate, array $filters): array
    {
        $currentPeriod = $this->getRevenueSummary($startDate, $endDate, $filters);

        // Calculate previous period dates
        $periodDays = (strtotime($endDate) - strtotime($startDate)) / (60 * 60 * 24) + 1;
        $previousStart = date('Y-m-d', strtotime($startDate) - ($periodDays * 24 * 60 * 60));
        $previousEnd = date('Y-m-d', strtotime($endDate) - ($periodDays * 24 * 60 * 60));

        $previousPeriod = $this->getRevenueSummary($previousStart, $previousEnd, $filters);

        $comparison = [];
        foreach ($currentPeriod as $key => $value) {
            if (is_numeric($value) && isset($previousPeriod[$key]) && $previousPeriod[$key] > 0) {
                $change = (($value - $previousPeriod[$key]) / $previousPeriod[$key]) * 100;
                $comparison[$key] = [
                    'current' => $value,
                    'previous' => $previousPeriod[$key],
                    'change_percent' => round($change, 2),
                    'change_direction' => $change > 0 ? 'increase' : ($change < 0 ? 'decrease' : 'no_change')
                ];
            } else {
                $comparison[$key] = [
                    'current' => $value,
                    'previous' => $previousPeriod[$key] ?? 0,
                    'change_percent' => null,
                    'change_direction' => 'n/a'
                ];
            }
        }

        return [
            'current_period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'data' => $currentPeriod
            ],
            'previous_period' => [
                'start_date' => $previousStart,
                'end_date' => $previousEnd,
                'data' => $previousPeriod
            ],
            'comparison' => $comparison
        ];
    }

    /**
     * Get advanced revenue metrics
     */
    private function getRevenueMetrics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                -- Customer metrics
                COUNT(DISTINCT user_id) as total_customers,
                AVG(customer_revenue) as avg_customer_value,
                PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY customer_revenue) as top_5_percent_customer_value,

                -- Transaction metrics
                AVG(amount) as avg_transaction_value,
                STDDEV(amount) as transaction_volatility,
                COUNT(CASE WHEN amount > (SELECT AVG(amount) FROM payments WHERE {$whereClause}) THEN 1 END) as high_value_transactions,

                -- Time-based metrics
                EXTRACT(EPOCH FROM (MAX(created_at) - MIN(created_at))) / 86400 as revenue_period_days,
                SUM(amount) / (EXTRACT(EPOCH FROM (MAX(created_at) - MIN(created_at))) / 86400) as daily_run_rate,

                -- Growth metrics
                CORR(datediff, amount) as revenue_trend_correlation

            FROM (
                SELECT
                    user_id,
                    amount,
                    created_at,
                    EXTRACT(EPOCH FROM (created_at - (SELECT MIN(created_at) FROM payments WHERE {$whereClause}))) / 86400 as datediff,
                    SUM(amount) OVER (PARTITION BY user_id) as customer_revenue
                FROM payments
                WHERE {$whereClause} AND status = 'completed'
            ) revenue_data
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'customer_metrics' => [
                'total_customers' => (int) $result['total_customers'],
                'avg_customer_value' => round((float) $result['avg_customer_value'], 2),
                'top_5_percent_customer_value' => round((float) $result['top_5_percent_customer_value'], 2)
            ],
            'transaction_metrics' => [
                'avg_transaction_value' => round((float) $result['avg_transaction_value'], 2),
                'transaction_volatility' => round((float) $result['transaction_volatility'], 2),
                'high_value_transactions' => (int) $result['high_value_transactions']
            ],
            'growth_metrics' => [
                'revenue_period_days' => round((float) $result['revenue_period_days'], 2),
                'daily_run_rate' => round((float) $result['daily_run_rate'], 2),
                'trend_correlation' => round((float) $result['revenue_trend_correlation'], 4)
            ]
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

    private function calculateTrend(array $data): float
    {
        if (count($data) < 2) return 0;

        $n = count($data);
        $sumX = $sumY = $sumXY = $sumXX = 0;

        foreach ($data as $i => $row) {
            $x = $i; // Day index
            $y = (float) $row['revenue'];

            $sumX += $x;
            $sumY += $y;
            $sumXY += $x * $y;
            $sumXX += $x * $x;
        }

        // Calculate slope using linear regression
        $slope = ($n * $sumXY - $sumX * $sumY) / ($n * $sumXX - $sumX * $sumX);

        return $slope;
    }

    /**
     * Export revenue data for external analysis
     */
    public function exportRevenueData(string $startDate, string $endDate, array $filters = []): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                p.id,
                p.user_id,
                p.amount,
                p.currency,
                p.payment_method,
                p.status,
                p.created_at,
                t.transport_type,
                t.distance_km,
                t.duration_minutes,
                u.email as user_email,
                u.first_name,
                u.last_name
            FROM payments p
            LEFT JOIN trips t ON p.trip_id = t.id
            LEFT JOIN users u ON p.user_id = u.id
            WHERE {$whereClause}
            ORDER BY p.created_at DESC
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($row) {
            return [
                'payment_id' => $row['id'],
                'user_id' => $row['user_id'],
                'user_email' => $row['user_email'],
                'user_name' => trim($row['first_name'] . ' ' . $row['last_name']),
                'amount' => (float) $row['amount'],
                'currency' => $row['currency'],
                'payment_method' => $row['payment_method'],
                'status' => $row['status'],
                'transport_type' => $row['transport_type'],
                'distance_km' => (float) $row['distance_km'],
                'duration_minutes' => (int) $row['duration_minutes'],
                'created_at' => $row['created_at']
            ];
        }, $results);
    }

    /**
     * Clear revenue cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->logger->info('Revenue analytics cache cleared');
    }
}
