<?php

namespace App\Modules\ExchangeMonitoring\Domain;

enum MonitoringSourceTable: string
{
    case CatalogStatuses = 'plenty_catalog_statuses';
    case CatalogStatusLogging = 'plenty_catalog_status_logging';
    case ChannelActivityMonitor = 'plenty_channel_activity_monitor';
    case ApiLog = 'plenty_api_log';

    public function width(): int
    {
        return match ($this) {
            self::CatalogStatuses => 17,
            self::CatalogStatusLogging => 10,
            self::ChannelActivityMonitor => 11,
            self::ApiLog => 9,
        };
    }
}
