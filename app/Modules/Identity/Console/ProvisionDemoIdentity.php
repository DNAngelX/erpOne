<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Models\Tenant;
use App\Modules\Identity\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProvisionDemoIdentity extends Command
{
    protected $signature = 'foundation:demo';

    protected $description = 'Create synthetic local demo credentials';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Demo identities are only available in a local environment.');

            return self::FAILURE;
        }

        $credentials = DB::transaction(function (): array {
            $tenant = Tenant::query()->create(['name' => 'Synthetic tenant']);
            $role = strtolower((string) Str::ulid());
            $password = Str::random(32);
            $email = 'demo-'.$tenant->getKey().'@example.test';
            $user = User::query()->create(['name' => 'Synthetic user', 'email' => $email, 'password' => $password]);

            DB::table('roles')->insert(['id' => $role, 'tenant_id' => $tenant->getKey(), 'name' => 'reference-editor']);
            DB::table('role_permissions')->insert([
                ['role_id' => $role, 'permission' => 'entries.read'],
                ['role_id' => $role, 'permission' => 'entries.write'],
            ]);
            DB::table('memberships')->insert(['tenant_id' => $tenant->getKey(), 'user_id' => $user->getKey(), 'role_id' => $role]);

            return ['email' => $email, 'tenant_id' => $tenant->getKey(), 'password' => $password];
        });

        $this->line(json_encode($credentials, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
