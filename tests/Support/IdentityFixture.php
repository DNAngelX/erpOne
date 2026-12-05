<?php

namespace Tests\Support;

use App\Modules\Identity\Models\Tenant;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class IdentityFixture
{
    public function __construct(public User $user, public Tenant $tenant, public string $roleId) {}

    /** @param list<string> $permissions */
    public static function create(array $permissions = ['entries.read', 'entries.write'], ?User $user = null, ?Tenant $tenant = null): self
    {
        $user ??= User::factory()->create();
        $tenant ??= Tenant::factory()->create();
        $roleId = strtolower((string) Str::ulid());
        DB::table('roles')->insert(['id' => $roleId, 'tenant_id' => $tenant->id, 'name' => 'fixture-role-'.$roleId]);
        DB::table('memberships')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'role_id' => $roleId]);

        foreach ($permissions as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission' => $permission]);
        }

        return new self($user, $tenant, $roleId);
    }

    public function token(): string
    {
        return $this->user->createToken('test', ['tenant:'.$this->tenant->id], now()->addHour())->plainTextToken;
    }

    public function headers(?string $token = null): array
    {
        return ['Authorization' => 'Bearer '.($token ?? $this->token()), 'X-Tenant-ID' => $this->tenant->id];
    }
}
