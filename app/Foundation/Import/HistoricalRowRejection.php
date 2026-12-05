<?php

namespace App\Foundation\Import;

enum HistoricalRowRejection: string
{
    case ExcludedAuthentication = 'excluded_authentication';
    case PendingAuthorizationReview = 'pending_authorization_review';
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
    case PendingTaskMapping = 'pending_task_mapping';
    case RebuildTaskSearchIndex = 'rebuild_task_search_index';
    case PendingLegacySettingsMapping = 'pending_legacy_settings_mapping';
    case SourceOnlyUnresolved = 'source_only_unresolved';
}
