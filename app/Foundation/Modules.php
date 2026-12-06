<?php

namespace App\Foundation;

use App\Modules\AnalyticsSettings\AnalyticsSettingsServiceProvider;
use App\Modules\CalendarRecords\CalendarRecordsServiceProvider;
use App\Modules\ChannelsAdapters\ChannelsAdaptersServiceProvider;
use App\Modules\ChannelsCatalog\ChannelsCatalogServiceProvider;
use App\Modules\ChannelsSettings\ChannelsSettingsServiceProvider;
use App\Modules\ExchangeDefinitions\ExchangeDefinitionsServiceProvider;
use App\Modules\ExchangeMonitoring\ExchangeMonitoringServiceProvider;
use App\Modules\FilesStorage\FilesStorageServiceProvider;
use App\Modules\FinanceMethods\FinanceMethodsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Import\ImportServiceProvider;
use App\Modules\LegacySync\LegacySyncServiceProvider;
use App\Modules\PimAttributes\PimAttributesServiceProvider;
use App\Modules\PimProperties\PimPropertiesServiceProvider;
use App\Modules\Reference\ReferenceServiceProvider;
use App\Modules\SettingsBoards\SettingsBoardsServiceProvider;
use App\Modules\SettingsGeo\SettingsGeoServiceProvider;
use App\Modules\SettingsMisc\SettingsMiscServiceProvider;
use App\Modules\SettingsTenant\SettingsTenantServiceProvider;
use App\Modules\SettingsUnits\SettingsUnitsServiceProvider;
use App\Modules\SettingsVat\SettingsVatServiceProvider;
use App\Modules\Workspace\WorkspaceServiceProvider;
use Illuminate\Support\ServiceProvider;

final class Modules
{
    public static function registerApiRoutes(): void
    {
        require __DIR__.'/../Modules/ChannelsAdapters/Http/routes.php';
        require __DIR__.'/../Modules/ChannelsCatalog/Http/routes.php';
        require __DIR__.'/../Modules/ChannelsSettings/Http/routes.php';
        require __DIR__.'/../Modules/ExchangeDefinitions/Http/routes.php';
        require __DIR__.'/../Modules/ExchangeMonitoring/Http/routes.php';
        require __DIR__.'/../Modules/FilesStorage/Http/routes.php';
        require __DIR__.'/../Modules/FinanceMethods/Http/routes.php';
        require __DIR__.'/../Modules/Identity/Http/routes.php';
        require __DIR__.'/../Modules/Import/Http/routes.php';
        require __DIR__.'/../Modules/LegacySync/Http/routes.php';
        require __DIR__.'/../Modules/PimAttributes/Http/routes.php';
        require __DIR__.'/../Modules/PimProperties/Http/routes.php';
        require __DIR__.'/../Modules/Reference/Http/routes.php';
        require __DIR__.'/../Modules/SettingsBoards/Http/routes.php';
        require __DIR__.'/../Modules/SettingsGeo/Http/routes.php';
        require __DIR__.'/../Modules/SettingsMisc/Http/routes.php';
        require __DIR__.'/../Modules/SettingsTenant/Http/routes.php';
        require __DIR__.'/../Modules/SettingsUnits/Http/routes.php';
        require __DIR__.'/../Modules/SettingsVat/Http/routes.php';
        require __DIR__.'/../Modules/Workspace/Http/routes.php';
    }

    /** @return list<class-string<ServiceProvider>> */
    public static function providers(): array
    {
        return [
            AnalyticsSettingsServiceProvider::class,
            CalendarRecordsServiceProvider::class,
            ChannelsAdaptersServiceProvider::class,
            ChannelsCatalogServiceProvider::class,
            ChannelsSettingsServiceProvider::class,
            ExchangeDefinitionsServiceProvider::class,
            ExchangeMonitoringServiceProvider::class,
            FilesStorageServiceProvider::class,
            FinanceMethodsServiceProvider::class,
            IdentityServiceProvider::class,
            ImportServiceProvider::class,
            LegacySyncServiceProvider::class,
            PimAttributesServiceProvider::class,
            PimPropertiesServiceProvider::class,
            ReferenceServiceProvider::class,
            SettingsBoardsServiceProvider::class,
            SettingsGeoServiceProvider::class,
            SettingsMiscServiceProvider::class,
            SettingsTenantServiceProvider::class,
            SettingsUnitsServiceProvider::class,
            SettingsVatServiceProvider::class,
            WorkspaceServiceProvider::class,
        ];
    }
}
