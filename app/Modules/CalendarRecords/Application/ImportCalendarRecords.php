<?php

namespace App\Modules\CalendarRecords\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use InvalidArgumentException;

final readonly class ImportCalendarRecords
{
    /** Recognized widths and dispositions from the calendar.records package. */
    public const TABLES = [
        'plenty_calendars' => [14, HistoricalRowRejection::CalendarMetadataStaged],
        'plenty_calendar_objects_type' => [8, HistoricalRowRejection::CalendarItemTypeStaged],
        'plenty_calendar_buffer_times' => [5, HistoricalRowRejection::CalendarBufferRuleStaged],
        'plenty_calendar_principals' => [5, HistoricalRowRejection::CalendarAclDefaultDeny],
        'plenty_calendar_objects' => [29, HistoricalRowRejection::CalendarItemNoReminders],
        'plenty_calendar_events' => [7, HistoricalRowRejection::CalendarEventSourceArchive],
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
            throw new InvalidArgumentException('A snapshot must provide exactly the six calendar table readers.');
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
