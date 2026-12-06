<?php

namespace App\Modules\AnalyticsSettings\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\AnalyticsSettings\Domain\StatisticConfigLayout;
use Generator;
use InvalidArgumentException;

final readonly class ImportAnalyticsSettings
{
    public const TABLE = 'plenty_statistic_config';

    public function __construct(private HistoricalRowDispositions $rows, private TenantContext $tenant) {}

    /**
     * @param  callable(int): iterable<mixed>  $readAfter  The private immutable stream opened after the committed offset.
     */
    public function execute(string $installation, string $snapshot, callable $readAfter): int
    {
        $this->tenant->id();
        if (trim($installation) === '' || strlen($installation) > 255 || ! mb_check_encoding($installation, 'UTF-8') || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        return $this->rows->recordDisposition(
            $installation,
            self::TABLE,
            $snapshot,
            static function (int $offset) use ($readAfter): Generator {
                foreach ($readAfter($offset) as $row) {
                    yield StatisticConfigLayout::recognizes($row) ? $row : null;
                }
            },
            StatisticConfigLayout::WIDTH,
            HistoricalRowRejection::AnalyticsConfigDisabled,
        );
    }
}
