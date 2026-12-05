<?php

namespace Descope\Tests\Management;

use PHPUnit\Framework\TestCase;
use Descope\SDK\DescopeSDK;
use Descope\SDK\Management\UserObj;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

final class TypedTenantListsMockTest extends TestCase
{
    private array $requests = [];

    private function sdk(): DescopeSDK
    {
        $this->requests = [];
        $mock = new MockHandler([new Response(200, [], json_encode(['ok' => true]))]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->requests));

        return new DescopeSDK([
            'projectId' => 'test_project_id',
            'managementKey' => 'test_management_key',
            'httpClient' => new Client(['handler' => $stack]),
        ]);
    }

    private function sentBody(): array
    {
        $this->assertCount(1, $this->requests);
        return json_decode((string) $this->requests[0]['request']->getBody(), true);
    }

    private function sentJson(): string
    {
        $this->assertCount(1, $this->requests);
        return (string) $this->requests[0]['request']->getBody();
    }

    private function tenants(): array
    {
        return [['tenantId' => 't1', 'roleNames' => ['r1']]];
    }

    private function patchWithTenants(DescopeSDK $sdk, ?array $userTenants): void
    {
        $sdk->management->user->patch('u1', null, null, null, null, null, null, null, $userTenants);
    }

    public function testPatchSendsUserTenantsList()
    {
        $sdk = $this->sdk();
        $this->patchWithTenants($sdk, $this->tenants());

        $body = $this->sentBody();
        $this->assertSame(['items' => $this->tenants()], $body['userTenantsList']);
        $this->assertArrayNotHasKey('userTenants', $body);
    }

    public function testPatchUnsetUserTenantsSendsNeither()
    {
        $sdk = $this->sdk();
        $this->patchWithTenants($sdk, null);

        $body = $this->sentBody();
        $this->assertArrayNotHasKey('userTenantsList', $body);
        $this->assertArrayNotHasKey('userTenants', $body);
    }

    public function testPatchEmptyUserTenantsSendsEmptyItems()
    {
        $sdk = $this->sdk();
        $this->patchWithTenants($sdk, []);

        $this->assertStringContainsString('"userTenantsList":{"items":[]}', $this->sentJson());
        $this->assertArrayNotHasKey('userTenants', $this->sentBody());
    }

    public function testPatchBatchSendsUserTenantsList()
    {
        $sdk = $this->sdk();
        $sdk->management->user->patchBatch([
            new UserObj('u1', null, null, null, null, null, null, null, $this->tenants()),
            new UserObj('u2', null, null, null, null, null, null, null, []),
            new UserObj('u3'),
        ]);

        $users = $this->sentBody()['users'];
        $this->assertSame(['items' => $this->tenants()], $users[0]['userTenantsList']);
        $this->assertSame(['items' => []], $users[1]['userTenantsList']);
        $this->assertArrayNotHasKey('userTenantsList', $users[2]);
        foreach ($users as $user) {
            $this->assertArrayNotHasKey('userTenants', $user);
        }
        $this->assertStringContainsString('"userTenantsList":{"items":[]}', $this->sentJson());
    }

    public function testAccessKeyUpdateSendsKeyTenantsList()
    {
        $sdk = $this->sdk();
        $sdk->management->accessKey->update('k1', 'name', null, null, null, $this->tenants());

        $body = $this->sentBody();
        $this->assertSame(['items' => $this->tenants()], $body['keyTenantsList']);
        $this->assertArrayNotHasKey('keyTenants', $body);
    }

    public function testAccessKeyUpdateUnsetKeyTenantsSendsNeither()
    {
        $sdk = $this->sdk();
        $sdk->management->accessKey->update('k1', 'name');

        $body = $this->sentBody();
        $this->assertArrayNotHasKey('keyTenantsList', $body);
        $this->assertArrayNotHasKey('keyTenants', $body);
    }

    public function testAccessKeyUpdateEmptyKeyTenantsSendsEmptyItems()
    {
        $sdk = $this->sdk();
        $sdk->management->accessKey->update('k1', 'name', null, null, null, []);

        $this->assertStringContainsString('"keyTenantsList":{"items":[]}', $this->sentJson());
        $this->assertArrayNotHasKey('keyTenants', $this->sentBody());
    }
}
