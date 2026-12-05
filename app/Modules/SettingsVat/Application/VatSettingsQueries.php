<?php

namespace App\Modules\SettingsVat\Application;

use App\Foundation\Settings\AccountingLocationIdentity;
use App\Modules\SettingsVat\Models\PostingAccount;
use App\Modules\SettingsVat\Models\VatConfiguration;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class VatSettingsQueries
{
    public function __construct(private AccountingLocationIdentity $locations) {}

    public function effective(string $locationId, int $countryId, string $date): VatConfiguration
    {
        $matches = VatConfiguration::query()
            ->where('source_hash', $this->locationSourceHash($locationId))
            ->where('location_id', $locationId)
            ->where('country_id', $countryId)
            ->where('evidence_status', 'confirmed')
            ->where('started_at', '<=', $date)
            ->where(fn (Builder $query) => $query->whereNull('invalid_from')->orWhere('invalid_from', '>', $date))
            ->limit(2)
            ->get();

        $configuration = $matches->first();
        if ($configuration === null) {
            throw new NotFoundHttpException;
        }
        if ($matches->count() > 1 || $configuration->disputed) {
            throw new ConflictHttpException;
        }

        return $configuration;
    }

    /** @return LengthAwarePaginator<int, PostingAccount> */
    public function postingAccounts(string $locationId, int $page, int $pageSize): LengthAwarePaginator
    {
        return PostingAccount::query()
            ->where('source_hash', $this->locationSourceHash($locationId))
            ->where('location_id', $locationId)
            ->where('disputed', false)
            ->orderBy('position')
            ->orderBy('id')
            ->paginate($pageSize, ['id', 'source_id', 'type', 'position', 'subtype', 'name', 'account'], 'page', $page);
    }

    private function locationSourceHash(string $locationId): string
    {
        return $this->locations->sourceHash($locationId) ?? throw new NotFoundHttpException;
    }
}
