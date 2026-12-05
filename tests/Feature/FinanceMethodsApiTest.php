<?php

use App\Foundation\Finance\PaymentMethodIdentity;
use App\Foundation\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Tests\Support\IdentityFixture;
use Tests\Support\PaymentMethodsFixture as Payments;

beforeEach(function (): void {
    Payments::configureEncryptionKey();
});

function assertPaymentMethodsContract(TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getResponseValidator();
    $validator->validate(
        new OperationAddress('/api/v1/payment-methods', 'get'),
        new Response($response->status(), $response->headers->all(), $response->getContent()),
    );
    $response->assertHeader('X-Request-ID', $response->json('request_id'));
}

it('lists only authorized catalog entries and breaks ties across page boundaries by target ID', function (): void {
    $identity = IdentityFixture::create(['finance.methods.read']);
    $other = IdentityFixture::create(['finance.methods.read'], $identity->user);
    $duplicate = Payments::method('PM-07');
    Payments::import($identity, Payments::subset());
    Payments::import($identity, ['plenty_pay_method' => [Payments::method('AA'), $duplicate]], installation: 'finance-b');
    Payments::import($other, ['plenty_pay_method' => [$duplicate, Payments::method('FOREIGN')]]);

    $resolve = fn (IdentityFixture $owner, string $source, string $id): ?string => app(TenantContext::class)
        ->run($owner->tenant->id, fn () => app(PaymentMethodIdentity::class)->resolve($source, $id));
    $ties = [$resolve($identity, 'finance-a', 'PM-07'), $resolve($identity, 'finance-b', 'PM-07')];
    sort($ties, SORT_STRING);
    expect($ties[0])->not->toBeNull()->not->toBe($ties[1])
        ->and($resolve($other, 'finance-a', 'PM-07'))->not->toBeIn($ties)
        ->and($resolve($identity, 'finance-a', 'FOREIGN'))->toBeNull();

    $items = [
        ['id' => $resolve($identity, 'finance-b', 'AA'), 'historical_id' => 'AA'],
        ['id' => $ties[0], 'historical_id' => 'PM-07'],
        ['id' => $ties[1], 'historical_id' => 'PM-07'],
    ];
    $path = '/api/v1/payment-methods';
    $headers = [...$identity->headers(), 'X-Request-ID' => '440458ff-ec45-4fd8-815a-730267aa5ecc'];
    $all = $this->getJson($path, $headers)->assertOk()
        ->assertJsonPath('data', $items)->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1]);
    assertPaymentMethodsContract($all);
    expect($all->json('request_id'))->not->toBe($headers['X-Request-ID']);
    foreach ($items as $index => $item) {
        $page = $index + 1;
        assertPaymentMethodsContract($this->getJson($path.'?per_page=1&page='.$page, $headers)->assertOk()
            ->assertJsonPath('data', [$item])->assertJsonPath('meta', ['page' => $page, 'per_page' => 1, 'total' => 3, 'last_page' => 3]));
    }
    assertPaymentMethodsContract($this->getJson($path.'?per_page=100&page=10000', $headers)->assertOk()->assertJsonPath('data', []));
});

it('checks the payment list request schema, action permission, token binding and live membership', function (): void {
    $identity = IdentityFixture::create(['finance.methods.read']);
    $other = IdentityFixture::create([], $identity->user);
    $path = '/api/v1/payment-methods';
    assertPaymentMethodsContract($this->getJson($path)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated'));
    auth()->forgetGuards();
    assertPaymentMethodsContract($this->getJson($path, $other->headers())->assertForbidden()->assertJsonPath('error.code', 'forbidden'));
    auth()->forgetGuards();
    $headers = $identity->headers();
    assertPaymentMethodsContract($this->getJson($path, [...$headers, 'X-Tenant-ID' => $other->tenant->id])->assertForbidden());
    assertPaymentMethodsContract($this->getJson($path.'?page=10001&per_page=0&sort=id&filter[id]=AA&extra=1', $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonValidationErrors(['page', 'per_page', 'sort', 'filter', 'extra'], 'error.details'));
    assertPaymentMethodsContract($this->getJson($path.'?per_page=101&page[]=1', $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page'], 'error.details'));

    $validator = (new ValidatorBuilder)->fromJsonFile(base_path('openapi/v1.json'))->getServerRequestValidator();
    $request = fn (array $query): ServerRequest => (new ServerRequest('GET', 'http://localhost'.$path.'?'.http_build_query($query), $headers))->withQueryParams($query);
    $validator->validate($request(['page' => 10000, 'per_page' => 100]));
    expect(fn () => $validator->validate($request(['page' => 0, 'per_page' => 101])))->toThrow(ValidationFailed::class);

    DB::table('memberships')->where('tenant_id', $identity->tenant->id)->where('user_id', $identity->user->id)->delete();
    assertPaymentMethodsContract($this->getJson($path, $headers)->assertForbidden());
});

it('returns the documented payment list errors on read failure and throttling', function (): void {
    $headers = IdentityFixture::create(['finance.methods.read'])->headers();
    RateLimiter::for('foundation-api', fn () => Limit::perMinute(1)->by('fixture-payment-limit'));
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'payment_method_records')) {
            throw new RuntimeException('Synthetic catalog read failure');
        }
    });
    $path = '/api/v1/payment-methods';
    assertPaymentMethodsContract($this->getJson($path, $headers)->assertInternalServerError()->assertJsonPath('error.code', 'server_error'));
    assertPaymentMethodsContract($this->getJson($path, $headers)->assertTooManyRequests()->assertJsonPath('error.code', 'rate_limited'));
});
