<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;
use Tests\Support\UnitSettingsFixture as Units;

function assertUnitsContract(TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/units', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('lists only tenant units with verified data and stable pagination for equal ISO codes', function (): void {
    $identity = IdentityFixture::create(['settings.units.read']);
    $other = IdentityFixture::create(['settings.units.read'], $identity->user);
    Units::import($identity, [
        'plenty_unit' => [Units::unit(7), Units::unit(8), Units::unit(9, 'ZZY')],
        'plenty_unit_lang' => [[7, 'en', 'Example unit'], [7, 'de', 'Testeinheit'], [8, 'en', 'Second unit']],
        'plenty_unit_combination' => [[70, 7, '2.500']],
    ]);
    Units::import($other, [
        'plenty_unit' => [Units::unit(7, 'AAA')],
        'plenty_unit_lang' => [[7, 'en', 'Other tenant']],
    ]);
    $expected = DB::table('units')->where('tenant_id', $identity->tenant->id)->orderBy('iso_code')->orderBy('id')->get();
    $headers = $identity->headers();
    $clientRequestId = 'c0d0435e-dde0-4512-849b-a650298db8e4';

    $all = $this->getJson('/api/v1/units', [...$headers, 'X-Request-ID' => $clientRequestId])->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1]);
    assertUnitsContract($all);
    expect($all->json('request_id'))->not->toBe($clientRequestId);
    expect($all->json('data'))->toBe($expected->map(fn (object $unit): array => [
        'id' => $unit->id,
        'iso_code' => $unit->iso_code,
        'names' => match ($unit->source_id) {
            '7' => [['language' => 'de', 'name' => 'Testeinheit'], ['language' => 'en', 'name' => 'Example unit']],
            '8' => [['language' => 'en', 'name' => 'Second unit']],
            default => [],
        },
    ])->all());

    foreach ($expected as $index => $unit) {
        $page = $index + 1;
        assertUnitsContract($this->getJson('/api/v1/units?per_page=1&page='.$page, $headers)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $unit->id)
            ->assertJsonPath('meta', ['page' => $page, 'per_page' => 1, 'total' => 3, 'last_page' => 3]));
    }
    assertUnitsContract($this->getJson('/api/v1/units?per_page=1&page=4', $headers)->assertOk()->assertJsonPath('data', []));
});

it('enforces the units request contract, token scope, live membership and action permission', function (): void {
    $identity = IdentityFixture::create(['settings.units.read']);
    $other = IdentityFixture::create([], $identity->user);
    $path = '/api/v1/units';
    assertUnitsContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));

    auth()->forgetGuards();
    assertUnitsContract($this->getJson($path, $other->headers())->assertForbidden()->assertJsonPath('error.code', 'forbidden'));

    auth()->forgetGuards();
    $headers = $identity->headers();
    assertUnitsContract($this->getJson($path, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    assertUnitsContract($this->getJson($path.'?page=10001&per_page=0&sort=iso_code&filter[iso_code]=ZZX', $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page', 'sort', 'filter'], 'error.details'));
    assertUnitsContract($this->getJson($path, $headers)->assertOk()->assertJsonPath('data', []));

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $request = fn (array $query): ServerRequest => (new ServerRequest('GET', 'http://localhost'.$path.'?'.http_build_query($query), $headers))
        ->withQueryParams($query);
    $validator->validate($request(['page' => 10000, 'per_page' => 100]));
    expect(fn () => $validator->validate($request(['page' => 10001, 'per_page' => 0])))->toThrow(ValidationFailed::class);

    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->where('user_id', $identity->user->id)->delete();
    assertUnitsContract($this->getJson($path, $headers)->assertForbidden());
});
