<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\RevokeMembershipRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;

function assertCurrentIdentityContract(TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/me', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('returns only the authenticated principal and resolved tenant under the published self contract', function (): void {
    $caller = IdentityFixture::create(['identity.me.read']);
    $other = IdentityFixture::create();
    $path = '/api/v1/me';
    $headers = [...$caller->headers(), 'X-Request-ID' => 'fixture-client-value'];

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $request = new ServerRequest('GET', 'http://localhost'.$path, $headers);
    $validator->validate($request);
    expect(fn () => $validator->validate($request->withoutHeader('X-Tenant-ID')))->toThrow(ValidationFailed::class);

    $response = $this->getJson($path.'?user_id='.$other->user->id, $headers)->assertOk()
        ->assertJsonPath('data', ['id' => $caller->user->id, 'tenant_id' => $caller->tenant->id]);
    expect($response->json('request_id'))->not->toBe($headers['X-Request-ID']);
    assertCurrentIdentityContract($response);
});

it('rechecks tenant binding, live membership and the explicit self permission', function (): void {
    $caller = IdentityFixture::create(['entries.read']);
    $other = IdentityFixture::create(['identity.me.read'], $caller->user);
    $path = '/api/v1/me';
    $headers = $caller->headers();
    assertCurrentIdentityContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();

    assertCurrentIdentityContract($this->getJson($path, $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden'));
    DB::table('role_permissions')->insert(['role_id' => $caller->roleId, 'permission' => 'identity.me.read']);
    foreach (['', 'invalid', $other->tenant->id] as $header) {
        assertCurrentIdentityContract($this->getJson($path, [...$headers, 'X-Tenant-ID' => $header])->assertForbidden());
    }
    assertCurrentIdentityContract($this->getJson($path, $headers)->assertOk());

    DB::table('tenants')->where('id', $caller->tenant->id)->update(['active' => false]);
    assertCurrentIdentityContract($this->getJson($path, $headers)->assertForbidden());
    DB::table('tenants')->where('id', $caller->tenant->id)->update(['active' => true]);

    DB::table('memberships')->where('tenant_id', $caller->tenant->id)->where('user_id', $caller->user->id)->delete();
    assertCurrentIdentityContract($this->getJson($path, $headers)->assertForbidden());
});

it('denies both active sessions after role withdrawal while preserving the other tenant session', function (): void {
    $member = IdentityFixture::create(['identity.me.read']);
    $actor = IdentityFixture::create(['identity.roles.revoke'], tenant: $member->tenant);
    $otherTenant = IdentityFixture::create(['identity.me.read'], $member->user);
    $sessions = [$member->headers(), $member->headers()];
    $control = $otherTenant->headers();

    foreach ([...$sessions, $control] as $headers) {
        auth()->forgetGuards();
        assertCurrentIdentityContract($this->getJson('/api/v1/me', $headers)->assertOk());
    }

    app(TenantContext::class)->run($member->tenant->id, fn () => app(RevokeMembershipRole::class)
        ->execute($actor->user->id, $member->user->id, $member->roleId));
    $this->assertDatabaseHas('memberships', ['tenant_id' => $member->tenant->id, 'user_id' => $member->user->id, 'role_id' => null]);

    foreach ($sessions as $headers) {
        auth()->forgetGuards();
        assertCurrentIdentityContract($this->getJson('/api/v1/me', $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden'));
    }
    auth()->forgetGuards();
    assertCurrentIdentityContract($this->getJson('/api/v1/me', $control)->assertOk());
});

it('rejects the revoked bearer on its next self lookup and accepts the independently issued bearer', function (): void {
    $member = IdentityFixture::create(['identity.me.read']);
    $login = ['email' => $member->user->email, 'password' => 'password', 'tenant_id' => $member->tenant->id];
    $current = $member->headers($this->postJson('/api/v1/tokens', $login)->assertCreated()->json('data.token'));
    $control = $member->headers($this->postJson('/api/v1/tokens', $login)->assertCreated()->json('data.token'));
    foreach ([$current, $control] as $headers) {
        auth()->forgetGuards();
        assertCurrentIdentityContract($this->getJson('/api/v1/me', $headers)->assertOk());
    }

    auth()->forgetGuards();
    $revocation = $this->deleteJson('/api/v1/tokens/current', headers: $current)->assertNoContent()->assertHeader('X-Request-ID');
    (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator()->validate(
        new OperationAddress('/api/v1/tokens/current', 'delete'),
        new Response($revocation->status(), $revocation->headers->all(), $revocation->getContent()),
    );
    auth()->forgetGuards();
    assertCurrentIdentityContract($this->getJson('/api/v1/me', $current)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();
    assertCurrentIdentityContract($this->getJson('/api/v1/me', $control)->assertOk());
});
