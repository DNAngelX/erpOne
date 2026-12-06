<?php

namespace App\Modules\LegacySync\Domain;

enum LegacySyncTable: string
{
    case Sync = 'plenty_elastic_sync_sync';
    case Option = 'plenty_elastic_sync_option';
    case Mapping = 'plenty_elastic_sync_mapping';
    case MappingRow = 'plenty_elastic_sync_mapping_row';
    case MappingFilter = 'plenty_elastic_sync_mapping_filter';
    case Matching = 'plenty_elastic_sync_matching';
    case Report = 'plenty_elastic_sync_reports';
    case ReportOption = 'plenty_elastic_sync_report_options';
    case Schedule = 'plenty_elastic_sync_schedule_cron_starting';

    public function width(): int
    {
        return match ($this) {
            self::Sync, self::MappingFilter => 8,
            self::Option, self::Mapping, self::Matching, self::ReportOption => 7,
            self::MappingRow => 11,
            self::Report => 14,
            self::Schedule => 5,
        };
    }

    public function isTranslatable(): bool
    {
        return match ($this) {
            self::Report, self::ReportOption, self::Schedule => false,
            default => true,
        };
    }

    public function recognizes(array $row): bool
    {
        if (! array_is_list($row) || count($row) !== $this->width()) {
            return false;
        }
        foreach ($row as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return false;
            }
        }

        return true;
    }
}
