<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Group lifecycle over the real routes: /api/group/{action}.
 *
 * Replaces the earlier REST-shaped version. Features with no backend yet (join by invite code,
 * search, export, spending limits, notifications) were removed, not skipped; todo.md lists them.
 * Creating a group needs the groups.create permission, granted to passengers by migration
 * 2025_10_03.
 */
#[CoversNothing]
class GroupIntegrationTest extends TestCase
{
    private TestHelper $testHelper;
    private string $ownerToken;
    private string $memberToken;
    private array $member;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->ownerToken = $this->testHelper->createTestUser()['token'];
        $created = $this->testHelper->createTestUser();
        $this->memberToken = $created['token'];
        $this->member = $created['user'];
    }

    public function testCreateGroup(): void
    {
        $response = $this->createGroup($this->ownerToken, 'Family Trip');

        $this->assertSame(201, $response['status']);
        $this->assertSame('Family Trip', $response['data']['group']['name']);
        $this->assertSame(1, $response['data']['group']['member_count']);
    }

    public function testCreateGroupValidatesName(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/group/create', ['name' => 'x', 'type' => 'family'], $this->ownerToken);

        $this->assertSame(422, $response['status']);
        $this->assertArrayHasKey('name', $response['data']['errors']);
    }

    public function testMyGroupsListsCreatedGroup(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Listed')['data']['group'];

        $response = $this->testHelper->makeRequest('GET', '/group/myGroups', [], $this->ownerToken);

        $this->assertSame(200, $response['status']);
        $ids = array_column($response['data']['groups'], 'id');
        $this->assertContains($group['id'], $ids);
    }

    public function testShowGroup(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Shown')['data']['group'];

        $response = $this->testHelper->makeRequest('GET', '/group/show/' . $group['id'], [], $this->ownerToken);

        $this->assertSame(200, $response['status']);
        $this->assertSame($group['id'], $response['data']['group']['id'] ?? $response['data']['id']);
    }

    public function testOwnerUpdatesGroup(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Before')['data']['group'];

        $update = $this->testHelper->makeRequest('POST', '/group/update/' . $group['id'], ['name' => 'After'], $this->ownerToken);
        $this->assertSame(200, $update['status']);

        $show = $this->testHelper->makeRequest('GET', '/group/show/' . $group['id'], [], $this->ownerToken);
        $this->assertSame('After', $show['data']['group']['name'] ?? $show['data']['name']);
    }

    public function testOwnerInvitesMember(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Invites')['data']['group'];

        $response = $this->testHelper->makeRequest('POST', '/group/invite/' . $group['id'],
            ['email' => $this->member['email'], 'role' => 'member'], $this->ownerToken);

        $this->assertContains($response['status'], [200, 201], 'Owner should be able to invite a registered user');
    }

    public function testNonMemberCannotInvite(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Closed')['data']['group'];

        $response = $this->testHelper->makeRequest('POST', '/group/invite/' . $group['id'],
            ['email' => $this->member['email']], $this->memberToken);

        $this->assertSame(403, $response['status']);
    }

    public function testFundsAndBalance(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Wallet')['data']['group'];

        $add = $this->testHelper->makeRequest('POST', '/group/addFunds/' . $group['id'],
            ['amount' => 25.50, 'currency' => 'USD'], $this->ownerToken);
        $this->assertSame(200, $add['status']);

        $balance = $this->testHelper->makeRequest('GET', '/group/balance/' . $group['id'], [], $this->ownerToken);
        $this->assertSame(200, $balance['status']);
        $this->assertArrayHasKey('balance', $balance['data']);
    }

    public function testOwnerRemovesMember(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Removals')['data']['group'];
        $this->testHelper->makeRequest('POST', '/group/invite/' . $group['id'],
            ['email' => $this->member['email']], $this->ownerToken);

        $response = $this->testHelper->makeRequest('POST',
            '/group/removeMember/' . $group['id'] . '/' . $this->member['id'], [], $this->ownerToken);

        $this->assertContains($response['status'], [200, 204]);
    }

    public function testAnalyticsForOwner(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Stats')['data']['group'];

        $response = $this->testHelper->makeRequest('GET', '/group/analytics/' . $group['id'], [], $this->ownerToken);

        $this->assertSame(200, $response['status']);
    }

    public function testNonOwnerCannotDeleteGroup(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Protected')['data']['group'];

        $response = $this->testHelper->makeRequest('POST', '/group/delete/' . $group['id'], [], $this->memberToken);

        $this->assertSame(403, $response['status']);
    }

    public function testOwnerDeletesGroup(): void
    {
        $group = $this->createGroup($this->ownerToken, 'Gone')['data']['group'];

        $response = $this->testHelper->makeRequest('POST', '/group/delete/' . $group['id'], [], $this->ownerToken);
        $this->assertSame(200, $response['status']);

        $after = $this->testHelper->makeRequest('GET', '/group/show/' . $group['id'], [], $this->ownerToken);
        $this->assertNotSame(200, $after['status']);
    }

    public function testGroupRoutesNeedAToken(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/group/myGroups');

        $this->assertSame(401, $response['status']);
    }

    private function createGroup(string $token, string $name): array
    {
        return $this->testHelper->makeRequest('POST', '/group/create', ['name' => $name, 'type' => 'family'], $token);
    }
}
