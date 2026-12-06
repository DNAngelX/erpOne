<?php

namespace App\Modules\ChannelsSettings\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Channels\CatalogIdentifier;
use App\Foundation\Channels\ChannelAccessOwnership;
use App\Foundation\Channels\ChannelAdapterAccess;
use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Channels\ProvisionedChannelAccess;
use App\Foundation\Identity\TenantAuthorization;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsSettings\Models\ChannelAdapterReference;
use App\Modules\ChannelsSettings\Models\ChannelSetting;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PersistedChannelAdapterAccess implements ChannelAdapterAccess
{
    /** @param  iterable<ChannelAccessOwnership>  $ownershipVerifiers */
    public function __construct(
        private OriginCatalog $catalog,
        private TenantContext $tenant,
        private TenantAuthorization $authorization,
        private AuditLog $audit,
        private iterable $ownershipVerifiers,
    ) {}

    public function record(int $actorId, string $originId, ProvisionedChannelAccess $access, ?string $replaceReferenceId = null): void
    {
        $tenantId = $this->tenant->id();
        if ($access->tenantId !== $tenantId || ! $this->authorization->permits($actorId, $tenantId, ConfigureChannelSettings::WRITE_PERMISSION)) {
            throw new AuthorizationException;
        }
        $account = $this->adapterAccount($access->adapterId, $access->accountId);
        if (! Str::isUlid($access->referenceId) || ($replaceReferenceId !== null && ! Str::isUlid($replaceReferenceId))) {
            throw new InvalidArgumentException('A target access reference ID is required.');
        }

        $referenceId = strtoupper($access->referenceId);
        $expectedReference = $replaceReferenceId === null ? null : strtoupper($replaceReferenceId);

        DB::transaction(function () use ($actorId, $originId, $tenantId, $access, $account, $referenceId, $expectedReference): void {
            $verifier = $this->ownershipVerifier($access->adapterId);
            if ($verifier === null || ! $verifier->owns($tenantId, $account['account_id'], $referenceId)) {
                throw new AuthorizationException;
            }

            $setting = $this->settingsForOrigin($originId)?->lockForUpdate()->first()
                ?? throw new DomainException('Configure the channel before recording adapter access.');
            $identity = ['channel_setting_id' => $setting->getKey(), ...$account];
            $references = ChannelAdapterReference::query();
            $reference = (clone $references)->where($identity)->lockForUpdate()->first();

            if ($reference?->reference_id === $referenceId) {
                return;
            }
            if ($reference?->reference_id !== $expectedReference) {
                throw new DomainException('The current adapter access reference differs from the expected reference.');
            }

            if ($reference === null) {
                $reference = $references->create([
                    ...$identity,
                    'adapter_id' => $access->adapterId,
                    'reference_id' => $referenceId,
                ]);
            } else {
                $reference->update(['reference_id' => $referenceId]);
            }
            $this->audit->record($actorId, 'channels.adapter.access.set', $reference->getKey());
        }, attempts: 5);
    }

    public function resolve(string $originId, string $adapterId, string $accountId): ?string
    {
        $this->tenant->id();
        $account = $this->adapterAccount($adapterId, $accountId);
        $settingId = $this->settingsForOrigin($originId)?->value('id');

        return $settingId === null
            ? null
            : ChannelAdapterReference::query()->where('channel_setting_id', $settingId)->where($account)->value('reference_id');
    }

    private function ownershipVerifier(string $adapterId): ?ChannelAccessOwnership
    {
        $match = null;
        foreach ($this->ownershipVerifiers as $verifier) {
            if ($verifier->adapterId() === $adapterId) {
                if ($match !== null) {
                    return null;
                }
                $match = $verifier;
            }
        }

        return $match;
    }

    /** @return array{adapter_hash: string, account_id: string} */
    private function adapterAccount(string $adapterId, string $accountId): array
    {
        CatalogIdentifier::validate($adapterId);
        if (! Str::isUlid($accountId)) {
            throw new InvalidArgumentException('A target adapter account ID is required.');
        }

        return ['adapter_hash' => hash('sha256', $adapterId), 'account_id' => strtoupper($accountId)];
    }

    /** @return Builder<ChannelSetting>|null */
    private function settingsForOrigin(string $originId): ?Builder
    {
        $channelId = $this->catalog->resolve($originId)['channel_id'] ?? null;

        return $channelId === null ? null : ChannelSetting::query()->where('channel_hash', hash('sha256', $channelId));
    }
}
