<?php

namespace App\Foundation\Finance;

interface PaymentMethodIdentity
{
    /** Resolve a verified historical identifier in the active tenant and source installation. */
    public function resolve(string $installation, string $historicalId): ?string;
}
