<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Credit balance, transfers and history over the real routes: /api/payment/{action}.
 *
 * Replaces the earlier REST-shaped version. Card, PayPal and refund-by-gateway flows are not
 * tested here: no payment gateway is configured in the test environment. Gift and cash-payment
 * flows are covered only for their access rules.
 */
#[CoversNothing]
class PaymentIntegrationTest extends TestCase
{
    private TestHelper $testHelper;
    private string $token;
    private array $user;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $created = $this->testHelper->createTestUser();
        $this->token = $created['token'];
        $this->user = $created['user'];
    }

    public function testAddCreditRaisesBalance(): void
    {
        $add = $this->testHelper->makeRequest('POST', '/payment/addCredit', ['amount' => 25, 'currency' => 'USD'], $this->token);
        $this->assertSame(200, $add['status']);

        $balance = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $this->token);
        $this->assertSame(200, $balance['status']);
        $this->assertEqualsWithDelta(25.0, (float) $balance['data']['balance']['amount'], 0.001);
    }

    public function testAddCreditValidatesAmount(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/payment/addCredit', ['amount' => 0], $this->token);

        $this->assertSame(422, $response['status']);
        $this->assertArrayHasKey('amount', $response['data']['errors']);
    }

    public function testBalanceSummaryIsReturned(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertArrayHasKey('summary', $response['data']);
    }

    public function testTransferMovesCreditToAnotherUser(): void
    {
        $recipient = $this->testHelper->createTestUser();
        $this->testHelper->makeRequest('POST', '/payment/addCredit', ['amount' => 20], $this->token);

        $transfer = $this->testHelper->makeRequest('POST', '/payment/transferCredit', [
            'to_user_id' => $recipient['user']['id'],
            'amount' => 7,
            'currency' => 'USD',
        ], $this->token);
        $this->assertSame(200, $transfer['status']);

        $recipientBalance = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $recipient['token']);
        $this->assertEqualsWithDelta(7.0, (float) $recipientBalance['data']['balance']['amount'], 0.001);
    }

    public function testCannotTransferToYourself(): void
    {
        $this->testHelper->makeRequest('POST', '/payment/addCredit', ['amount' => 5], $this->token);

        $response = $this->testHelper->makeRequest('POST', '/payment/transferCredit', [
            'to_user_id' => $this->user['id'],
            'amount' => 1,
        ], $this->token);

        $this->assertSame(400, $response['status']);
    }

    public function testTransferWithoutFundsIsRefused(): void
    {
        $recipient = $this->testHelper->createTestUser();

        $response = $this->testHelper->makeRequest('POST', '/payment/transferCredit', [
            'to_user_id' => $recipient['user']['id'],
            'amount' => 5,
        ], $this->token);

        $this->assertNotSame(200, $response['status'], 'A transfer above the balance must not succeed');
    }

    public function testTransactionHistoryIsPaginated(): void
    {
        $this->testHelper->makeRequest('POST', '/payment/addCredit', ['amount' => 3], $this->token);

        $response = $this->testHelper->makeRequest('GET', '/payment/getTransactions?page=1&per_page=5', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertArrayHasKey('pagination', $response['data']);
        $this->assertSame(5, $response['data']['pagination']['per_page']);
    }

    public function testGiftHistoryStartsEmpty(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getGiftHistory', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertSame([], $response['data']['gifts']);
    }

    public function testPaymentMethodsAreListed(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getMethods', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertArrayHasKey('methods', $response['data']);
    }

    public function testStatsRequireAnalyticsPermission(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getStats', [], $this->token);

        $this->assertSame(403, $response['status']);
    }

    public function testRefundRequiresSystemAdmin(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/payment/processRefund', [
            'transaction_id' => '00000000-0000-0000-0000-000000000000',
            'amount' => 1,
        ], $this->token);

        $this->assertSame(403, $response['status']);
    }

    public function testCashPaymentsAreForDrivers(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/payment/processCashPayment', [
            'user_id' => $this->user['id'],
            'amount' => 4,
            'trip_id' => '00000000-0000-0000-0000-000000000000',
            'id_photo' => 'aGVsbG8=',
        ], $this->token);

        $this->assertSame(403, $response['status']);
    }

    public function testCashQueueRequiresReconcilePermission(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getCashPaymentQueue', [], $this->token);

        $this->assertSame(403, $response['status']);
    }

    public function testPaymentRoutesNeedAToken(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/payment/getBalance');

        $this->assertSame(401, $response['status']);
    }
}
