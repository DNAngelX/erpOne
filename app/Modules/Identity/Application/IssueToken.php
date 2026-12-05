<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class IssueToken
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLog $audit) {}

    public function execute(string $email, string $password, string $tenantId): array
    {
        $user = User::query()->where('email', $email)->first();
        $hash = $user?->password ?? '$2y$12$4VF7efxlVyCEpiTNnIFMl.WZavnnkRMUFp4GTJGUYDK4eK0ky7y1e';

        if (! Hash::check($password, $hash) || $user === null) {
            throw new AuthenticationException;
        }

        abort_unless(TenantAccess::allows($user->getKey(), $tenantId), 403);

        $expires = now()->addMinutes(config('sanctum.expiration'));
        $token = $this->context->run($tenantId, fn () => DB::transaction(function () use ($user, $tenantId, $expires) {
            $token = $user->createToken('foundation-session', ['tenant:'.$tenantId], $expires);
            $this->audit->record($user->getKey(), 'identity.token.issued', (string) $token->accessToken->getKey());

            return $token;
        }));

        return ['token' => $token->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expires->toISOString()];
    }
}
