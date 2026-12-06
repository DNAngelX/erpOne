<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;
use Tests\Support\PimAttributesFixture as Attributes;

function assertAttributesContract(TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/attributes', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('lists mapped definitions and translations only from the token tenant with stable sort in both directions', function (): void {
    $identity = IdentityFixture::create(['pim.attributes.read']);
    $other = IdentityFixture::create(['pim.attributes.read'], $identity->user);
    Attributes::import($identity, [
        'plenty_attribute2' => [Attributes::definition(71), Attributes::definition(72), Attributes::definition(73, -1)],
        'plenty_attribute2_lang' => [[71, 'en', 'Fixture name'], [71, 'de', 'Testname']],
    ]);
    Attributes::import($other, [
        'plenty_attribute2' => [Attributes::definition(71, -9)],
        'plenty_attribute2_lang' => [[71, 'en', 'Other tenant'], [72, 'en', 'Other tenant orphan']],
    ], snapshot: 'attributes-other');

    $path = '/api/v1/attributes';
    $headers = $identity->headers();
    $clientRequestId = 'c0d0435e-dde0-4512-849b-a650298db8e4';
    $expected = DB::table('attribute_definitions')->where('tenant_id', $identity->tenant->id)->orderBy('position')->orderBy('id')->get();
    $all = $this->getJson($path, [...$headers, 'X-Request-ID' => $clientRequestId])->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1]);
    assertAttributesContract($all);
    expect($all->json('request_id'))->not->toBe($clientRequestId);
    expect($all->json('data'))->toBe($expected->map(fn (object $attribute): array => [
        'id' => $attribute->id,
        'backend_name' => 'Fixture '.$attribute->source_id,
        'position' => $attribute->source_id === '73' ? -1 : 3,
        'amazon_attribute' => '  option a  ',
        'fruugo_attribute' => '007',
        'la_redoute_attribute' => '',
        'type_of_selection_in_online_store' => ' custom selection ',
        'names' => $attribute->source_id === '71' ? [['language' => 'de', 'name' => 'Testname'], ['language' => 'en', 'name' => 'Fixture name']] : [],
    ])->all());

    $expectedIds = $expected->pluck('id')->all();
    foreach (['position' => $expectedIds, '-position' => array_reverse($expectedIds)] as $sort => $ids) {
        foreach ($ids as $index => $id) {
            $page = $index + 1;
            assertAttributesContract($this->getJson($path."?sort=$sort&per_page=1&page=$page", $headers)->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('meta', ['page' => $page, 'per_page' => 1, 'total' => 3, 'last_page' => 3]));
        }
    }
    assertAttributesContract($this->getJson($path.'?per_page=1&page=4', $headers)->assertOk()->assertJsonPath('data', []));
});

it('enforces live membership, token scope, action permission and the published request schema', function (): void {
    $identity = IdentityFixture::create(['pim.attributes.read']);
    $other = IdentityFixture::create([], $identity->user);
    $path = '/api/v1/attributes';

    assertAttributesContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();
    assertAttributesContract($this->getJson($path, $other->headers())->assertForbidden()->assertJsonPath('error.code', 'forbidden'));

    auth()->forgetGuards();
    $headers = $identity->headers();
    assertAttributesContract($this->getJson($path, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    assertAttributesContract($this->getJson($path.'?page=10001&per_page=0&sort=backend_name&filter[position]=3', $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page', 'sort', 'filter'], 'error.details'));
    assertAttributesContract($this->getJson($path.'?sort[]=position', $headers)->assertUnprocessable()
        ->assertJsonValidationErrors(['sort'], 'error.details'));

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $request = fn (array $query): ServerRequest => (new ServerRequest('GET', 'http://localhost'.$path.'?'.http_build_query($query), $headers))
        ->withQueryParams($query);
    $validator->validate($request(['page' => 10000, 'per_page' => 100, 'sort' => '-position']));
    expect(fn () => $validator->validate($request(['page' => 10001, 'per_page' => 0])))->toThrow(ValidationFailed::class)
        ->and(fn () => $validator->validate($request(['sort' => 'backend_name'])))->toThrow(ValidationFailed::class);

    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->where('user_id', $identity->user->id)->delete();
    assertAttributesContract($this->getJson($path, $headers)->assertForbidden());
});
