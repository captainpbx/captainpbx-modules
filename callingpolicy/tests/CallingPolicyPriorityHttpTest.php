<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Tests;

use CaptainPbx\CaptainCore\Telephony\CallingPolicyLookup;
use CaptainPbx\Tests\Support\ApiTestCase;

/**
 * Phone/user (extension) policy must beat the team default when both are set.
 */
final class CallingPolicyPriorityHttpTest extends ApiTestCase
{
    public function testExtensionOutsidePolicyBeatsTeamDefault(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'PolicyCo', 'slug' => 'policyco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];

        $extPage = $this->api('GET', '/api/v1/extensions');
        $sales = null;
        foreach ($extPage['teams'] ?? [] as $team) {
            if (($team['seed_key'] ?? '') === 'sales') {
                $sales = $team;
            }
        }
        self::assertIsArray($sales);

        $teamPol = $this->api('POST', '/api/v1/calling-policy/from-starter', [
            'starter' => 'lobby',
            'name' => 'Team lobby',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $teamPol['csrf'];
        $teamPolId = (string) $teamPol['policy']['id'];

        $userPol = $this->api('POST', '/api/v1/calling-policy/from-starter', [
            'starter' => 'office',
            'name' => 'User office',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $userPol['csrf'];
        $userPolId = (string) $userPol['policy']['id'];

        $this->api('PATCH', '/api/v1/groups/' . $sales['id'], [
            'calling_outside_policy_id' => $teamPolId,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '4101',
            'display_name' => 'Priority Desk',
            'team_id' => $sales['id'],
            'calling_outside_policy_id' => $userPolId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        /** @var CallingPolicyLookup $lookup */
        $lookup = static::getContainer()->get(CallingPolicyLookup::class);
        self::assertSame($userPolId, $lookup->effectiveOutsidePolicyId($tenantId, '4101'));
    }

    public function testTeamOutsidePolicyUsedWhenExtensionSlotEmpty(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'InheritCo', 'slug' => 'inheritco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];

        $extPage = $this->api('GET', '/api/v1/extensions');
        $sales = null;
        foreach ($extPage['teams'] ?? [] as $team) {
            if (($team['seed_key'] ?? '') === 'sales') {
                $sales = $team;
            }
        }
        self::assertIsArray($sales);

        $teamPol = $this->api('POST', '/api/v1/calling-policy/from-starter', [
            'starter' => 'lobby',
            'name' => 'Sales lobby',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $teamPol['csrf'];
        $teamPolId = (string) $teamPol['policy']['id'];

        $this->api('PATCH', '/api/v1/groups/' . $sales['id'], [
            'calling_outside_policy_id' => $teamPolId,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/extensions', [
            'number' => '4102',
            'display_name' => 'Inherit Desk',
            'team_id' => $sales['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        /** @var CallingPolicyLookup $lookup */
        $lookup = static::getContainer()->get(CallingPolicyLookup::class);
        self::assertSame($teamPolId, $lookup->effectiveOutsidePolicyId($tenantId, '4102'));
    }
}
