<?php

namespace App\Modules\FilesStorage\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\FilesStorage\Domain\FileSourceRow;
use App\Modules\FilesStorage\Models\HistoricalFile;
use Generator;

final readonly class ImportFileMetadata
{
    public function __construct(private HistoricalRows $rows, private TenantContext $tenant) {}

    /**
     * @param  callable(int): iterable<mixed>  $readAfter  Opens the immutable snapshot after its committed row count.
     * @return int Committed occurrence count, including replay and quarantine.
     */
    public function execute(string $sourceSystem, string $snapshot, callable $readAfter): int
    {
        $this->tenant->id();

        return $this->rows->execute(
            $sourceSystem,
            'plenty_files',
            $snapshot,
            static function (int $committed) use ($readAfter): Generator {
                foreach ($readAfter($committed) as $row) {
                    yield FileSourceRow::forImport($row);
                }
            },
            FileSourceRow::IMPORT_WIDTH,
            static fn (array $row): ?string => $row[FileSourceRow::KEY_INDEX],
            static fn (string $key, array $row): int => HistoricalFile::query()->create([
                'positions' => array_slice($row, 0, FileSourceRow::POSITION_COUNT),
                'expected_sha256' => $row[FileSourceRow::CHECKSUM_INDEX],
            ])->getKey(),
            reject: static fn (array $row): ?HistoricalRowRejection => $row[FileSourceRow::CHECKSUM_INDEX] === false
                ? HistoricalRowRejection::InvalidFields
                : null,
            trackRepeats: true,
        );
    }
}
