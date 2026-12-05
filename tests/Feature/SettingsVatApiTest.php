<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;
use Tests\Support\VatSettingsFixture as Vat;

function vatSettingsPath(IdentityFixture $identity, string $operation, array $parameters = []): string
{
    return '/api/v1/tenants/'.$identity->tenant->id.'/settings/'.$operation.($parameters === [] ? '' : '?'.http_build_query($parameters));
}

function assertVatSettingsResponse(string $operation, TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/tenants/{tenantId}/settings/'.$operation, 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('resolves VAT at exact date boundaries for independent countries and shop-linked locations', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $parents = Vat::parents($identity);
    $foreign = Vat::parents(IdentityFixture::create(), 'fixtures-other-vat');
    Vat::import($identity, [
        Vat::configuration(),
        Vat::configuration(702),
        Vat::configuration(703, country: 302),
        Vat::configuration(704, location: 72),
        Vat::configuration(705),
    ], [Vat::posting()], [
        Vat::evidence(),
        Vat::evidence(702, start: '2024-07-01', end: null),
        Vat::evidence(703, country: 302),
        Vat::evidence(704, location: 72),
    ]);

    $operation = 'vat/effective';
    $headers = $identity->headers();
    $parameters = ['location_id' => $parents['locations'][71], 'country_id' => $parents['countries'][0], 'date' => '2024-01-01'];
    $path = fn (array $overrides = []): string => vatSettingsPath($identity, $operation, array_replace($parameters, $overrides));
    $first = $this->getJson($path(), $headers)->assertOk()
        ->assertJsonPath('data.source_id', 701)
        ->assertJsonPath('data.country_id', (int) $parents['countries'][0])
        ->assertJsonPath('data.location_id', $parents['locations'][71])
        ->assertJsonPath('data.rates', [
            ['source_id' => 120, 'percentage' => '0.00', 'name' => 'Fixture zero', 'revenue_account' => null],
            ['source_id' => 940, 'percentage' => '17.5000', 'name' => 'Fixture standard', 'revenue_account' => '000871'],
        ])
        ->assertJsonMissingPath('data.retained_positions');
    assertVatSettingsResponse($operation, $first);
    assertVatSettingsResponse($operation, $this->getJson($path(['date' => '2023-12-31']), $headers)->assertNotFound());
    $this->getJson($path(['date' => '2024-06-30']), $headers)->assertOk()->assertJsonPath('data.source_id', 701);
    assertVatSettingsResponse($operation, $this->getJson($path(['date' => '2024-07-01']), $headers)
        ->assertOk()->assertJsonPath('data.source_id', 702)->assertJsonPath('data.invalid_from', null));
    $this->getJson($path(['country_id' => $parents['countries'][1]]), $headers)->assertOk()->assertJsonPath('data.source_id', 703);
    $this->getJson($path(['location_id' => $parents['locations'][72]]), $headers)->assertOk()->assertJsonPath('data.source_id', 704);
    $this->getJson($path(['country_id' => $foreign['countries'][0]]), $headers)->assertNotFound();
    $this->getJson($path(['location_id' => $foreign['locations'][71]]), $headers)->assertNotFound();
    $this->getJson(vatSettingsPath($identity, 'posting-accounts', ['location_id' => $parents['locations'][71]]), $headers)
        ->assertOk()->assertJsonPath('data.0.account', '004200');

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $request = fn (array $query): ServerRequest => (new ServerRequest('GET', 'http://localhost'.$path($query), $headers))->withQueryParams($query);
    $validator->validate($request($parameters));
    $invalid = array_replace($parameters, ['date' => '2024-01-01T00:00:00Z', 'country_id' => 0]);
    expect(fn () => $validator->validate($request($invalid)))->toThrow(ValidationFailed::class);
    assertVatSettingsResponse($operation, $this->getJson($path(['date' => '2024-02-30', 'country_id' => 0]), $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['date', 'country_id'], 'error.details'));
});

it('refuses overlapping validity and excludes configurations with disputed source evidence', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $parents = Vat::parents($identity);
    $original = Vat::evidence();
    Vat::import($identity, [Vat::configuration(), Vat::configuration(702)], [], [
        $original,
        Vat::evidence(702, start: '2024-04-01', end: '2024-08-01'),
    ]);
    $operation = 'vat/effective';
    $headers = $identity->headers();
    $path = fn (string $date): string => vatSettingsPath($identity, $operation, [
        'location_id' => $parents['locations'][71],
        'country_id' => $parents['countries'][0],
        'date' => $date,
    ]);
    assertVatSettingsResponse($operation, $this->getJson($path('2024-04-01'), $headers)->assertConflict()->assertJsonPath('error.code', 'conflict'));

    $before = DB::table('vat_configurations')->where('source_id', 701)->first();
    $this->getJson($path('2024-02-01'), $headers)->assertOk()->assertJsonPath('data.id', $before->id);
    $changed = $original;
    $changed['vatRates'][0]['vatRate'] = '18.50';
    Vat::import($identity, [Vat::configuration()], [], [$changed], 'changed-evidence');
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row']);
    $this->assertDatabaseHas('vat_configurations', ['id' => $before->id, 'rates' => $before->rates, 'disputed' => true]);
    assertVatSettingsResponse($operation, $this->getJson($path('2024-02-01'), $headers)->assertConflict());
    $this->getJson($path('2024-07-01'), $headers)->assertOk()->assertJsonPath('data.source_id', 702);
});

it('preserves effective rates when equivalent lists have different internal append positions', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $parents = Vat::parents($identity);
    $original = Vat::configuration();
    Vat::import($identity, [$original], [], [Vat::evidence()]);
    $id = DB::table('vat_configurations')->sole()->id;

    $row = $original;
    $row[30] = null;
    unset($row[30]);
    expect($row)->toBe($original);
    Vat::import($identity, [$row], [], [Vat::evidence()], 'equivalent-list-after-unset');

    $operation = 'vat/effective';
    $path = vatSettingsPath($identity, $operation, [
        'location_id' => $parents['locations'][71], 'country_id' => $parents['countries'][0], 'date' => '2024-02-01',
    ]);
    assertVatSettingsResponse($operation, $this->getJson($path, $identity->headers())->assertOk()
        ->assertJsonPath('data.id', $id)->assertJsonPath('data.rates.1.percentage', '17.5000'));
    $this->assertDatabaseCount('vat_configurations', 1);
    $this->assertDatabaseMissing('import_outcomes', ['reason' => 'unknown_shape']);
});

it('withholds accepted rates and accounts disputed by a malformed occurrence with a recoverable ID', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $parents = Vat::parents($identity);
    $vat = Vat::configuration();
    $posting = Vat::posting();
    Vat::import($identity, [$vat], [$posting, Vat::posting(802)], [Vat::evidence()]);

    $headers = $identity->headers();
    $location = ['location_id' => $parents['locations'][71]];
    $effective = vatSettingsPath($identity, 'vat/effective', $location + ['country_id' => $parents['countries'][0], 'date' => '2024-02-01']);
    $accounts = vatSettingsPath($identity, 'posting-accounts', $location);
    $this->getJson($effective, $headers)->assertOk()->assertJsonPath('data.source_id', 701);
    $this->getJson($accounts, $headers)->assertOk()->assertJsonCount(2, 'data');

    $rates = DB::table('vat_configurations')->sole()->rates;
    unset($vat[2], $posting[2]);
    Vat::import($identity, [$vat], [$posting], [], 'sparse-source-rows');

    assertVatSettingsResponse('vat/effective', $this->getJson($effective, $headers)->assertConflict()->assertJsonPath('error.code', 'conflict'));
    assertVatSettingsResponse('posting-accounts', $this->getJson($accounts, $headers)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.source_id', 802));
    $this->assertDatabaseHas('vat_configurations', ['source_id' => 701, 'rates' => $rates, 'disputed' => true]);
    $this->assertDatabaseHas('posting_accounts', ['source_id' => 801, 'account' => '004200', 'disputed' => true]);
    expect(DB::table('import_outcomes')->where('reason', 'unknown_shape')->whereNotNull('rejected_key_hash')->count())->toBe(2);
});

it('pages posting accounts by location and rejects foreign resources, permissions and invalid inputs', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $other = IdentityFixture::create([], $identity->user);
    $local = Vat::parents($identity);
    $foreign = Vat::parents($other, 'fixtures-foreign');
    Vat::import($identity, [], [Vat::posting(), Vat::posting(802), Vat::posting(803, 72)], []);
    Vat::import($other, [], [Vat::posting()], [], installation: 'fixtures-foreign');
    $expected = DB::table('posting_accounts')->where('location_id', $local['locations'][71])->orderBy('id')->pluck('source_id')->map(fn ($id) => (int) $id)->all();

    $operation = 'posting-accounts';
    $localQuery = ['location_id' => $local['locations'][71]];
    $path = vatSettingsPath($identity, $operation, $localQuery);
    assertVatSettingsResponse($operation, $this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));

    auth()->forgetGuards();
    $headers = $other->headers();
    $otherPath = vatSettingsPath($other, $operation, ['location_id' => $foreign['locations'][71]]);
    assertVatSettingsResponse($operation, $this->getJson($otherPath, $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden'));

    auth()->forgetGuards();
    $headers = $identity->headers();
    assertVatSettingsResponse($operation, $this->getJson($otherPath, $headers)->assertForbidden());
    assertVatSettingsResponse($operation, $this->getJson($otherPath, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    $foreignLocation = vatSettingsPath($identity, $operation, ['location_id' => $foreign['locations'][71]]);
    assertVatSettingsResponse($operation, $this->getJson($foreignLocation, $headers)->assertNotFound());

    $first = $this->getJson($path.'&per_page=1', $headers)->assertOk()
        ->assertJsonPath('data.0.source_id', $expected[0])
        ->assertJsonMissingPath('data.0.source_installation')
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2]);
    assertVatSettingsResponse($operation, $first);
    $this->getJson($path.'&page=2&per_page=1', $headers)->assertOk()->assertJsonPath('data.0.source_id', $expected[1]);
    $this->getJson($path.'&page=3&per_page=1', $headers)->assertOk()->assertJsonPath('data', []);
    assertVatSettingsResponse($operation, $this->getJson($path.'&page=10001&per_page=0&sort=position', $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page', 'sort'], 'error.details'));

    Vat::import($identity, [], [Vat::posting(account: '999999')], [], 'changed-account');
    $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.0.source_id', 802)->assertJsonPath('meta.total', 1);
    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->where('user_id', $identity->user->id)->delete();
    assertVatSettingsResponse($operation, $this->getJson($path, $headers)->assertForbidden());
});
