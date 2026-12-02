<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Integration tests for Group API endpoints
 */
class GroupIntegrationTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        // Skipped, not deleted: written against REST paths (/groups, /groups/{id}/members) the app does not expose; rewrite against /api/group/{action} (todo.md, integration triage).
        $this->markTestSkipped('written against REST paths (/groups, /groups/{id}/members) the app does not expose; rewrite against /api/group/{action}');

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
     * Test creating a new group
     */
    public function testCreateGroup()
    {
        $groupData = [
            'name' => 'Test Family Group',
            'description' => 'A test group for family members',
            'max_members' => 5
        ];

        $response = $this->testHelper->makeRequest('POST', '/groups', $groupData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertEquals($groupData['name'], $response['data']['group']['name']);
        $this->assertEquals($this->testUser['user']['id'], $response['data']['group']['owner_id']);
        $this->assertArrayHasKey('invite_code', $response['data']);
    }

    /**
     * Test getting user groups
     */
    public function testGetUserGroups()
    {
        // Create a test group first
        $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/groups', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('groups', $response['data']);
        $this->assertIsArray($response['data']['groups']);
        $this->assertGreaterThan(0, count($response['data']['groups']));
    }

    /**
     * Test getting specific group by ID
     */
    public function testGetGroupById()
    {
        // Create a test group first
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'], [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertEquals($group['group']['id'], $response['data']['group']['id']);
        $this->assertArrayHasKey('members', $response['data']['group']);
    }

    /**
     * Test updating group
     */
    public function testUpdateGroup()
    {
        // Create a test group first
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $updateData = [
            'name' => 'Updated Group Name',
            'description' => 'Updated description',
            'max_members' => 10
        ];

        $response = $this->testHelper->makeRequest('PUT', '/groups/' . $group['group']['id'], $updateData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertEquals('Updated Group Name', $response['data']['group']['name']);
        $this->assertEquals('Updated description', $response['data']['group']['description']);
    }

    /**
     * Test deleting group
     */
    public function testDeleteGroup()
    {
        // Create a test group first
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('DELETE', '/groups/' . $group['group']['id'], [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);

        // Verify group is deleted
        $getResponse = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'], [], $this->testToken);
        $this->assertEquals(404, $getResponse['status']);
    }

    /**
     * Test group validation
     */
    public function testGroupValidation()
    {
        $invalidGroupData = [
            'name' => '', // Empty name
            'description' => 'Valid description',
            'max_members' => 0 // Invalid max members
        ];

        $response = $this->testHelper->makeRequest('POST', '/groups', $invalidGroupData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('name', $response['data']['errors']);
        $this->assertArrayHasKey('max_members', $response['data']['errors']);
    }

    /**
     * Test joining group with invite code
     */
    public function testJoinGroupWithInviteCode()
    {
        // Create a group first
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        // Create another user to join the group
        $otherUser = $this->testHelper->createTestUser([
            'email' => 'joiner.test.' . time() . '@example.com'
        ]);

        $joinData = [
            'invite_code' => $inviteCode
        ];

        $response = $this->testHelper->makeRequest('POST', '/groups/join', $joinData, $otherUser['token']);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertArrayHasKey('member', $response['data']);
    }

    /**
     * Test invalid invite code
     */
    public function testInvalidInviteCode()
    {
        $joinData = [
            'invite_code' => 'INVALID_CODE_123'
        ];

        $response = $this->testHelper->makeRequest('POST', '/groups/join', $joinData, $this->testToken);

        $this->assertEquals(404, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
        $this->assertStringContainsString('Invalid invite code', $response['data']['error']);
    }

    /**
     * Test leaving group
     */
    public function testLeaveGroup()
    {
        // Create a group and join it with another user
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        $otherUser = $this->testHelper->createTestUser([
            'email' => 'leaver.test.' . time() . '@example.com'
        ]);

        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $otherUser['token']);

        // Now leave the group
        $response = $this->testHelper->makeRequest('POST', '/groups/' . $group['group']['id'] . '/leave', [], $otherUser['token']);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
    }

    /**
     * Test removing member from group (owner only)
     */
    public function testRemoveGroupMember()
    {
        // Create a group and join it with another user
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        $memberUser = $this->testHelper->createTestUser([
            'email' => 'member.test.' . time() . '@example.com'
        ]);

        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $memberUser['token']);

        // Remove member as owner
        $removeData = [
            'user_id' => $memberUser['user']['id']
        ];

        $response = $this->testHelper->makeRequest('DELETE', '/groups/' . $group['group']['id'] . '/members', $removeData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
    }

    /**
     * Test non-owner trying to remove member (should fail)
     */
    public function testNonOwnerRemoveMember()
    {
        // Create a group and join it with two users
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        $member1 = $this->testHelper->createTestUser([
            'email' => 'member1.test.' . time() . '@example.com'
        ]);

        $member2 = $this->testHelper->createTestUser([
            'email' => 'member2.test.' . time() . '@example.com'
        ]);

        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $member1['token']);
        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $member2['token']);

        // Try to remove member2 as member1 (should fail)
        $removeData = [
            'user_id' => $member2['user']['id']
        ];

        $response = $this->testHelper->makeRequest('DELETE', '/groups/' . $group['group']['id'] . '/members', $removeData, $member1['token']);

        $this->assertEquals(403, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
    }

    /**
     * Test group balance sharing
     */
    public function testGroupBalanceSharing()
    {
        // Create a group
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        // Join with another user
        $memberUser = $this->testHelper->createTestUser([
            'email' => 'balance.test.' . time() . '@example.com'
        ]);

        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $memberUser['token']);

        // Add funds to group balance
        $balanceData = [
            'amount' => 50.00,
            'description' => 'Group contribution'
        ];

        $response = $this->testHelper->makeRequest('POST', '/groups/' . $group['group']['id'] . '/balance', $balanceData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('transaction', $response['data']);
        $this->assertEquals(50.00, $response['data']['transaction']['amount']);
    }

    /**
     * Test group balance retrieval
     */
    public function testGetGroupBalance()
    {
        // Create a group
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'] . '/balance', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('balance', $response['data']);
        $this->assertArrayHasKey('transactions', $response['data']);
        $this->assertIsArray($response['data']['transactions']);
    }

    /**
     * Test group spending limits
     */
    public function testGroupSpendingLimits()
    {
        // Create a group with spending limits
        $groupData = [
            'name' => 'Limited Group',
            'description' => 'Group with spending limits',
            'max_members' => 5,
            'spending_limit' => 100.00,
            'spending_limit_period' => 'monthly'
        ];

        $group = $this->testHelper->createTestGroup($this->testUser['user']['id'], $groupData);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'], [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertEquals(100.00, $response['data']['group']['spending_limit']);
        $this->assertEquals('monthly', $response['data']['group']['spending_limit_period']);
    }

    /**
     * Test group analytics
     */
    public function testGroupAnalytics()
    {
        // Create a group and add some activity
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        // Add funds to create some activity
        $balanceData = [
            'amount' => 25.00,
            'description' => 'Test contribution'
        ];

        $this->testHelper->makeRequest('POST', '/groups/' . $group['group']['id'] . '/balance', $balanceData, $this->testToken);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'] . '/analytics', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('analytics', $response['data']);
        $this->assertArrayHasKey('total_balance', $response['data']['analytics']);
        $this->assertArrayHasKey('total_contributions', $response['data']['analytics']);
        $this->assertArrayHasKey('member_count', $response['data']['analytics']);
    }

    /**
     * Test group notifications
     */
    public function testGroupNotifications()
    {
        // Create a group
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'] . '/notifications', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('notifications', $response['data']);
        $this->assertIsArray($response['data']['notifications']);
    }

    /**
     * Test group settings update
     */
    public function testGroupSettingsUpdate()
    {
        // Create a group
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $settingsData = [
            'allow_member_invites' => false,
            'require_approval_for_large_purchases' => true,
            'large_purchase_threshold' => 50.00
        ];

        $response = $this->testHelper->makeRequest('PUT', '/groups/' . $group['group']['id'] . '/settings', $settingsData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('settings', $response['data']);
        $this->assertEquals(false, $response['data']['settings']['allow_member_invites']);
        $this->assertEquals(true, $response['data']['settings']['require_approval_for_large_purchases']);
    }

    /**
     * Test group member permissions
     */
    public function testGroupMemberPermissions()
    {
        // Create a group
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);
        $inviteCode = $group['invite_code'];

        // Join with another user
        $memberUser = $this->testHelper->createTestUser([
            'email' => 'permissions.test.' . time() . '@example.com'
        ]);

        $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $memberUser['token']);

        // Check member permissions
        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'] . '/permissions', [], $memberUser['token']);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('permissions', $response['data']);
        $this->assertIsArray($response['data']['permissions']);
    }

    /**
     * Test group export functionality
     */
    public function testGroupExport()
    {
        // Create a group with some activity
        $group = $this->testHelper->createTestGroup($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/groups/' . $group['group']['id'] . '/export?format=json', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('group', $response['data']);
        $this->assertArrayHasKey('members', $response['data']);
        $this->assertArrayHasKey('transactions', $response['data']);
    }

    /**
     * Test group search functionality
     */
    public function testGroupSearch()
    {
        // Create multiple groups
        $this->testHelper->createTestGroup($this->testUser['user']['id'], ['name' => 'Family Group']);
        $this->testHelper->createTestGroup($this->testUser['user']['id'], ['name' => 'Work Team']);
        $this->testHelper->createTestGroup($this->testUser['user']['id'], ['name' => 'Friends Circle']);

        $response = $this->testHelper->makeRequest('GET', '/groups/search?q=Family', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('groups', $response['data']);
        $this->assertCount(1, $response['data']['groups']);
        $this->assertEquals('Family Group', $response['data']['groups'][0]['name']);
    }
}
