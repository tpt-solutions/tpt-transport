<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Integration tests for Payment API endpoints
 */
class PaymentIntegrationTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        // Skipped, not deleted: written against REST paths (/payments, /payments/{id}/refund) the app does not expose; rewrite against /api/payment/{action} (todo.md, integration triage).
        $this->markTestSkipped('written against REST paths (/payments, /payments/{id}/refund) the app does not expose; rewrite against /api/payment/{action}');

        $this->testHelper = new TestHelper();

        // Create test user
        $this->testUser = $this->testHelper->createTestUser();
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Test adding funds to user balance
     */
    public function testAddFunds()
    {
        $paymentData = [
            'amount' => 25.50,
            'currency' => 'USD',
            'payment_method' => 'credit_card',
            'description' => 'Test payment'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('payment', $response['data']);
        $this->assertArrayHasKey('transaction_id', $response['data']['payment']);
        $this->assertEquals($paymentData['amount'], $response['data']['payment']['amount']);
        $this->assertEquals('pending', $response['data']['payment']['status']);
    }

    /**
     * Test getting user balance
     */
    public function testGetUserBalance()
    {
        $response = $this->testHelper->makeRequest('GET', '/payments/balance', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('balance', $response['data']);
        $this->assertArrayHasKey('currency', $response['data']);
        $this->assertArrayHasKey('available', $response['data']['balance']);
        $this->assertArrayHasKey('pending', $response['data']['balance']);
    }

    /**
     * Test getting payment history
     */
    public function testGetPaymentHistory()
    {
        // Create a test payment first
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 15.00);

        $response = $this->testHelper->makeRequest('GET', '/payments/history', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payments', $response['data']);
        $this->assertArrayHasKey('pagination', $response['data']);
        $this->assertIsArray($response['data']['payments']);
    }

    /**
     * Test payment validation
     */
    public function testPaymentValidation()
    {
        $invalidPaymentData = [
            'amount' => -10.00, // Negative amount
            'currency' => 'INVALID',
            'payment_method' => 'invalid_method'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments', $invalidPaymentData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('amount', $response['data']['errors']);
        $this->assertArrayHasKey('currency', $response['data']['errors']);
    }

    /**
     * Test payment method validation
     */
    public function testPaymentMethodValidation()
    {
        $paymentData = [
            'amount' => 10.00,
            'currency' => 'USD',
            'payment_method' => 'invalid_method'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('payment_method', $response['data']['errors']);
    }

    /**
     * Test credit card payment processing
     */
    public function testCreditCardPayment()
    {
        $paymentData = [
            'amount' => 20.00,
            'currency' => 'USD',
            'payment_method' => 'credit_card',
            'card_details' => [
                'number' => '4111111111111111',
                'expiry_month' => '12',
                'expiry_year' => '2025',
                'cvv' => '123'
            ]
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/credit-card', $paymentData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('payment', $response['data']);
        $this->assertEquals('credit_card', $response['data']['payment']['payment_method']);
    }

    /**
     * Test PayPal payment processing
     */
    public function testPayPalPayment()
    {
        $paymentData = [
            'amount' => 15.00,
            'currency' => 'USD',
            'payment_method' => 'paypal',
            'paypal_order_id' => 'PAYPAL_TEST_ORDER_' . time()
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/paypal', $paymentData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('payment', $response['data']);
        $this->assertEquals('paypal', $response['data']['payment']['payment_method']);
    }

    /**
     * Test QR code gift payment
     */
    public function testQRCodeGiftPayment()
    {
        $giftData = [
            'amount' => 5.00,
            'recipient_email' => 'recipient@example.com',
            'message' => 'Happy birthday!'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/gift', $giftData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('gift', $response['data']);
        $this->assertArrayHasKey('qr_code', $response['data']);
        $this->assertEquals(5.00, $response['data']['gift']['amount']);
    }

    /**
     * Test QR code gift validation (amount limit)
     */
    public function testQRCodeGiftLimit()
    {
        $giftData = [
            'amount' => 25.00, // Over limit
            'recipient_email' => 'recipient@example.com'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/gift', $giftData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('amount', $response['data']['errors']);
    }

    /**
     * Test redeeming QR code gift
     */
    public function testRedeemQRCodeGift()
    {
        // First create a gift
        $giftData = [
            'amount' => 5.00,
            'recipient_email' => 'recipient@example.com'
        ];

        $giftResponse = $this->testHelper->makeRequest('POST', '/payments/gift', $giftData, $this->testToken);
        $qrCode = $giftResponse['data']['qr_code'];

        // Create another user to redeem the gift
        $recipientUser = $this->testHelper->createTestUser([
            'email' => 'recipient@example.com'
        ]);

        $redeemData = [
            'qr_code' => $qrCode
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/redeem', $redeemData, $recipientUser['token']);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('redemption', $response['data']);
        $this->assertEquals(5.00, $response['data']['redemption']['amount']);
    }

    /**
     * Test payment refund
     */
    public function testPaymentRefund()
    {
        // Create a payment first
        $payment = $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00);

        $refundData = [
            'amount' => 5.00,
            'reason' => 'Customer request'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/' . $payment['payment']['id'] . '/refund', $refundData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('refund', $response['data']);
        $this->assertEquals(5.00, $response['data']['refund']['amount']);
    }

    /**
     * Test payment status update
     */
    public function testPaymentStatusUpdate()
    {
        // Create a payment first
        $payment = $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00);

        $statusData = [
            'status' => 'completed',
            'transaction_id' => 'TXN_' . time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/payments/' . $payment['payment']['id'] . '/status', $statusData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payment', $response['data']);
        $this->assertEquals('completed', $response['data']['payment']['status']);
    }

    /**
     * Test payment filtering
     */
    public function testPaymentFiltering()
    {
        // Create payments with different statuses
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00, ['status' => 'completed']);
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 15.00, ['status' => 'pending']);

        $response = $this->testHelper->makeRequest('GET', '/payments/history?status=completed', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payments', $response['data']);

        // All returned payments should have status 'completed'
        foreach ($response['data']['payments'] as $payment) {
            $this->assertEquals('completed', $payment['status']);
        }
    }

    /**
     * Test payment pagination
     */
    public function testPaymentPagination()
    {
        // Create multiple payments
        for ($i = 0; $i < 5; $i++) {
            $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00 + $i);
        }

        $response = $this->testHelper->makeRequest('GET', '/payments/history?limit=2&page=1', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payments', $response['data']);
        $this->assertArrayHasKey('pagination', $response['data']);
        $this->assertCount(2, $response['data']['payments']);
    }

    /**
     * Test payment export
     */
    public function testPaymentExport()
    {
        // Create some payments first
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00);
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 15.00);

        $response = $this->testHelper->makeRequest('GET', '/payments/export?format=json', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payments', $response['data']);
        $this->assertIsArray($response['data']['payments']);
        $this->assertGreaterThan(0, count($response['data']['payments']));
    }

    /**
     * Test payment statistics
     */
    public function testPaymentStatistics()
    {
        // Create some payments
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00, ['status' => 'completed']);
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 15.00, ['status' => 'completed']);
        $this->testHelper->createTestPayment($this->testUser['user']['id'], 20.00, ['status' => 'pending']);

        $response = $this->testHelper->makeRequest('GET', '/payments/statistics', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('statistics', $response['data']);
        $this->assertArrayHasKey('total_payments', $response['data']['statistics']);
        $this->assertArrayHasKey('total_amount', $response['data']['statistics']);
        $this->assertArrayHasKey('completed_payments', $response['data']['statistics']);
    }

    /**
     * Test insufficient balance for payment
     */
    public function testInsufficientBalance()
    {
        $paymentData = [
            'amount' => 1000.00, // Large amount
            'currency' => 'USD',
            'payment_method' => 'balance',
            'description' => 'Test large payment'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $this->testToken);

        $this->assertEquals(402, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
        $this->assertStringContainsString('insufficient', strtolower($response['data']['error']));
    }

    /**
     * Test payment webhook handling
     */
    public function testPaymentWebhook()
    {
        $webhookData = [
            'event_type' => 'payment.completed',
            'payment_id' => 'test_payment_' . time(),
            'amount' => 25.00,
            'currency' => 'USD',
            'status' => 'completed',
            'signature' => 'test_signature'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/webhook/stripe', $webhookData);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
    }

    /**
     * Test payment dispute handling
     */
    public function testPaymentDispute()
    {
        // Create a payment first
        $payment = $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00);

        $disputeData = [
            'reason' => 'Product not received',
            'description' => 'I did not receive the service'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/' . $payment['payment']['id'] . '/dispute', $disputeData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('dispute', $response['data']);
        $this->assertEquals('Product not received', $response['data']['dispute']['reason']);
    }

    /**
     * Test payment method management
     */
    public function testPaymentMethodManagement()
    {
        $methodData = [
            'type' => 'credit_card',
            'card_number' => '4111111111111111',
            'expiry_month' => '12',
            'expiry_year' => '2025',
            'cvv' => '123',
            'cardholder_name' => 'Test User'
        ];

        $response = $this->testHelper->makeRequest('POST', '/payments/methods', $methodData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('payment_method', $response['data']);
        $this->assertEquals('credit_card', $response['data']['payment_method']['type']);
    }

    /**
     * Test getting saved payment methods
     */
    public function testGetPaymentMethods()
    {
        $response = $this->testHelper->makeRequest('GET', '/payments/methods', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('payment_methods', $response['data']);
        $this->assertIsArray($response['data']['payment_methods']);
    }

    /**
     * Test deleting payment method
     */
    public function testDeletePaymentMethod()
    {
        // First create a payment method
        $methodData = [
            'type' => 'credit_card',
            'card_number' => '4111111111111111',
            'expiry_month' => '12',
            'expiry_year' => '2025',
            'cvv' => '123',
            'cardholder_name' => 'Test User'
        ];

        $createResponse = $this->testHelper->makeRequest('POST', '/payments/methods', $methodData, $this->testToken);
        $methodId = $createResponse['data']['payment_method']['id'];

        // Now delete it
        $response = $this->testHelper->makeRequest('DELETE', '/payments/methods/' . $methodId, [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
    }

    /**
     * Test payment receipt generation
     */
    public function testPaymentReceipt()
    {
        // Create a payment first
        $payment = $this->testHelper->createTestPayment($this->testUser['user']['id'], 10.00);

        $response = $this->testHelper->makeRequest('GET', '/payments/' . $payment['payment']['id'] . '/receipt', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('receipt', $response['data']);
        $this->assertArrayHasKey('payment', $response['data']['receipt']);
        $this->assertArrayHasKey('user', $response['data']['receipt']);
    }
}
