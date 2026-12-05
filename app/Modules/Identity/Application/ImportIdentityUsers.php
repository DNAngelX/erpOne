<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Domain\UserIdPosition;
use App\Modules\Identity\Models\HistoricalUserIdentity;
use InvalidArgumentException;

final readonly class ImportIdentityUsers
{
    /** Recognized widths and dispositions from the identity.users package. */
    public const TABLES = [
        'plenty_user' => [80, null],
        'oauth_access_tokens' => [9, HistoricalRowRejection::ExcludedAuthentication],
        'oauth_refresh_tokens' => [4, HistoricalRowRejection::ExcludedAuthentication],
        'oauth_clients' => [10, HistoricalRowRejection::ExcludedAuthentication],
        'hydra_oauth_client' => [7, HistoricalRowRejection::ExcludedAuthentication],
        'plenty_customer_external_access' => [5, HistoricalRowRejection::ExcludedAuthentication],
        'plenty_user_discourse' => [4, HistoricalRowRejection::ExcludedAuthentication],
        'plenty_user_copy_1412157172' => [68, HistoricalRowRejection::SourceHistory],
        'plenty_login_monitor' => [6, HistoricalRowRejection::SourceHistory],
        'plenty_authorized_users' => [8, HistoricalRowRejection::PrivateSourceOnly],
    ];

    public function __construct(
        private HistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Private immutable streams opened after the committed offset.
     * @return array<string, int> Committed occurrences by source table, including deferred and excluded rows.
     */
    public function execute(string $sourceSystem, string $snapshot, array $readers, ?UserIdPosition $confirmedUserId = null): array
    {
        $this->tenant->id();
        if (trim($sourceSystem) === '' || mb_strlen($sourceSystem) > 255 || trim($snapshot) === '') {
            throw new InvalidArgumentException('Provide a source installation of up to 255 characters and an immutable snapshot ID.');
        }
        if (count($readers) !== count(self::TABLES)) {
            throw new InvalidArgumentException('Provide the ten identity table readers.');
        }
        foreach (array_keys(self::TABLES) as $table) {
            if (! is_callable($readers[$table] ?? null)) {
                throw new InvalidArgumentException('Missing reader for '.$table.'.');
            }
        }

        $userKey = fn (array $row): ?string => $confirmedUserId?->key($row);
        $counts = [];
        foreach (self::TABLES as $table => [$width, $disposition]) {
            if ($disposition !== null) {
                $counts[$table] = $this->dispositions->recordDisposition($sourceSystem, $table, $snapshot, $readers[$table], $width, $disposition);

                continue;
            }

            $counts[$table] = $this->rows->execute(
                $sourceSystem,
                $table,
                $snapshot,
                $readers[$table],
                $width,
                $userKey,
                fn (string $key): string => HistoricalUserIdentity::query()->create([
                    'source_system' => $sourceSystem,
                    'source_hash' => hash('sha256', $sourceSystem),
                    'source_key' => $key,
                ])->getKey(),
                trackRepeats: true,
            );
        }

        return $counts;
    }
}
