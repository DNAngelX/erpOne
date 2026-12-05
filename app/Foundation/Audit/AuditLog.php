<?php

namespace App\Foundation\Audit;

use App\Foundation\Tenancy\TenantContext;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use LogicException;

final class AuditLog
{
    public function __construct(private readonly TenantContext $context) {}

    public function record(int $actorId, string $action, string $subjectId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit records must be written within the use case transaction.');
        }

        DB::table('audit_log')->insert([
            'tenant_id' => $this->context->id(),
            'actor_id' => $actorId,
            'action' => $action,
            'subject_id' => $subjectId,
            'request_id' => Context::get('request_id'),
            'occurred_at' => now(),
        ]);
    }
}
