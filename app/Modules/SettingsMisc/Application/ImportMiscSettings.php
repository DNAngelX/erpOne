<?php

namespace App\Modules\SettingsMisc\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use InvalidArgumentException;

final readonly class ImportMiscSettings
{
    /** Recognized widths and dispositions from the settings.misc package. */
    public const TABLES = [
        'plenty_todo' => [13, HistoricalRowRejection::PendingTaskMapping],
        'plenty_todo_fulltext' => [2, HistoricalRowRejection::RebuildTaskSearchIndex],
        'plenty_base_settings' => [5, HistoricalRowRejection::PendingLegacySettingsMapping],
        'plenty_integer' => [2, HistoricalRowRejection::SourceOnlyUnresolved],
        'plenty_string' => [2, HistoricalRowRejection::SourceOnlyUnresolved],
        'plenty_text' => [3, HistoricalRowRejection::SourceOnlyUnresolved],
        'plenty_text_utf8' => [3, HistoricalRowRejection::SourceOnlyUnresolved],
    ];

    public function __construct(private HistoricalRowDispositions $rows, private TenantContext $tenant) {}

    /**
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Private immutable streams opened after the committed offset.
     * @return array<string, int> Committed occurrences by source table.
     */
    public function execute(string $installation, string $snapshot, array $readers): array
    {
        $this->tenant->id();
        if (trim($installation) === '' || strlen($installation) > 255 || ! mb_check_encoding($installation, 'UTF-8') || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        if (count($readers) !== count(self::TABLES)) {
            throw new InvalidArgumentException('A snapshot must provide exactly the seven residual settings table readers.');
        }
        foreach (array_keys(self::TABLES) as $table) {
            if (! is_callable($readers[$table] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table.'.');
            }
        }

        $counts = [];
        foreach (self::TABLES as $table => [$width, $disposition]) {
            $counts[$table] = $this->rows->recordDisposition($installation, $table, $snapshot, $readers[$table], $width, $disposition);
        }

        return $counts;
    }
}
