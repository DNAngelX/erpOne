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
    case UnresolvedAttribute = 'unresolved_attribute';
    case UnresolvedUnit = 'unresolved_unit';
    case UnresolvedShop = 'unresolved_shop';
    case AmbiguousShop = 'ambiguous_shop';
    case UnresolvedCountry = 'unresolved_country';
    case UnresolvedLocation = 'unresolved_location';
    case PendingTaskMapping = 'pending_task_mapping';
    case RebuildTaskSearchIndex = 'rebuild_task_search_index';
    case PendingLegacySettingsMapping = 'pending_legacy_settings_mapping';
    case PendingAttributeValueMapping = 'pending_option_value_mapping';
    case PendingAttributeValueTranslationMapping = 'pending_option_label_mapping';
    case PendingAttributeValueMarketMapping = 'pending_option_market_mapping';
    case PendingAttributeValueSetMembershipMapping = 'pending_option_membership';
    case RetainedAttributeValueSetIdentity = 'retained_option_set_identity';
    case SourceOnlyUnresolved = 'source_only_unresolved';
    case AnalyticsConfigDisabled = 'analytics_config_disabled';
    case CalendarMetadataStaged = 'calendar_metadata_staged';
    case CalendarItemTypeStaged = 'calendar_item_type_staged';
    case CalendarBufferRuleStaged = 'calendar_buffer_rule_staged';
    case CalendarAclDefaultDeny = 'calendar_acl_default_deny';
    case CalendarItemNoReminders = 'calendar_item_no_reminders';
    case CalendarEventSourceArchive = 'calendar_event_source_archive';
    case InactiveApiFilter = 'inactive_api_filter';
    case PendingExchangeMapping = 'pending_exchange_mapping';
    case UnverifiedExportParent = 'unverified_export_parent';
    case PendingLegacySyncMapping = 'pending_legacy_sync_mapping';
    case LegacySyncReportArchive = 'legacy_sync_report_archive';
    case LegacySyncScheduleArchive = 'legacy_sync_schedule_archive';
    case ArchiveRuntimeStatus = 'archive_runtime_status';
    case RegenerateRuntimeStatus = 'regenerate_runtime_status';
    case ArchiveProviderProfile = 'archive_provider_profile';
    case ArchiveOnly = 'archive_only';
    case ConfigureTargetCredentials = 'configure_target_credentials';
    case ConfigureInChannelAdapter = 'configure_in_channel_adapter';
    case DeferGenericChannelMapping = 'defer_generic_channel_mapping';
    case DeferToChannelAdapter = 'defer_to_channel_adapter';
    case AdapterOnly = 'adapter_only';
}
