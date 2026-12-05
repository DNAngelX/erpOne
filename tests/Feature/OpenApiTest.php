<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;

it('keeps the mounted API routes and OpenAPI operations in exact agreement', function (): void {
    $contract = json_decode(file_get_contents(base_path('openapi/v1.json')), true, flags: JSON_THROW_ON_ERROR);
    $declared = [];
    foreach ($contract['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $declared[] = strtoupper($method).' '.$path;
        }
    }

    $actual = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $actual[] = $method.' /'.$route->uri();
        }
    }
    sort($actual);
    sort($declared);

    expect($actual)->toBe($declared)->not->toBeEmpty();
});

it('validates routed responses for each OpenAPI operation and representative API errors', function (): void {
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validate = function (string $path, string $method, TestResponse $res) use ($validator): void {
        $validator->validate(new OperationAddress($path, $method), new Response($res->status(), $res->headers->all(), $res->getContent()));
        $res->assertHeader('X-Request-ID');
    };
    $identity = IdentityFixture::create();

    $validate('/api/v1/health', 'get', $this->getJson('/api/v1/health'));
    $validate('/api/v1/tokens', 'post', $this->postJson('/api/v1/tokens', ['email' => 'incomplete@example.test']));
    $login = $this->postJson('/api/v1/tokens', ['email' => $identity->user->email, 'password' => 'password', 'tenant_id' => $identity->tenant->id]);
    $validate('/api/v1/tokens', 'post', $login);
    $token = $login->json('data.token');

    $validate('/api/v1/entries', 'get', $this->getJson('/api/v1/entries'));
    auth()->forgetGuards();
    $created = $this->postJson('/api/v1/entries', ['name' => 'Contract fixture'], $identity->headers($token));
    $validate('/api/v1/entries', 'post', $created);
    $validate('/api/v1/entries/{entry}', 'get', $this->getJson('/api/v1/entries/'.$created->json('data.id'), $identity->headers($token)));
    $validate('/api/v1/entries', 'get', $this->getJson('/api/v1/entries', $identity->headers($token)));
    $validate('/api/v1/tokens/current', 'delete', $this->deleteJson('/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$token]));
});

it('validates a valid and invalid request against the public schema', function (): void {
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $identity = IdentityFixture::create();
    $headers = ['Content-Type' => 'application/json', ...$identity->headers()];
    $url = 'http://localhost:8080/api/v1/entries';

    expect(fn () => $validator->validate(new ServerRequest('POST', $url, $headers, '{"name":"Fixture"}')))->not->toThrow(Exception::class);
    expect(fn () => $validator->validate(new ServerRequest('POST', $url, $headers, '{"name":"Fixture","tenant_id":"override"}')))
        ->toThrow(ValidationFailed::class);
});
