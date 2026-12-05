<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\IdentityFixture;
use Tests\TestCase;

final class IdentityLifecycleMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_upgrade_preserves_assignments_and_the_tenant_key_and_rollback_protects_roleless_members(): void
    {
        $member = IdentityFixture::create(['identity.me.read']);
        $other = IdentityFixture::create();
        $key = ['tenant_id' => $member->tenant->id, 'user_id' => $member->user->id];
        $membership = DB::table('memberships')->where($key);
        $migration = require app_path('Modules/Identity/Database/Migrations/2026_01_01_000009_allow_role_withdrawal.php');
        $migration->down();
        $this->assertThrows(fn () => $membership->update(['role_id' => null]), QueryException::class);
        $migration->up();

        $this->assertDatabaseHas('memberships', [...$key, 'role_id' => $member->roleId]);
        $this->assertThrows(fn () => $membership->update(['role_id' => $other->roleId]), QueryException::class);
        $membership->update(['role_id' => null]);
        try {
            $this->assertThrows(fn () => $migration->down(), LogicException::class);
            $this->assertDatabaseHas('memberships', [...$key, 'role_id' => null]);
        } finally {
            $membership->update(['role_id' => $member->roleId]);
        }
    }
}
