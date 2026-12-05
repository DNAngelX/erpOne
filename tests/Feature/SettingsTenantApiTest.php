<?php

use App\Foundation\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

function assertStoreListContract(TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/tenants/{tenantId}/stores', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('registers the store permission on an existing catalog and only enables explicit grants', function (): void {
    $identity = IdentityFixture::create(['entries.read']);
    $permission = 'settings.stores.read';
    $path = '/api/v1/tenants/'.$identity->tenant->id.'/stores';
    $headers = $identity->headers();
    $grant = ['role_id' => $identity->roleId, 'permission' => $permission];

    $this->assertDatabaseHas('permissions', ['name' => $permission]);
    DB::table('permissions')->where('name', $permission)->delete();
    expect(fn () => DB::transaction(fn () => DB::table('role_permissions')->insert($grant)))
        ->toThrow(QueryException::class);

    $migration = require app_path('Modules/Identity/Database/Migrations/2026_01_01_000005_register_settings_stores_read_permission.php');
    $migration->up();
    $migration->up();
    $this->assertDatabaseHas('permissions', ['name' => $permission]);
    $this->assertDatabaseMissing('role_permissions', $grant);
    assertStoreListContract($this->getJson($path, $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden'));

    DB::table('role_permissions')->insert($grant);
    assertStoreListContract($this->getJson($path, $headers)->assertOk()->assertJsonPath('data', []));
});

it('requires a bearer token bound to the header and path with a live membership', function (): void {
    $identity = IdentityFixture::create(['settings.stores.read']);
    $other = IdentityFixture::create(['settings.stores.read'], $identity->user);
    $path = '/api/v1/tenants/'.$identity->tenant->id.'/stores';
    $foreignPath = '/api/v1/tenants/'.$other->tenant->id.'/stores';
    $headers = $identity->headers();

    $storeQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$storeQueries): void {
        if (preg_match('/\bfrom\s+["`]?stores\b/i', $query->sql) === 1) {
            $storeQueries[] = $query->sql;
        }
    });

    assertStoreListContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();
    assertStoreListContract($this->getJson($foreignPath, $headers)->assertForbidden());
    assertStoreListContract($this->getJson($foreignPath, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    assertStoreListContract($this->getJson('/api/v1/tenants/invalid/stores', $headers)->assertNotFound());

    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->where('user_id', $identity->user->id)->delete();
    assertStoreListContract($this->getJson($path, $headers)->assertForbidden());
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    expect($storeQueries)->toBeEmpty();
});

it('exposes imported shops for one tenant with stable paging and no historical provenance fields', function (): void {
    $identity = IdentityFixture::create(['settings.stores.read']);
    $other = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    $rows['plenty_webstore'][0][0] = 0;
    $rows['plenty_accounting_location'][0][3] = 0;
    TenantSettingsFixture::import($identity, $rows);
    TenantSettingsFixture::import($other, $rows, installation: 'fixture-installation-b');

    $expected = DB::table('stores')->where('tenant_id', $identity->tenant->id)->orderBy('id')->get()->map(
        fn (object $store): array => [
            'id' => $store->id,
            'source_id' => (int) $store->source_id,
            'type' => $store->type,
            'store_identifier' => (int) $store->store_identifier,
            'name' => $store->name,
        ],
    )->all();
    expect(array_column($expected, 'source_id'))->toContain(0);

    $path = '/api/v1/tenants/'.strtoupper($identity->tenant->id).'/stores';
    $headers = $identity->headers();

    $full = $this->getJson($path, $headers)->assertOk()
        ->assertJsonPath('data', $expected)
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1]);
    assertStoreListContract($full);

    $first = $this->getJson($path.'?per_page=1', $headers)->assertOk()
        ->assertJsonPath('data', [$expected[0]])
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2]);
    assertStoreListContract($first);

    $this->getJson($path.'?per_page=1&page=2', $headers)->assertOk()->assertJsonPath('data', [$expected[1]]);
    $this->getJson($path.'?per_page=1&page=3', $headers)->assertOk()->assertJsonPath('data', []);
    $this->getJson($path.'?sort=-name&per_page=1', $headers)->assertOk()->assertJsonPath('data', [$expected[1]]);
});

it('rejects invalid sorting filters and pagination with the Foundation schema', function (): void {
    $identity = IdentityFixture::create(['settings.stores.read']);
    $path = '/api/v1/tenants/'.$identity->tenant->id.'/stores';
    $headers = $identity->headers();
    $validQuery = ['sort' => '-name', 'page' => '10000', 'per_page' => '100'];
    $invalidQuery = ['sort' => 'source_id', 'page' => '10001', 'per_page' => '0'];
    $valid = $path.'?'.http_build_query($validQuery);
    $invalid = $path.'?'.http_build_query($invalidQuery);

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $validRequest = (new ServerRequest('GET', 'http://localhost'.$valid, $headers))->withQueryParams($validQuery);
    $invalidRequest = (new ServerRequest('GET', 'http://localhost'.$invalid, $headers))->withQueryParams($invalidQuery);
    expect(fn () => $validator->validate($validRequest))
        ->not->toThrow(ValidationFailed::class)
        ->and(fn () => $validator->validate($invalidRequest))
        ->toThrow(ValidationFailed::class);

    $this->getJson($valid, $headers)->assertOk()->assertJsonPath('data', []);
    $response = $this->getJson($invalid.'&filter[name]=fixture', $headers)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonValidationErrors(['sort', 'page', 'per_page', 'filter'], 'error.details');
    assertStoreListContract($response);
});
