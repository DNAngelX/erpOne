<?php

namespace App\Modules\Identity\Domain;

final class RolePermission
{
    /** @param list<string|null> $matchingGrants Database matches for the requested permission, including unresolved assignments. */
    public static function allows(array $matchingGrants): bool
    {
        return count($matchingGrants) === 1 && $matchingGrants[0] !== null;
    }
}
