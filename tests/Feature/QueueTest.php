<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Reference\Jobs\ProjectEntryCreated;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;

it('relays committed events and handles duplicate jobs exactly once in the projection', function (): void {
    $identity = IdentityFixture::create();
    $entryId = $this->postJson('/api/v1/entries', ['name' => 'Async fixture'], $identity->headers())->assertCreated()->json('data.id');
    $message = DB::table('reference_outbox')->where('entry_id', $entryId)->first();
    expect($message->processed_at)->toBeNull();

    $this->artisan('foundation:relay-outbox')->assertSuccessful();
    $processed = DB::table('reference_entries')->where('id', $entryId)->value('processed_at');
    expect($processed)->not->toBeNull();
    $this->travel(2)->minutes();

    (new ProjectEntryCreated($identity->tenant->id, $message->id))->handle(app(TenantContext::class));
    expect(DB::table('reference_entries')->where('id', $entryId)->value('processed_at'))->toBe($processed);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
});

it('ignores a job with the wrong tenant identity', function (): void {
    $identity = IdentityFixture::create();
    $other = IdentityFixture::create();
    $entryId = $this->postJson('/api/v1/entries', ['name' => 'Async fixture'], $identity->headers())->assertCreated()->json('data.id');
    $message = DB::table('reference_outbox')->where('entry_id', $entryId)->first();

    (new ProjectEntryCreated($other->tenant->id, $message->id))->handle(app(TenantContext::class));
    expect(DB::table('reference_outbox')->where('id', $message->id)->value('processed_at'))->toBeNull();
});

it('uses a real redis cache and processes the relay on the redis queue', function (): void {
    if (getenv('FOUNDATION_VERIFY_REDIS') !== '1') {
        $this->markTestSkipped('Run the Compose tests service to verify Redis.');
    }

    $queue = 'foundation-test-'.bin2hex(random_bytes(6));
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $queue]);
    $cache = Cache::store('redis');
    $cache->put($queue, 'ready', 60);
    expect($cache->get($queue))->toBe('ready');
    $cache->forget($queue);

    $identity = IdentityFixture::create();
    $entryId = $this->postJson('/api/v1/entries', ['name' => 'Redis fixture'], $identity->headers())->assertCreated()->json('data.id');
    $this->artisan('foundation:relay-outbox')->assertSuccessful();
    expect(DB::table('reference_entries')->where('id', $entryId)->value('processed_at'))->toBeNull();

    $this->artisan('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => $queue, '--sleep' => 0])->assertSuccessful();
    expect(DB::table('reference_entries')->where('id', $entryId)->value('processed_at'))->not->toBeNull();
});
