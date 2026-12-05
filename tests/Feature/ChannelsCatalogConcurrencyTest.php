<?php

namespace Tests\Feature;

use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Models\Tenant;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ChannelsCatalogConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_compares_replay_with_an_association_committed_after_the_snapshot(): void
    {
        $connection = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires two connections with MariaDB repeatable reads.');
        }

        config(['database.connections.catalog_writer' => config('database.connections.'.$connection)]);
        $tenant = Tenant::factory()->create();
        $catalog = app(OriginCatalog::class);
        $association = ['origin_id' => 'fixture-origin', 'channel_id' => 'fixture-channel'];

        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            app(TenantContext::class)->run($tenant->id, function () use ($catalog): void {
                DB::transaction(function () use ($catalog): void {
                    $this->assertNull($catalog->resolve('fixture-origin'));

                    DB::usingConnection('catalog_writer', function () use ($catalog): void {
                        $this->assertSame(0, DB::transactionLevel());
                        DB::transaction(fn () => $catalog->record('fixture-origin', 'fixture-channel'));
                    });

                    $this->assertNull($catalog->resolve('fixture-origin'));
                    $catalog->record('fixture-origin', 'fixture-channel');
                    $this->assertNull($catalog->resolve('fixture-origin'));

                    expect(fn () => $catalog->record('fixture-origin', 'conflicting-channel'))
                        ->toThrow(DomainException::class, 'The origin already has a different association.');
                });
            });
        } finally {
            DB::purge('catalog_writer');
        }

        $this->assertDatabaseCount('channel_origins', 1);
        $this->assertSame($association, app(TenantContext::class)->run(
            $tenant->id,
            fn () => $catalog->resolve('fixture-origin'),
        ));
    }
}
