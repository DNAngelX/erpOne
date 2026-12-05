<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\RevokeMembershipRole;
use App\Modules\Identity\Application\TenantAccess;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IdentityFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('withdraws only the named assignment and audits it once across retries and reassignment', function (): void {
    $member = IdentityFixture::create(['identity.me.read']);
    $actor = IdentityFixture::create(['identity.roles.revoke'], tenant: $member->tenant);
    $peer = User::factory()->create();
    $membership = ['tenant_id' => $member->tenant->id, 'user_id' => $member->user->id];
    DB::table('memberships')->insert(['tenant_id' => $member->tenant->id, 'user_id' => $peer->id, 'role_id' => $member->roleId]);
    $requestId = (string) Str::uuid();
    Context::add('request_id', $requestId);
    $withdraw = fn () => app(TenantContext::class)->run($member->tenant->id, fn () => app(RevokeMembershipRole::class)
        ->execute($actor->user->id, $member->user->id, $member->roleId));

    expect($withdraw())->toBeTrue();
    expect(TenantAccess::allows($member->user->id, $member->tenant->id))->toBeTrue();
    expect(TenantAccess::allows($member->user->id, $member->tenant->id, 'identity.me.read'))->toBeFalse();
    expect(TenantAccess::allows($peer->id, $member->tenant->id, 'identity.me.read'))->toBeTrue();
    expect($withdraw())->toBeFalse();
    $replacement = IdentityFixture::create([], tenant: $member->tenant);
    DB::table('memberships')->where($membership)->update(['role_id' => $replacement->roleId]);
    expect($withdraw())->toBeFalse();

    $this->assertDatabaseHas('memberships', [...$membership, 'role_id' => $replacement->roleId]);
    $this->assertDatabaseCount('audit_log', 1);
    $this->assertDatabaseHas('audit_log', [
        'tenant_id' => $member->tenant->id, 'actor_id' => $actor->user->id, 'action' => 'identity.role.revoked',
        'subject_id' => $member->user->id.':'.$member->roleId, 'request_id' => $requestId,
    ]);
});

it('requires withdrawal permission in the target tenant even when the actor holds it elsewhere', function (): void {
    $member = IdentityFixture::create(['identity.me.read']);
    $actor = IdentityFixture::create(['identity.roles.revoke']);
    IdentityFixture::create([], $actor->user, $member->tenant);

    try {
        app(TenantContext::class)->run($member->tenant->id, fn () => app(RevokeMembershipRole::class)
            ->execute($actor->user->id, $member->user->id, $member->roleId));
        $this->fail('A foreign tenant grant must not authorize withdrawal.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }

    $this->assertDatabaseHas('memberships', ['tenant_id' => $member->tenant->id, 'user_id' => $member->user->id, 'role_id' => $member->roleId]);
    $this->assertDatabaseCount('audit_log', 0);
});
