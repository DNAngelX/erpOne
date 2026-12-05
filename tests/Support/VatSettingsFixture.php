<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\SettingsGeo\Application\ImportGeography;
use App\Modules\SettingsVat\Application\ImportVatSettings;
use Illuminate\Support\Facades\DB;

final class VatSettingsFixture
{
    public const INSTALLATION = 'fixture-vat-installation';

    public const VAT = 'plenty_country_vat';

    public const POSTING = 'plenty_accounting_posting_accounts';

    public static function parents(IdentityFixture $identity, string $installation = self::INSTALLATION): array
    {
        $countryRows = [
            [301, 'Fixture Coast', null, 2, 4, 'XC', 'XCT', 'de', null, null, null],
            [302, 'Fixture Inland', null, 2, 4, 'XI', 'XIN', 'de', null, null, null],
        ];
        self::countries($identity, $countryRows, 'parents', $installation);
        TenantSettingsFixture::import($identity, TenantSettingsFixture::rows(), 'parents', $installation);

        $owner = ['tenant_id' => $identity->tenant->id, 'source_hash' => hash('sha256', $installation)];

        return [
            'countries' => DB::table('geo_import_records')->where($owner)->orderBy('id')->pluck('id')->all(),
            'locations' => DB::table('accounting_locations')->where($owner)->pluck('id', 'source_id')->all(),
        ];
    }

    public static function countries(IdentityFixture $identity, iterable $countryRows, string $snapshot, string $installation = self::INSTALLATION): void
    {
        $readers = ['plenty_shipping_country' => new SequentialRows($countryRows)];
        foreach ([
            'plenty_currency', 'plenty_shipping_country_name', 'plenty_shipping_country_state',
            'plenty_currency_name', 'plenty_currency_country_relation', 'plenty_regional_language',
        ] as $table) {
            $readers[$table] = new SequentialRows([]);
        }
        app(TenantContext::class)->run(
            $identity->tenant->id,
            fn () => app(ImportGeography::class)->execute($installation, $snapshot, $readers),
        );
    }

    public static function configuration(int $id = 701, int $country = 301, int $location = 71): array
    {
        $row = array_fill(0, 30, null);
        $row[0] = $id;
        $row[1] = $country;
        $row[3] = '1999-01-01';
        $row[4] = $location;
        $row[5] = 1.2345678901234567;
        $row[9] = 'fixture-margin';

        return $row;
    }

    public static function posting(int $id = 801, int $location = 71, string $account = '004200', int $position = 4): array
    {
        return [$id, $location, 'fixture-type', $position, 'fixture-subtype', 'Fixture account', $account, null, 'retained 9', 'retained 10'];
    }

    public static function evidence(
        int $id = 701,
        int $country = 301,
        int $location = 71,
        string $start = '2024-01-01',
        ?string $end = '2024-07-01',
    ): array {
        return [
            'id' => $id,
            'countryId' => $country,
            'locationId' => $location,
            'startedAt' => $start,
            'invalidFrom' => $end,
            'vatRates' => [
                ['id' => 940, 'name' => 'Fixture standard', 'vatRate' => '17.5000', 'revenueAccount' => '000871'],
                ['id' => 120, 'name' => 'Fixture zero', 'vatRate' => '0.00', 'revenueAccount' => null],
            ],
        ];
    }

    public static function import(
        IdentityFixture $identity,
        array $vat,
        array $posting,
        array $evidence,
        string $snapshot = 'vat-snapshot',
        string $installation = self::INSTALLATION,
        ?array $assignments = null,
    ): array {
        return self::importReaders($identity, [
            self::VAT => new SequentialRows($vat),
            self::POSTING => new SequentialRows($posting),
        ], $evidence, $snapshot, $installation, $assignments);
    }

    public static function importReaders(
        IdentityFixture $identity,
        array $readers,
        array $evidence,
        string $snapshot = 'vat-snapshot',
        string $installation = self::INSTALLATION,
        ?array $assignments = null,
    ): array {
        $assignments ??= [$installation => [$identity->tenant->id]];

        return app(TenantContext::class)->run(
            $identity->tenant->id,
            fn () => app(ImportVatSettings::class)->execute($installation, $snapshot, $assignments, $readers, $evidence),
        );
    }
}
