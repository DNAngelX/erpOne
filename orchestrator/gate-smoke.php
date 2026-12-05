<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

function check(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Foundation runtime smoke invariant failed.');
    }
}

function callApi(string $method, string $path, int $status, ?array $payload = null, array $headers = []): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'timeout' => 4, 'ignore_errors' => true,
        'header' => implode("\r\n", ['Accept: application/json', 'Content-Type: application/json', ...$headers]),
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
    ]]);
    $body = @file_get_contents('http://127.0.0.1:8080/api/v1'.$path, false, $ctx);
    $line = $http_response_header[0] ?? '';
    check(is_string($body) && preg_match('~^HTTP/\S+ '.$status.'\b~', $line) === 1);

    return $body === '' ? [] : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

require '/workspace/vendor/autoload.php';
$app = require '/workspace/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
check(app()->environment('local') && config('database.connections.mariadb.host') === 'database-test'
    && config('database.connections.mariadb.database') === 'erp_test');

callApi('GET', '/health', 200);
check($kernel->call('foundation:demo') === 0);
$credentials = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
$token = callApi('POST', '/tokens', 201, $credentials)['data']['token'];
$headers = ['Authorization: Bearer '.$token, 'X-Tenant-ID: '.$credentials['tenant_id']];
$entry = callApi('POST', '/entries', 201, ['name' => 'Synthetic isolation gate'], $headers);
$id = $entry['data']['id'];
check($kernel->call('foundation:relay-outbox') === 0);

$deadline = microtime(true) + 18;
do {
    $processed = callApi('GET', '/entries/'.$id, 200, headers: $headers)['data']['processed_at'] ?? null;
    if ($processed !== null) {
        break;
    }
    usleep(250000);
} while (microtime(true) < $deadline);
check($processed !== null);
callApi('GET', '/entries/'.$id, 403, headers: [$headers[0], 'X-Tenant-ID: 01arz3ndektsv4rrffq69g5fav']);
callApi('DELETE', '/tokens/current', 204, headers: [$headers[0]]);
callApi('GET', '/entries/'.$id, 401, headers: $headers);
