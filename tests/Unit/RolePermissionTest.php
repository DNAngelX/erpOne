<?php

use App\Modules\Identity\Domain\RolePermission;

it('requires exactly one explicit grant for the requested action', function (array $candidates, bool $allowed): void {
    expect(RolePermission::allows($candidates))->toBe($allowed);
})->with([
    'one explicit grant' => [['identity.roles.read'], true],
    'no assignment' => [[], false],
    'unknown role or missing grant' => [[null], false],
    'one grant matched by the database collation' => [['ENTRIES.READ'], true],
    'one grant among unresolved assignments' => [['identity.roles.read', null], false],
    'two matching rules' => [['identity.roles.read', 'identity.roles.read'], false],
]);
