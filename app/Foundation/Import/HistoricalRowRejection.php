<?php

namespace App\Foundation\Import;

enum HistoricalRowRejection: string
{
    case ExcludedAuthentication = 'excluded_authentication';
    case SourceHistory = 'source_history';
    case PrivateSourceOnly = 'private_source_only';
    case MissingAssignment = 'missing_assignment';
    case AmbiguousAssignment = 'ambiguous_assignment';
    case TenantMismatch = 'tenant_mismatch';
    case InvalidFields = 'invalid_fields';
    case UnresolvedUnit = 'unresolved_unit';
    case UnresolvedShop = 'unresolved_shop';
    case AmbiguousShop = 'ambiguous_shop';
    case UnresolvedCountry = 'unresolved_country';
    case UnresolvedLocation = 'unresolved_location';
}
