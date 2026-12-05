<?php

namespace App\Foundation;

use App\Modules\ChannelsAdapters\ChannelsAdaptersServiceProvider;
use App\Modules\ChannelsCatalog\ChannelsCatalogServiceProvider;
use App\Modules\FilesStorage\FilesStorageServiceProvider;
use App\Modules\FinanceMethods\FinanceMethodsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Import\ImportServiceProvider;
use App\Modules\Reference\ReferenceServiceProvider;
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
        require __DIR__.'/../Modules/FilesStorage/Http/routes.php';
        require __DIR__.'/../Modules/FinanceMethods/Http/routes.php';
        require __DIR__.'/../Modules/Identity/Http/routes.php';
        require __DIR__.'/../Modules/Import/Http/routes.php';
        require __DIR__.'/../Modules/Reference/Http/routes.php';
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
            ChannelsAdaptersServiceProvider::class,
            ChannelsCatalogServiceProvider::class,
            FilesStorageServiceProvider::class,
            FinanceMethodsServiceProvider::class,
            IdentityServiceProvider::class,
            ImportServiceProvider::class,
            ReferenceServiceProvider::class,
            SettingsGeoServiceProvider::class,
            SettingsMiscServiceProvider::class,
            SettingsTenantServiceProvider::class,
            SettingsUnitsServiceProvider::class,
            SettingsVatServiceProvider::class,
            WorkspaceServiceProvider::class,
        ];
    }
}
