<?php
namespace TPT\Core\Payment;

/**
 * Payment Gateway Interface
 * Abstract base class for payment gateway implementations
 */
abstract class PaymentGateway
{
    protected $config;
    protected $logger;

    public function __construct($config = [])
    {
        $this->config = $config;
        $this->logger = new \TPT\Core\Logger();
    }

    /**
     * Process a payment
     */
    abstract public function processPayment($amount, $currency, $paymentData);

    /**
     * Refund a payment
     */
    abstract public function refundPayment($transactionId, $amount, $reason = '');

    /**
     * Get payment status
     */
    abstract public function getPaymentStatus($transactionId);

    /**
     * Validate webhook signature
     */
    abstract public function validateWebhook($payload, $signature);

    /**
     * Get gateway name
     */
    abstract public function getName();

    /**
     * Check if gateway is available
     */
    public function isAvailable()
    {
        return true;
    }

    /**
     * Get supported currencies
     */
    public function getSupportedCurrencies()
    {
        return ['USD'];
    }

    /**
     * Format amount for gateway
     */
    protected function formatAmount($amount, $currency = 'USD')
    {
        // Convert to smallest currency unit (cents for USD)
        return (int) round($amount * 100);
    }

    /**
     * Log payment event
     */
    protected function logPayment($event, $data)
    {
        $this->logger->info("Payment Gateway - {$this->getName()}: {$event}", $data);
    }
}
?>
