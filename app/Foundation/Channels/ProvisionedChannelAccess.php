<?php

namespace App\Foundation\Channels;

/** Lookup identifiers for access that must be confirmed by the registered adapter. */
final readonly class ProvisionedChannelAccess
{
    public function __construct(
        public string $tenantId,
        public string $adapterId,
        public string $accountId,
        public string $referenceId,
    ) {}
}
