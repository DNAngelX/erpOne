<?php

namespace App\Foundation\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantOwned);

        static::saving(function (Model $model): void {
            $tenant = app(TenantContext::class)->id();
            $existing = $model->getRawOriginal('tenant_id');
            $requested = $model->getAttribute('tenant_id');

            if (($existing !== null && $existing !== $tenant) || ($requested !== null && $requested !== $tenant)) {
                throw new LogicException('Tenant ownership cannot be overridden.');
            }

            $model->setAttribute('tenant_id', $tenant);
        });

        static::deleting(function (Model $model): void {
            if ($model->getRawOriginal('tenant_id') !== app(TenantContext::class)->id()) {
                throw new LogicException('Tenant ownership cannot be overridden.');
            }
        });
    }
}
