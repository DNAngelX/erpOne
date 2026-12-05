<?php

use App\Modules\Identity\Application\RevokeToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IdentityFixture;

it('issues hashed tenant-bound tokens, audits and revokes them', function (): void {
    $identity = IdentityFixture::create();
    $login = $this->postJson('/api/v1/tokens', [
        'email' => strtoupper($identity->user->email), 'password' => 'password', 'tenant_id' => $identity->tenant->id,
    ])->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.token_type', 'Bearer');
    $token = $login->json('data.token');
    [$id, $secret] = explode('|', $token, 2);
    $this->assertDatabaseHas('personal_access_tokens', ['id' => $id, 'token' => hash('sha256', $secret)]);
    $this->assertDatabaseHas('audit_log', ['tenant_id' => $identity->tenant->id, 'action' => 'identity.token.issued', 'subject_id' => $id]);

    $this->getJson('/api/v1/entries', $identity->headers($token))->assertOk();
    auth()->forgetGuards();
    $this->deleteJson('/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$token])->assertNoContent()->assertHeader('X-Request-ID');
    auth()->forgetGuards();
    $this->getJson('/api/v1/entries', $identity->headers($token))->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
    $this->assertDatabaseHas('audit_log', ['tenant_id' => $identity->tenant->id, 'action' => 'identity.token.revoked', 'subject_id' => $id]);
});

it('validates login and denies invalid credentials and foreign tenant selection', function (): void {
    $identity = IdentityFixture::create();
    $body = ['email' => $identity->user->email, 'password' => 'password', 'tenant_id' => $identity->tenant->id];

    $this->postJson('/api/v1/tokens', ['email' => 'incomplete@example.test'])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    $this->postJson('/api/v1/tokens', [...$body, 'password' => 'bad'])->assertUnauthorized();
    $this->postJson('/api/v1/tokens', [...$body, 'email' => 'unknown@example.test'])->assertUnauthorized();
    $this->postJson('/api/v1/tokens', [...$body, 'tenant_id' => (string) Str::ulid()])->assertForbidden();
    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('audits a single withdrawal when two requests already authenticated the same token', function (): void {
    $member = IdentityFixture::create(['identity.me.read']);
    $issued = $member->user->createToken('fixture', ['tenant:'.$member->tenant->id], now()->addHour());
    $first = $member->user->fresh()->withAccessToken($issued->accessToken);
    $second = $member->user->fresh()->withAccessToken($issued->accessToken->fresh());
    $revoke = app(RevokeToken::class);
    $revoke->execute($first);
    $revoke->execute($second);

    $this->assertDatabaseCount('personal_access_tokens', 0);
    $this->assertDatabaseCount('audit_log', 1);
    $this->assertDatabaseHas('audit_log', [
        'tenant_id' => $member->tenant->id, 'actor_id' => $member->user->id,
        'action' => 'identity.token.revoked', 'subject_id' => (string) $issued->accessToken->getKey(),
    ]);
});

it('limits repeated login attempts', function (): void {
    $body = ['email' => 'unknown@example.test', 'password' => 'bad', 'tenant_id' => (string) Str::ulid()];
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/tokens', $body)->assertUnauthorized();
    }

    $this->postJson('/api/v1/tokens', $body)->assertTooManyRequests()->assertHeader('Retry-After')->assertJsonPath('error.code', 'rate_limited');
});

it('checks current membership and active tenant after token issue', function (): void {
    $identity = IdentityFixture::create();
    $headers = $identity->headers();
    $this->getJson('/api/v1/entries', $headers)->assertOk();
    auth()->forgetGuards();
    $identity->tenant->update(['active' => false]);
    $this->getJson('/api/v1/entries', $headers)->assertForbidden();
    auth()->forgetGuards();
    $identity->tenant->update(['active' => true]);
    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->delete();
    $this->getJson('/api/v1/entries', $headers)->assertForbidden();
});

it('rejects expired bearer tokens', function (): void {
    $identity = IdentityFixture::create();
    $token = $identity->user->createToken('expired', ['tenant:'.$identity->tenant->id], now()->subMinute())->plainTextToken;

    $this->getJson('/api/v1/entries', $identity->headers($token))->assertUnauthorized();
});
