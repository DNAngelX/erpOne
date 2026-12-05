<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use InvalidArgumentException;

final readonly class ImportIdentityRoles
{
    public const TABLES = [
        'plenty_user_role' => 9,
        'plenty_user_role_link' => 2,
        'plenty_user_role_permission' => 4,
        'plenty_user_role_permission_relation' => 5,
    ];

    public function __construct(private HistoricalRowDispositions $rows, private TenantContext $tenant) {}

    /**
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Private immutable streams opened after the committed offset.
     * @return array<string, int> Committed occurrences per table in the current intake tenant.
     */
    public function execute(string $sourceSystem, string $snapshot, array $readers): array
    {
        $this->tenant->id();
        if (trim($sourceSystem) === '' || mb_strlen($sourceSystem) > 255 || trim($snapshot) === '') {
            throw new InvalidArgumentException('Provide a source installation and an immutable snapshot ID.');
        }
        if (count($readers) !== count(self::TABLES)) {
            throw new InvalidArgumentException('Provide the four authorization table readers.');
        }
        foreach (array_keys(self::TABLES) as $table) {
            if (! is_callable($readers[$table] ?? null)) {
                throw new InvalidArgumentException('Missing reader for '.$table.'.');
            }
        }

        $counts = [];
        foreach (self::TABLES as $table => $width) {
            $counts[$table] = $this->rows->recordDisposition(
                $sourceSystem,
                $table,
                $snapshot,
                $readers[$table],
                $width,
                HistoricalRowRejection::PendingAuthorizationReview,
            );
        }

        return $counts;
    }
}
