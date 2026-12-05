<?php

namespace App\Foundation\Import;

enum HistoricalRowRejection: string
{
    case MissingAssignment = 'missing_assignment';
    case AmbiguousAssignment = 'ambiguous_assignment';
    case TenantMismatch = 'tenant_mismatch';
    case InvalidFields = 'invalid_fields';
    case UnresolvedShop = 'unresolved_shop';
    case AmbiguousShop = 'ambiguous_shop';
    case UnresolvedCountry = 'unresolved_country';
    case UnresolvedLocation = 'unresolved_location';
}
