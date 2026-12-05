<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Reference\Domain\EntryStatus;
use App\Modules\Reference\Events\EntryCreated;
use App\Modules\Reference\Models\Entry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\IdentityFixture;

it('returns a request-correlated JSON success and generic error for unmatched routes', function (): void {
    $ok = $this->get('/api/v1/health')->assertOk()->assertJsonPath('data.status', 'ok')->assertHeader('X-Request-ID');
    expect($ok->headers->get('X-Request-ID'))->toBe($ok->json('request_id'));

    $missing = $this->get('/api/v1/unknown')->assertNotFound()->assertJsonPath('error.code', 'not_found')->assertHeader('X-Request-ID');
    expect($missing->headers->get('X-Request-ID'))->toBe($missing->json('request_id'))->not->toBe($ok->json('request_id'));
});

it('rejects unauthenticated, unscoped and cross-tenant access without leaking entries', function (): void {
    $one = IdentityFixture::create();
    $two = IdentityFixture::create(user: $one->user);
    $foreign = app(TenantContext::class)->run($two->tenant->id, fn () => Entry::factory()->create());
    $token = $one->token();

    $this->get('/api/v1/entries')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    auth()->forgetGuards();
    $this->getJson('/api/v1/entries', ['Authorization' => 'Bearer '.$token])->assertForbidden();
    auth()->forgetGuards();
    $this->getJson('/api/v1/entries', $two->headers($token))->assertForbidden();
    auth()->forgetGuards();
    $this->getJson('/api/v1/entries/'.$foreign->id, $one->headers($token))->assertNotFound()->assertDontSee($foreign->name);
});

it('enforces live role permissions and prohibits client-selected ownership', function (): void {
    $identity = IdentityFixture::create(['entries.read']);
    $headers = $identity->headers();

    $this->getJson('/api/v1/entries', $headers)->assertOk();
    auth()->forgetGuards();
    $this->postJson('/api/v1/entries', ['name' => 'Blocked'], $headers)->assertForbidden();
    DB::table('role_permissions')->insert(['role_id' => $identity->roleId, 'permission' => 'entries.write']);
    auth()->forgetGuards();
    $this->postJson('/api/v1/entries', ['name' => 'Blocked', 'tenant_id' => $identity->tenant->id], $headers)
        ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['tenant_id']]]);
    $this->assertDatabaseCount('reference_entries', 0);
});

it('uses a database constraint to prevent cross-tenant role assignments', function (): void {
    $one = IdentityFixture::create();
    $two = IdentityFixture::create();

    expect(fn () => DB::table('memberships')->where('tenant_id', $one->tenant->id)
        ->update(['role_id' => $two->roleId]))->toThrow(QueryException::class);
});

it('fails closed for Eloquent access without scope and on cross-tenant model saves', function (): void {
    $one = IdentityFixture::create();
    $two = IdentityFixture::create();
    $context = app(TenantContext::class);
    $entry = $context->run($one->tenant->id, fn () => Entry::factory()->create());

    expect(fn () => Entry::query()->count())->toThrow(LogicException::class);
    expect(fn () => $context->run($two->tenant->id, fn () => $entry->forceFill(['name' => 'wrong'])->save()))->toThrow(LogicException::class);
});

it('filters, sorts and paginates without leaking foreign counts', function (): void {
    $one = IdentityFixture::create();
    $two = IdentityFixture::create();
    $context = app(TenantContext::class);
    $context->run($one->tenant->id, function (): void {
        Entry::factory()->create(['name' => 'Alpha']);
        Entry::factory()->create(['name' => 'Beta']);
        Entry::factory()->create(['name' => 'Closed', 'status' => EntryStatus::Closed]);
    });
    $context->run($two->tenant->id, fn () => Entry::factory()->create(['name' => 'Foreign']));

    $this->getJson('/api/v1/entries?filter%5Bstatus%5D=open&sort=name&page=2&per_page=1', $one->headers())
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Beta')
        ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.page', 2)->assertJsonMissingPath('data.0.tenant_id');
});

it('validates enum, page limit, sort and filter allowlists', function (): void {
    $identity = IdentityFixture::create();

    $this->getJson('/api/v1/entries?sort=name%20desc%3B&per_page=1000&filter%5Btenant_id%5D=other&filter%5Bstatus%5D=bad', $identity->headers())
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['sort', 'per_page', 'filter', 'filter.status']]]);
});

it('requires a JSON object and creates no rows for an invalid write', function (): void {
    $identity = IdentityFixture::create();
    $headers = $identity->headers();

    $this->post('/api/v1/entries', ['name' => 'Form'], $headers)->assertUnsupportedMediaType();
    auth()->forgetGuards();
    $this->call('POST', '/api/v1/entries', [], [], [], [
        'HTTP_AUTHORIZATION' => $headers['Authorization'],
        'HTTP_X_TENANT_ID' => $headers['X-Tenant-ID'],
        'CONTENT_TYPE' => 'application/json',
    ], '{broken')->assertBadRequest();
    $this->assertDatabaseCount('reference_entries', 0);
});

it('writes the entry, audit and outbox atomically and returns its location', function (): void {
    $identity = IdentityFixture::create();
    $response = $this->postJson('/api/v1/entries', ['name' => 'Synthetic entry'], $identity->headers())->assertCreated();
    $id = $response->json('data.id');
    $response->assertHeader('Location', '/api/v1/entries/'.$id)->assertJsonPath('data.status', 'open');
    $this->assertDatabaseHas('reference_entries', ['id' => $id, 'tenant_id' => $identity->tenant->id]);
    $this->assertDatabaseHas('reference_outbox', ['entry_id' => $id, 'tenant_id' => $identity->tenant->id, 'event_type' => EntryCreated::TYPE]);
    $this->assertDatabaseHas('audit_log', ['subject_id' => $id, 'tenant_id' => $identity->tenant->id,
        'actor_id' => $identity->user->id, 'action' => 'reference.entry.created', 'request_id' => $response->json('request_id')]);
});

it('rolls back both data and audit when a listener fails and exposes no internal details', function (): void {
    $identity = IdentityFixture::create();
    Log::spy();
    Event::listen(EntryCreated::class, fn () => throw new RuntimeException('fixture-secret'));

    $this->postJson('/api/v1/entries', ['name' => 'Rollback'], $identity->headers())
        ->assertInternalServerError()->assertJsonPath('error.code', 'server_error')->assertDontSee('fixture-secret');

    $this->assertDatabaseCount('reference_entries', 0);
    $this->assertDatabaseCount('reference_outbox', 0);
    $this->assertDatabaseCount('audit_log', 0);
    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => $message === 'foundation.exception'
            && $context['exception_type'] === RuntimeException::class
            && is_string($context['request_id'])
            && ! str_contains(json_encode($context), 'fixture-secret'),
    );
});
