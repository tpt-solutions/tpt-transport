<?php

namespace Tests\E2E;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * End-to-end tests for complete user journeys
 * Simulates real user flows from registration to trip completion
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

        // Create test user for the journey
        $this->testUser = $this->testHelper->createTestUser([
            'first_name' => 'Journey',
            'last_name' => 'Tester',
            'email' => 'journey.tester.' . time() . '@example.com'
        ]);
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Complete user journey: Registration → Add Funds → Book Trip → Complete Trip
     */
    public function testCompleteUserJourney()
    {
        // Step 1: User registration (already done in setUp)
        $this->assertNotNull($this->testUser);
        $this->assertNotNull($this->testToken);

        // Step 2: Add funds to account
        $paymentData = [
            'amount' => 25.00,
            'currency' => 'USD',
            'payment_method' => 'credit_card',
            'description' => 'Initial account funding'
        ];

        $paymentResponse = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $this->testToken);
        $this->assertEquals(201, $paymentResponse['status']);
        $this->assertArrayHasKey('payment', $paymentResponse['data']);

        // Step 3: Check balance
        $balanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $this->testToken);
        $this->assertEquals(200, $balanceResponse['status']);
        $this->assertGreaterThanOrEqual(25.00, $balanceResponse['data']['balance']['available']);

        // Step 4: Start a trip
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $tripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $this->testToken);
        $this->assertEquals(201, $tripResponse['status']);
        $this->assertArrayHasKey('trip', $tripResponse['data']);
        $this->assertArrayHasKey('qr_code', $tripResponse['data']);

        $tripId = $tripResponse['data']['trip']['id'];

        // Step 5: Get trip QR code
        $qrResponse = $this->testHelper->makeRequest('GET', '/trips/' . $tripId . '/qr', [], $this->testToken);
        $this->assertEquals(200, $qrResponse['status']);
        $this->assertArrayHasKey('qr_code', $qrResponse['data']);
        $this->assertArrayHasKey('expires_at', $qrResponse['data']);

        // Step 6: Complete the trip
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $tripId . '/complete', $completionData, $this->testToken);
        $this->assertEquals(200, $completionResponse['status']);
        $this->assertEquals('completed', $completionResponse['data']['trip']['status']);
        $this->assertArrayHasKey('fare_amount', $completionResponse['data']['trip']);

        // Step 7: Check updated balance
        $finalBalanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $this->testToken);
        $this->assertEquals(200, $finalBalanceResponse['status']);

        // Step 8: View trip history
        $tripsResponse = $this->testHelper->makeRequest('GET', '/trips', [], $this->testToken);
        $this->assertEquals(200, $tripsResponse['status']);
        $this->assertArrayHasKey('trips', $tripsResponse['data']);
        $this->assertCount(1, $tripsResponse['data']['trips']);

        // Step 9: View payment history
        $paymentsResponse = $this->testHelper->makeRequest('GET', '/payments/history', [], $this->testToken);
        $this->assertEquals(200, $paymentsResponse['status']);
        $this->assertArrayHasKey('payments', $paymentsResponse['data']);

        // Verify the journey was successful
        $this->assertLessThan(25.00, $finalBalanceResponse['data']['balance']['available']); // Balance decreased due to fare
        $this->assertEquals('completed', $tripsResponse['data']['trips'][0]['status']);
    }

    /**
     * Group management journey: Create Group → Invite Members → Share Balance
     */
    public function testGroupManagementJourney()
    {
        // Step 1: Create a group
        $groupData = [
            'name' => 'Family Transport Group',
            'description' => 'Shared transport for family members',
            'max_members' => 5
        ];

        $groupResponse = $this->testHelper->makeRequest('POST', '/groups', $groupData, $this->testToken);
        $this->assertEquals(201, $groupResponse['status']);
        $this->assertArrayHasKey('invite_code', $groupResponse['data']);

        $groupId = $groupResponse['data']['group']['id'];
        $inviteCode = $groupResponse['data']['invite_code'];

        // Step 2: Add funds to group balance
        $contributionData = [
            'amount' => 50.00,
            'description' => 'Group contribution'
        ];

        $contributionResponse = $this->testHelper->makeRequest('POST', '/groups/' . $groupId . '/balance', $contributionData, $this->testToken);
        $this->assertEquals(201, $contributionResponse['status']);

        // Step 3: Create and invite another user
        $memberUser = $this->testHelper->createTestUser([
            'email' => 'group.member.' . time() . '@example.com'
        ]);

        $joinData = [
            'invite_code' => $inviteCode
        ];

        $joinResponse = $this->testHelper->makeRequest('POST', '/groups/join', $joinData, $memberUser['token']);
        $this->assertEquals(200, $joinResponse['status']);

        // Step 4: Check group members
        $groupDetailsResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId, [], $this->testToken);
        $this->assertEquals(200, $groupDetailsResponse['status']);
        $this->assertCount(2, $groupDetailsResponse['data']['group']['members']);

        // Step 5: Check group balance
        $groupBalanceResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId . '/balance', [], $this->testToken);
        $this->assertEquals(200, $groupBalanceResponse['status']);
        $this->assertEquals(50.00, $groupBalanceResponse['data']['balance']['available']);

        // Step 6: Member creates a trip using group balance
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus',
            'use_group_balance' => true
        ];

        $memberTripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $memberUser['token']);
        $this->assertEquals(201, $memberTripResponse['status']);

        // Step 7: Complete the trip
        $memberTripId = $memberTripResponse['data']['trip']['id'];
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $memberCompletionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $memberTripId . '/complete', $completionData, $memberUser['token']);
        $this->assertEquals(200, $memberCompletionResponse['status']);

        // Step 8: Verify group balance was used
        $finalGroupBalanceResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId . '/balance', [], $this->testToken);
        $this->assertEquals(200, $finalGroupBalanceResponse['status']);
        $this->assertLessThan(50.00, $finalGroupBalanceResponse['data']['balance']['available']); // Balance decreased

        // Step 9: Check group analytics
        $analyticsResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId . '/analytics', [], $this->testToken);
        $this->assertEquals(200, $analyticsResponse['status']);
        $this->assertArrayHasKey('analytics', $analyticsResponse['data']);
    }

    /**
     * Support ticket journey: Create Ticket → Agent Response → Resolution
     */
    public function testSupportTicketJourney()
    {
        // Step 1: Create a support ticket
        $ticketData = [
            'subject' => 'Trip fare calculation issue',
            'description' => 'The fare for my recent trip seems incorrect. I traveled 5km but was charged for 10km.',
            'category' => 'billing',
            'priority' => 'medium'
        ];

        $ticketResponse = $this->testHelper->makeRequest('POST', '/support/tickets', $ticketData, $this->testToken);
        $this->assertEquals(201, $ticketResponse['status']);
        $this->assertArrayHasKey('ticket', $ticketResponse['data']);

        $ticketId = $ticketResponse['data']['ticket']['id'];

        // Step 2: Check ticket status
        $ticketStatusResponse = $this->testHelper->makeRequest('GET', '/support/tickets/' . $ticketId, [], $this->testToken);
        $this->assertEquals(200, $ticketStatusResponse['status']);
        $this->assertEquals('open', $ticketStatusResponse['data']['ticket']['status']);

        // Step 3: Add message to ticket
        $messageData = [
            'message' => 'I have attached a screenshot of my trip details for reference.',
            'is_internal' => false
        ];

        $messageResponse = $this->testHelper->makeRequest('POST', '/support/tickets/' . $ticketId . '/messages', $messageData, $this->testToken);
        $this->assertEquals(201, $messageResponse['status']);

        // Step 4: Check ticket messages
        $messagesResponse = $this->testHelper->makeRequest('GET', '/support/tickets/' . $ticketId . '/messages', [], $this->testToken);
        $this->assertEquals(200, $messagesResponse['status']);
        $this->assertCount(2, $messagesResponse['data']['messages']); // Original + new message

        // Step 5: Update ticket priority
        $updateData = [
            'priority' => 'high'
        ];

        $updateResponse = $this->testHelper->makeRequest('PUT', '/support/tickets/' . $ticketId, $updateData, $this->testToken);
        $this->assertEquals(200, $updateResponse['status']);
        $this->assertEquals('high', $updateResponse['data']['ticket']['priority']);

        // Step 6: View user's ticket list
        $ticketsListResponse = $this->testHelper->makeRequest('GET', '/support/tickets', [], $this->testToken);
        $this->assertEquals(200, $ticketsListResponse['status']);
        $this->assertCount(1, $ticketsListResponse['data']['tickets']);

        // Step 7: Rate the support experience (simulate resolution)
        $ratingData = [
            'rating' => 5,
            'feedback' => 'Issue was resolved quickly and professionally.'
        ];

        $ratingResponse = $this->testHelper->makeRequest('POST', '/support/tickets/' . $ticketId . '/rate', $ratingData, $this->testToken);
        $this->assertEquals(200, $ratingResponse['status']);
    }

    /**
     * Multi-device synchronization journey: Phone → Wear OS → Web
     */
    public function testMultiDeviceSynchronizationJourney()
    {
        // Step 1: User starts trip on phone
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $phoneTripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $this->testToken);
        $this->assertEquals(201, $phoneTripResponse['status']);

        $tripId = $phoneTripResponse['data']['trip']['id'];

        // Step 2: Simulate Wear OS requesting QR code
        $wearQRResponse = $this->testHelper->makeRequest('GET', '/trips/' . $tripId . '/qr', [], $this->testToken);
        $this->assertEquals(200, $wearQRResponse['status']);
        $this->assertArrayHasKey('qr_code', $wearQRResponse['data']);

        // Step 3: Simulate Wear OS completing trip
        $wearCompletionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code',
            'device_type' => 'wear_os'
        ];

        $wearCompletionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $tripId . '/complete', $wearCompletionData, $this->testToken);
        $this->assertEquals(200, $wearCompletionResponse['status']);

        // Step 4: Check trip status from web app
        $webTripResponse = $this->testHelper->makeRequest('GET', '/trips/' . $tripId, [], $this->testToken);
        $this->assertEquals(200, $webTripResponse['status']);
        $this->assertEquals('completed', $webTripResponse['data']['trip']['status']);
        $this->assertEquals('wear_os', $webTripResponse['data']['trip']['completed_by_device']);

        // Step 5: Check balance synchronization
        $balanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $this->testToken);
        $this->assertEquals(200, $balanceResponse['status']);
        $this->assertArrayHasKey('last_sync', $balanceResponse['data']);

        // Step 6: View trip history across devices
        $tripsResponse = $this->testHelper->makeRequest('GET', '/trips?device=wear_os', [], $this->testToken);
        $this->assertEquals(200, $tripsResponse['status']);
    }

    /**
     * Payment dispute and refund journey
     */
    public function testPaymentDisputeJourney()
    {
        // Step 1: Make a payment
        $paymentData = [
            'amount' => 15.00,
            'currency' => 'USD',
            'payment_method' => 'credit_card',
            'description' => 'Test payment for dispute'
        ];

        $paymentResponse = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $this->testToken);
        $this->assertEquals(201, $paymentResponse['status']);

        $paymentId = $paymentResponse['data']['payment']['id'];

        // Step 2: Create a dispute
        $disputeData = [
            'reason' => 'Product not received',
            'description' => 'I was charged but the service was not provided correctly.',
            'evidence' => [
                'trip_id' => null,
                'amount_disputed' => 15.00
            ]
        ];

        $disputeResponse = $this->testHelper->makeRequest('POST', '/payments/' . $paymentId . '/dispute', $disputeData, $this->testToken);
        $this->assertEquals(201, $disputeResponse['status']);
        $this->assertArrayHasKey('dispute', $disputeResponse['data']);

        $disputeId = $disputeResponse['data']['dispute']['id'];

        // Step 3: Check dispute status
        $disputeStatusResponse = $this->testHelper->makeRequest('GET', '/payments/disputes/' . $disputeId, [], $this->testToken);
        $this->assertEquals(200, $disputeStatusResponse['status']);
        $this->assertEquals('open', $disputeStatusResponse['data']['dispute']['status']);

        // Step 4: Add evidence to dispute
        $evidenceData = [
            'type' => 'receipt',
            'description' => 'Payment receipt showing incorrect charge',
            'file_url' => 'https://example.com/evidence/receipt.pdf'
        ];

        $evidenceResponse = $this->testHelper->makeRequest('POST', '/payments/disputes/' . $disputeId . '/evidence', $evidenceData, $this->testToken);
        $this->assertEquals(201, $evidenceResponse['status']);

        // Step 5: Check dispute with evidence
        $disputeWithEvidenceResponse = $this->testHelper->makeRequest('GET', '/payments/disputes/' . $disputeId, [], $this->testToken);
        $this->assertEquals(200, $disputeWithEvidenceResponse['status']);
        $this->assertCount(1, $disputeWithEvidenceResponse['data']['dispute']['evidence']);

        // Step 6: Process refund (simulate admin action)
        $refundData = [
            'amount' => 15.00,
            'reason' => 'Customer dispute resolved',
            'processed_by' => 'admin'
        ];

        $refundResponse = $this->testHelper->makeRequest('POST', '/payments/' . $paymentId . '/refund', $refundData, $this->testToken);
        $this->assertEquals(200, $refundResponse['status']);

        // Step 7: Check final balance
        $finalBalanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $this->testToken);
        $this->assertEquals(200, $finalBalanceResponse['status']);
        // Balance should be restored due to refund
    }

    /**
     * Privacy and data management journey
     */
    public function testPrivacyManagementJourney()
    {
        // Step 1: Update privacy settings
        $privacyData = [
            'location_tracking' => false,
            'data_sharing' => false,
            'marketing_emails' => false,
            'analytics_tracking' => true
        ];

        $privacyResponse = $this->testHelper->makeRequest('PUT', '/privacy/settings', $privacyData, $this->testToken);
        $this->assertEquals(200, $privacyResponse['status']);

        // Step 2: Request data export
        $exportResponse = $this->testHelper->makeRequest('POST', '/privacy/export', [], $this->testToken);
        $this->assertEquals(201, $exportResponse['status']);
        $this->assertArrayHasKey('export_id', $exportResponse['data']);

        $exportId = $exportResponse['data']['export_id'];

        // Step 3: Check export status
        $exportStatusResponse = $this->testHelper->makeRequest('GET', '/privacy/export/' . $exportId, [], $this->testToken);
        $this->assertEquals(200, $exportStatusResponse['status']);
        $this->assertArrayHasKey('status', $exportStatusResponse['data']);

        // Step 4: Delete account (soft delete)
        $deleteData = [
            'reason' => 'Testing account deletion',
            'confirmation' => true
        ];

        $deleteResponse = $this->testHelper->makeRequest('DELETE', '/privacy/account', $deleteData, $this->testToken);
        $this->assertEquals(200, $deleteResponse['status']);

        // Step 5: Verify account is deactivated
        $profileResponse = $this->testHelper->makeRequest('GET', '/user/profile', [], $this->testToken);
        $this->assertEquals(200, $profileResponse['status']);
        $this->assertEquals('deactivated', $profileResponse['data']['user']['status']);
    }

    /**
     * Offline to online synchronization journey
     */
    public function testOfflineToOnlineSynchronizationJourney()
    {
        // Step 1: Simulate offline trip creation
        $offlineTripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus',
            'offline' => true,
            'created_at' => date('c')
        ];

        // Store offline data (simulate local storage)
        $offlineData = [
            'trips' => [$offlineTripData],
            'payments' => [],
            'sync_timestamp' => date('c')
        ];

        // Step 2: Come back online and sync
        $syncData = [
            'offline_data' => $offlineData,
            'device_info' => [
                'type' => 'mobile',
                'os' => 'iOS',
                'version' => '15.0'
            ]
        ];

        $syncResponse = $this->testHelper->makeRequest('POST', '/sync/offline', $syncData, $this->testToken);
        $this->assertEquals(200, $syncResponse['status']);
        $this->assertArrayHasKey('synced_items', $syncResponse['data']);

        // Step 3: Verify trip was created from offline data
        $tripsResponse = $this->testHelper->makeRequest('GET', '/trips', [], $this->testToken);
        $this->assertEquals(200, $tripsResponse['status']);
        $this->assertGreaterThan(0, count($tripsResponse['data']['trips']));

        // Step 4: Complete the synced trip
        $syncedTrip = $tripsResponse['data']['trips'][0];
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $syncedTrip['id'] . '/complete', $completionData, $this->testToken);
        $this->assertEquals(200, $completionResponse['status']);

        // Step 5: Verify sync status
        $syncStatusResponse = $this->testHelper->makeRequest('GET', '/sync/status', [], $this->testToken);
        $this->assertEquals(200, $syncStatusResponse['status']);
        $this->assertArrayHasKey('last_sync', $syncStatusResponse['data']);
        $this->assertArrayHasKey('pending_items', $syncStatusResponse['data']);
    }
}
