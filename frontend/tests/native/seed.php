<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\GeoSettingsFixture;
use Tests\Support\IdentityFixture;
use Tests\Support\UnitSettingsFixture;

$backend = realpath($argv[1] ?? '');
$database = realpath((string) getenv('DB_DATABASE'));
if (! $backend || ! $database || ! str_ends_with($database, '/frontend-native-smoke.sqlite')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite') {
    throw new RuntimeException('Use an isolated migrated SQLite database named frontend-native-smoke.sqlite.');
}

require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'sqlite'
    || DB::connection()->getDatabaseName() !== $database || DB::table('users')->exists()) {
    throw new RuntimeException('The effective smoke database must be isolated and empty.');
}

$reader = IdentityFixture::create(['identity.me.read', 'settings.units.read', 'identity.roles.read', 'settings.geo.read']);
$restricted = IdentityFixture::create(['identity.me.read'], user: $reader->user);
UnitSettingsFixture::import($reader, [
    'plenty_unit' => [UnitSettingsFixture::unit(7)],
    'plenty_unit_lang' => [[7, 'de', 'Testeinheit']],
    'plenty_unit_combination' => [],
]);
GeoSettingsFixture::import($reader);
DB::table('roles')->where('id', $reader->roleId)->update(['name' => 'Smoke-Test Rolle']);

echo json_encode([
    'email' => $reader->user->email,
    'password' => 'password',
    'tenant' => $reader->tenant->id,
    'restrictedTenant' => $restricted->tenant->id,
], JSON_THROW_ON_ERROR);
