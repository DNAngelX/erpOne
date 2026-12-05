<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\RevokeMembershipRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;

function assertRolesContract(TestResponse $response): void
{
    (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator()->validate(
        new OperationAddress('/api/v1/roles', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('lists only provisioned tenant roles with bounded stable pages in both directions', function (): void {
    $reader = IdentityFixture::create(['identity.roles.read']);
    $other = IdentityFixture::create(['identity.roles.read'], $reader->user);
    DB::table('roles')->where('id', $other->roleId)->update(['name' => 'Alpha']);
    DB::table('roles')->where('id', $reader->roleId)->update(['name' => 'Beta']);
    $alpha = ['id' => strtolower((string) Str::ulid()), 'name' => 'Alpha'];
    $beta = ['id' => $reader->roleId, 'name' => 'Beta'];
    DB::table('roles')->insert([...$alpha, 'tenant_id' => $reader->tenant->id]);
    $path = '/api/v1/roles';
    $headers = [...$reader->headers(), 'X-Request-ID' => 'fixture-client-id'];

    $default = $this->getJson($path, $headers)->assertOk()
        ->assertJsonPath('data', [$alpha, $beta])
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1]);
    expect($default->json('request_id'))->not->toBe($headers['X-Request-ID']);
    assertRolesContract($default);
    foreach (['name' => [$alpha, $beta], '-name' => [$beta, $alpha]] as $sort => $roles) {
        foreach ($roles as $index => $role) {
            $page = $index + 1;
            assertRolesContract($this->getJson($path.'?'.http_build_query(['sort' => $sort, 'page' => $page, 'per_page' => 1]), $headers)
                ->assertOk()->assertJsonPath('data', [$role])
                ->assertJsonPath('meta', ['page' => $page, 'per_page' => 1, 'total' => 2, 'last_page' => 2]));
        }
    }
    assertRolesContract($this->getJson($path.'?page=10000&per_page=100', $headers)->assertOk()->assertJsonPath('data', []));
});

it('validates role list queries against the native contract', function (): void {
    $reader = IdentityFixture::create(['identity.roles.read']);
    $headers = $reader->headers();
    $path = '/api/v1/roles';
    $request = fn (array $query): ServerRequest => (new ServerRequest('GET', 'http://localhost'.$path.'?'.http_build_query($query), $headers))
        ->withQueryParams($query);
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $validator->validate($request(['page' => 10000, 'per_page' => 100, 'sort' => '-name']));
    expect(fn () => $validator->validate($request(['sort' => 'role_id'])))->toThrow(ValidationFailed::class);

    $invalidQueries = [
        ['page' => 0, 'per_page' => 101],
        ['page' => 10001, 'per_page' => 0],
        ['sort' => 'role_id'],
        ['sort' => ['name']],
        ['sort' => ''],
        ['filter' => ['name' => 'Alpha']],
        ['tenant_id' => 'override'],
    ];
    foreach ($invalidQueries as $query) {
        assertRolesContract($this->getJson($path.'?'.http_build_query($query), $headers)->assertUnprocessable()
            ->assertJsonValidationErrors(array_keys($query), 'error.details'));
    }
});

it('checks current membership and the explicit tenant role on every catalog request', function (): void {
    $reader = IdentityFixture::create(['identity.roles.read']);
    $other = IdentityFixture::create([], $reader->user);
    $actor = IdentityFixture::create(['identity.roles.revoke'], tenant: $reader->tenant);
    $headers = $reader->headers();
    $path = '/api/v1/roles';
    assertRolesContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();
    assertRolesContract($this->getJson($path, $other->headers())->assertForbidden()->assertJsonPath('error.code', 'forbidden'));
    auth()->forgetGuards();
    assertRolesContract($this->getJson($path, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    assertRolesContract($this->getJson($path, $headers)->assertOk());

    DB::table('tenants')->where('id', $reader->tenant->id)->update(['active' => false]);
    assertRolesContract($this->getJson($path, $headers)->assertForbidden());
    DB::table('tenants')->where('id', $reader->tenant->id)->update(['active' => true]);
    app(TenantContext::class)->run($reader->tenant->id, fn () => app(RevokeMembershipRole::class)
        ->execute($actor->user->id, $reader->user->id, $reader->roleId));
    auth()->forgetGuards();
    assertRolesContract($this->getJson($path, $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden'));
});

it('honors a MariaDB permission match until the assigned role is withdrawn', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Requires the MariaDB permission collation.');
    }

    $reader = IdentityFixture::create(['ENTRIES.READ']);
    $actor = IdentityFixture::create(['identity.roles.revoke'], tenant: $reader->tenant);
    $headers = $reader->headers();
    expect(DB::table('permissions')->where('name', 'entries.read')->value('name'))->toBe('entries.read');
    expect(DB::table('role_permissions')->where('role_id', $reader->roleId)->sole()->permission)->toBe('ENTRIES.READ');

    $this->getJson('/api/v1/entries', $headers)->assertOk();
    $this->getJson('/api/v1/roles', $headers)->assertForbidden();

    app(TenantContext::class)->run($reader->tenant->id, fn () => app(RevokeMembershipRole::class)
        ->execute($actor->user->id, $reader->user->id, $reader->roleId));
    auth()->forgetGuards();
    $this->getJson('/api/v1/entries', $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
});
