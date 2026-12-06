<?php

namespace App\Modules\ChannelsSettings\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use InvalidArgumentException;

final readonly class ImportChannelSettings
{
    public const TABLES = [
        'plenty_channel_statuses' => [10, HistoricalRowRejection::ArchiveRuntimeStatus],
        'plenty_channel_process_statuses' => [22, HistoricalRowRejection::RegenerateRuntimeStatus],
        'plenty_item_listing_market_ebay_seller_profile' => [6, HistoricalRowRejection::ArchiveProviderProfile],
        'plenty_market_inactive_sku' => [15, HistoricalRowRejection::ArchiveOnly],
        'plenty_market_inactive_sku_tmp' => [15, HistoricalRowRejection::ArchiveOnly],
        'plenty_market_credentials' => [8, HistoricalRowRejection::ConfigureTargetCredentials],
        'plenty_amazon_settings' => [7, HistoricalRowRejection::ConfigureInChannelAdapter],
        'kaufland_settings' => [2, HistoricalRowRejection::ConfigureInChannelAdapter],
        'plenty_market_component' => [4, HistoricalRowRejection::DeferGenericChannelMapping],
        'plenty_amazon_account_channels' => [5, HistoricalRowRejection::DeferToChannelAdapter],
        'plenty_item_listing_market_account' => [9, HistoricalRowRejection::DeferToChannelAdapter],
        'plenty_market_storno' => [4, HistoricalRowRejection::AdapterOnly],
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
            throw new InvalidArgumentException('A snapshot must provide exactly the twelve channel settings table readers.');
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
