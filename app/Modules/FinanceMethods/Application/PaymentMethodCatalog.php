<?php

namespace App\Modules\FinanceMethods\Application;

use App\Foundation\Finance\PaymentMethodIdentity;
use App\Modules\FinanceMethods\Domain\PaymentSourceTable;
use App\Modules\FinanceMethods\Models\PaymentMethodRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class PaymentMethodCatalog implements PaymentMethodIdentity
{
    public function resolve(string $installation, string $historicalId): ?string
    {
        return PaymentMethodRecord::query()->where('source_hash', hash('sha256', $installation))
            ->where('source_table', PaymentSourceTable::Method->value)
            ->where('source_key_hash', hash('sha256', 'historical:'.$historicalId))
            ->where('disposition', 'mapped')->value('id');
    }

    /** @return LengthAwarePaginator<int, PaymentMethodRecord> */
    public function page(int $page, int $pageSize): LengthAwarePaginator
    {
        return PaymentMethodRecord::query()->where('disposition', 'mapped')
            ->orderBy('historical_id')->orderBy('id')
            ->paginate($pageSize, ['id', 'historical_id'], 'page', $page);
    }
}
