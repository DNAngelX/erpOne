<?php

namespace Tests\Feature;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\FilesStorage\Application\ImportFileMetadata;
use App\Modules\FilesStorage\Models\HistoricalFile;
use App\Modules\Identity\Models\Tenant;
use App\Modules\Import\Application\SequentialRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FilesStorageRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_recreates_file_targets_when_the_same_snapshot_is_replayed_after_rollback(): void
    {
        $tenant = Tenant::factory()->create();
        $scope = app(TenantContext::class);
        $rows = [['positions' => [17, 0, 3, 5, 9, 'Fixture label', 'Fixture value'], 'source_key' => 'fixture-file']];
        $offsets = [];
        $readAfter = static function (int $offset) use (&$offsets, $rows): iterable {
            $offsets[] = $offset;

            return array_slice($rows, $offset);
        };
        $import = fn (): int => $scope->run($tenant->id, fn () => app(ImportFileMetadata::class)
            ->execute('fixture-source', 'fixture-snapshot', $readAfter));

        $scope->run($tenant->id, fn () => app(HistoricalRows::class)->execute(
            'fixture-source',
            'fixture_other_table',
            'fixture-snapshot',
            new SequentialRows([['fixture-other-key']]),
            1,
            static fn (array $row): string => $row[0],
            static fn (): int => 91,
        ));

        $this->assertSame(1, $import());
        $fileSourceHash = hash('sha256', serialize(['fixture-source', 'plenty_files']));
        $otherSourceHash = hash('sha256', serialize(['fixture-source', 'fixture_other_table']));
        $fileCheckpoint = ['tenant_id' => $tenant->id, 'source_hash' => $fileSourceHash];
        $previousId = $scope->run($tenant->id, fn () => HistoricalFile::query()->sole()->id);
        $this->assertDatabaseHas('import_checkpoints', $fileCheckpoint + ['position' => 1]);
        $this->assertDatabaseHas('import_outcomes', $fileCheckpoint + ['target_id' => (string) $previousId]);

        $migration = require app_path('Modules/FilesStorage/Database/Migrations/2026_01_01_000010_create_historical_files.php');
        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('historical_files'));
            $this->assertDatabaseMissing('import_checkpoints', $fileCheckpoint);
            $this->assertDatabaseMissing('import_outcomes', $fileCheckpoint);
            $this->assertDatabaseHas('import_checkpoints', ['source_hash' => $otherSourceHash, 'position' => 1]);
            $this->assertDatabaseHas('import_outcomes', ['source_hash' => $otherSourceHash, 'target_id' => '91']);
        } finally {
            $migration->up();
        }

        $this->assertSame(1, $import());
        $this->assertSame([0, 0], $offsets);
        $target = $scope->run($tenant->id, fn () => HistoricalFile::query()->sole());
        $this->assertSame($rows[0]['positions'], $target->positions);
        $this->assertDatabaseHas('import_checkpoints', $fileCheckpoint + ['position' => 1]);
        $this->assertDatabaseHas('import_outcomes', $fileCheckpoint + [
            'position' => 1,
            'target_id' => (string) $target->id,
            'key_hash' => hash('sha256', 'fixture-file'),
        ]);
        $this->assertSame(1, DB::table('import_outcomes')->where($fileCheckpoint)->count());
    }
}
