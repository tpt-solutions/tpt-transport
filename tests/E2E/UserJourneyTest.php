<?php

namespace Tests\E2E;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * End-to-end user journeys over the real routes: /controller/action (see Application::parseRoute).
 *
 * Journeys for features the backend does not have yet (payment disputes, offline sync, multi-device
 * trips, group join by invite code, privacy export and account deletion) were removed, not skipped;
 * todo.md lists them.
 */
#[CoversNothing]
class UserJourneyTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();

        $this->testUser = $this->testHelper->createTestUser([
            'first_name' => 'Journey',
            'last_name' => 'Tester',
            'email' => 'journey.tester.' . bin2hex(random_bytes(6)) . '@example.com'
        ]);
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Trip journey: add credit → check balance → start trip → view it → end trip → history
     */
    public function testCompleteUserJourney()
    {
        $creditResponse = $this->testHelper->makeRequest('POST', '/payment/addCredit', [
            'amount' => 25.00,
            'currency' => 'USD',
            'description' => 'Initial account funding'
        ], $this->testToken);
        $this->assertEquals(200, $creditResponse['status']);
        $this->assertArrayHasKey('new_balance', $creditResponse['data']);

        $balanceResponse = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $this->testToken);
        $this->assertEquals(200, $balanceResponse['status']);
        $this->assertArrayHasKey('balance', $balanceResponse['data']);

        $tripResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 40.7128, 'lng' => -74.0060]
        ], $this->testToken);
        $this->assertEquals(201, $tripResponse['status']);
        $tripId = $tripResponse['data']['trip']['id'];

        $showResponse = $this->testHelper->makeRequest('GET', '/trip/show/' . $tripId, [], $this->testToken);
        $this->assertEquals(200, $showResponse['status']);
        $this->assertEquals($tripId, $showResponse['data']['trip']['id']);

        $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
            'end_location' => ['lat' => 40.7589, 'lng' => -73.9851]
        ], $this->testToken);
        $this->assertEquals(200, $endResponse['status']);
        $this->assertEquals('completed', $endResponse['data']['trip']['status']);
        $this->assertArrayHasKey('fare_amount', $endResponse['data']);

        $historyResponse = $this->testHelper->makeRequest('GET', '/trip/history', [], $this->testToken);
        $this->assertEquals(200, $historyResponse['status']);

        $transactionsResponse = $this->testHelper->makeRequest('GET', '/payment/getTransactions', [], $this->testToken);
        $this->assertEquals(200, $transactionsResponse['status']);
    }

    /**
     * Group journey for the owner: create group → add funds → check balance, details and analytics
     */
    public function testGroupManagementJourney()
    {
        $groupResponse = $this->testHelper->makeRequest('POST', '/group/create', [
            'name' => 'Family Transport Group',
            'type' => 'family',
            'description' => 'Shared transport for family members',
            'max_members' => 5
        ], $this->testToken);
        $this->assertEquals(201, $groupResponse['status']);
        $groupId = $groupResponse['data']['group']['id'];

        $fundsResponse = $this->testHelper->makeRequest('POST', '/group/addFunds/' . $groupId, [
            'amount' => 50.00,
            'currency' => 'USD',
            'description' => 'Group contribution'
        ], $this->testToken);
        $this->assertEquals(200, $fundsResponse['status']);

        $balanceResponse = $this->testHelper->makeRequest('GET', '/group/balance/' . $groupId, [], $this->testToken);
        $this->assertEquals(200, $balanceResponse['status']);
        $this->assertArrayHasKey('balance', $balanceResponse['data']);

        $showResponse = $this->testHelper->makeRequest('GET', '/group/show/' . $groupId, [], $this->testToken);
        $this->assertEquals(200, $showResponse['status']);
        $this->assertArrayHasKey('group', $showResponse['data']);

        $analyticsResponse = $this->testHelper->makeRequest('GET', '/group/analytics/' . $groupId, [], $this->testToken);
        $this->assertEquals(200, $analyticsResponse['status']);
        $this->assertArrayHasKey('analytics', $analyticsResponse['data']);
    }

    /**
     * Support journey: pick a category → open ticket → read it → reply → list → resolve → rate
     */
    public function testSupportTicketJourney()
    {
        $categoriesResponse = $this->testHelper->makeRequest('GET', '/support/getCategories', [], $this->testToken);
        $this->assertEquals(200, $categoriesResponse['status']);
        $this->assertNotEmpty($categoriesResponse['data']['categories']);
        $categoryId = $categoriesResponse['data']['categories'][0]['id'];

        $ticketResponse = $this->testHelper->makeRequest('POST', '/support/createTicket', [
            'subject' => 'Trip fare calculation issue',
            'description' => 'The fare for my recent trip seems incorrect.',
            'category_id' => $categoryId
        ], $this->testToken);
        $this->assertEquals(201, $ticketResponse['status']);
        $ticketId = $ticketResponse['data']['ticket_id'];

        $ticketResponse = $this->testHelper->makeRequest('GET', '/support/getTicket/' . $ticketId, [], $this->testToken);
        $this->assertEquals(200, $ticketResponse['status']);
        $this->assertArrayHasKey('ticket', $ticketResponse['data']);
        $this->assertArrayHasKey('messages', $ticketResponse['data']);

        $messageResponse = $this->testHelper->makeRequest('POST', '/support/addMessage/' . $ticketId, [
            'message' => 'I have attached a screenshot of my trip details for reference.'
        ], $this->testToken);
        $this->assertEquals(200, $messageResponse['status']);

        $listResponse = $this->testHelper->makeRequest('GET', '/support/getUserTickets', [], $this->testToken);
        $this->assertEquals(200, $listResponse['status']);
        $this->assertNotEmpty($listResponse['data']['tickets']);

        // Feedback is only accepted once the ticket is resolved
        $resolveResponse = $this->testHelper->makeRequest('PUT', '/support/updateTicketStatus/' . $ticketId, [
            'status' => 'resolved'
        ], $this->testToken);
        $this->assertEquals(200, $resolveResponse['status']);

        $ratingResponse = $this->testHelper->makeRequest('POST', '/support/submitFeedback/' . $ticketId, [
            'rating' => 5
        ], $this->testToken);
        $this->assertEquals(200, $ratingResponse['status']);
    }

    /**
     * Privacy journey: read the user's privacy settings
     */
    public function testPrivacySettingsJourney()
    {
        $settingsResponse = $this->testHelper->makeRequest('GET', '/privacy/getPrivacySettings', [], $this->testToken);
        $this->assertEquals(200, $settingsResponse['status']);
        $this->assertArrayHasKey('privacy_settings', $settingsResponse['data']);
    }
}
