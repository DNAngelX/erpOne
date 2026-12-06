<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsBoards\Application\Boards;
use App\Modules\SettingsBoards\Domain\ObjectLink;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

it('moves a linked task once and denies board access to an active member without visibility', function (): void {
    $owner = IdentityFixture::create([Boards::READ, Boards::WRITE]);
    $hidden = IdentityFixture::create([Boards::READ, Boards::WRITE], tenant: $owner->tenant);
    TenantSettingsFixture::import($owner, TenantSettingsFixture::rows());
    $location = DB::table('accounting_locations')->where('tenant_id', $owner->tenant->id)->where('source_id', 71)->value('id');

    app(TenantContext::class)->run($owner->tenant->id, function () use ($owner, $hidden, $location): void {
        $boards = app(Boards::class);
        $actor = $owner->user->id;
        $board = $boards->createBoard($actor, 'Incoming work');
        $source = $boards->addColumn($actor, $board, 'Open');
        $destination = $boards->addColumn($actor, $board, 'In progress');
        $task = $boards->createTask($actor, $board, $source, 'Review ledger', new ObjectLink('accounting_location', $location));
        $original = $boards->read($actor, $board)['tasks'][0];

        expect(fn () => $boards->read($hidden->user->id, $board))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $boards->moveTask($hidden->user->id, $board, $task, $destination))->toThrow(ModelNotFoundException::class)
            ->and($boards->read($actor, $board)['tasks'])->toBe([$original]);

        $boards->moveTask($actor, $board, $task, $destination);
        $boards->moveTask($actor, $board, $task, $destination);

        expect($boards->read($actor, $board)['tasks'])->toBe([[
            'id' => $task,
            'column_id' => $destination,
            'title' => 'Review ledger',
            'object_type' => 'accounting_location',
            'object_id' => $location,
        ]]);
        $audit = DB::table('audit_log')->where('tenant_id', $owner->tenant->id)
            ->where('subject_id', $task)->where('action', 'settings.boards.task.moved')->sole();
        expect((int) $audit->actor_id)->toBe($actor);
    });
});

it('requires separate live role grants and board visibility', function (): void {
    $owner = IdentityFixture::create([Boards::READ, Boards::WRITE]);
    $viewer = IdentityFixture::create([Boards::READ], tenant: $owner->tenant);
    $editor = IdentityFixture::create([Boards::READ, Boards::WRITE], tenant: $owner->tenant);
    $outsider = IdentityFixture::create([Boards::READ, Boards::WRITE]);

    app(TenantContext::class)->run($owner->tenant->id, function () use ($owner, $viewer, $editor, $outsider): void {
        $boards = app(Boards::class);
        $actor = $owner->user->id;
        $board = $boards->createBoard($actor, 'Shared board');
        $boards->setVisibility($actor, $board, $viewer->user->id, true);
        $boards->setVisibility($actor, $board, $editor->user->id, true);

        expect($boards->read($viewer->user->id, $board)['id'])->toBe($board)
            ->and(fn () => $boards->addColumn($viewer->user->id, $board, 'Blocked'))->toThrow(AuthorizationException::class)
            ->and(fn () => $boards->setVisibility($editor->user->id, $board, $viewer->user->id, false))->toThrow(AuthorizationException::class)
            ->and(fn () => $boards->setVisibility($actor, $board, $outsider->user->id, true))->toThrow(InvalidArgumentException::class);
        $boards->addColumn($editor->user->id, $board, 'Allowed');
        $boards->setVisibility($actor, $board, $editor->user->id, false);
        expect(fn () => $boards->read($editor->user->id, $board))->toThrow(ModelNotFoundException::class);

        DB::table('memberships')->where('tenant_id', $owner->tenant->id)->where('user_id', $viewer->user->id)
            ->update(['role_id' => null]);
        expect(fn () => $boards->read($viewer->user->id, $board))->toThrow(AuthorizationException::class)
            ->and(fn () => $boards->read($outsider->user->id, $board))->toThrow(AuthorizationException::class);
    });
});

it('rejects foreign columns, tasks and object links without mutating state', function (): void {
    $owner = IdentityFixture::create([Boards::READ, Boards::WRITE]);
    $other = IdentityFixture::create([Boards::READ, Boards::WRITE], $owner->user);
    TenantSettingsFixture::import($owner, TenantSettingsFixture::rows());
    TenantSettingsFixture::import($other, TenantSettingsFixture::rows());
    $localId = DB::table('accounting_locations')->where('tenant_id', $owner->tenant->id)->where('source_id', 71)->value('id');
    $foreignId = DB::table('accounting_locations')->where('tenant_id', $other->tenant->id)->where('source_id', 71)->value('id');

    $boards = app(Boards::class);
    $actor = $owner->user->id;
    $context = app(TenantContext::class);
    [$foreignBoard, $foreignColumn] = $context->run($other->tenant->id, function () use ($boards, $actor): array {
        $board = $boards->createBoard($actor, 'Foreign tenant');

        return [$board, $boards->addColumn($actor, $board, 'Foreign column')];
    });

    $context->run($owner->tenant->id, function () use ($boards, $actor, $foreignBoard, $foreignColumn, $localId, $foreignId): void {
        $board = $boards->createBoard($actor, 'Main board');
        $column = $boards->addColumn($actor, $board, 'Main column');
        $otherBoard = $boards->createBoard($actor, 'Other board');
        $otherColumn = $boards->addColumn($actor, $otherBoard, 'Other column');
        $otherTask = $boards->createTask($actor, $otherBoard, $otherColumn, 'Other task');
        $task = $boards->createTask($actor, $board, $column, 'Review');
        $boards->setTaskLink($actor, $board, $task, new ObjectLink('accounting_location', $localId));

        $before = $boards->read($actor, $board);
        $auditCount = DB::table('audit_log')->count();
        $foreign = new ObjectLink('accounting_location', $foreignId);
        $missing = new ObjectLink('accounting_location', '00000000000000000000000000');
        expect(fn () => $boards->read($actor, $foreignBoard))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $boards->moveTask($actor, $board, $task, $foreignColumn))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $boards->moveTask($actor, $board, $task, $otherColumn))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $boards->moveTask($actor, $board, $otherTask, $column))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $boards->createTask($actor, $board, $column, 'Invalid', $foreign))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $boards->setTaskLink($actor, $board, $task, $missing))->toThrow(InvalidArgumentException::class)
            ->and($boards->read($actor, $board))->toBe($before)
            ->and(DB::table('audit_log')->count())->toBe($auditCount);

        foreach ([$foreignColumn, $otherColumn] as $invalidColumn) {
            expect(fn () => DB::transaction(fn () => DB::table('settings_board_tasks')
                ->where('id', $task)->update(['column_id' => $invalidColumn])))->toThrow(QueryException::class);
        }

        $boards->setTaskLink($actor, $board, $task, null);
        expect($boards->read($actor, $board)['tasks'][0])->toMatchArray(['object_type' => null, 'object_id' => null]);
    });
});

it('rolls back the column update when the move audit fails', function (): void {
    $owner = IdentityFixture::create([Boards::READ, Boards::WRITE]);

    app(TenantContext::class)->run($owner->tenant->id, function () use ($owner): void {
        $boards = app(Boards::class);
        $actor = $owner->user->id;
        $board = $boards->createBoard($actor, 'Atomic board');
        $source = $boards->addColumn($actor, $board, 'Open');
        $destination = $boards->addColumn($actor, $board, 'Done');
        $task = $boards->createTask($actor, $board, $source, 'Review');
        $auditCount = DB::table('audit_log')->count();

        $failNextMoveAudit = true;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failNextMoveAudit): void {
            if ($failNextMoveAudit && in_array('settings.boards.task.moved', $bindings, true)) {
                $failNextMoveAudit = false;
                throw new RuntimeException('Synthetic audit failure.');
            }
        });

        expect(fn () => $boards->moveTask($actor, $board, $task, $destination))
            ->toThrow(RuntimeException::class, 'Synthetic audit failure.')
            ->and($boards->read($actor, $board)['tasks'][0]['column_id'])->toBe($source)
            ->and(DB::table('audit_log')->count())->toBe($auditCount);
        $boards->moveTask($actor, $board, $task, $destination);
        expect($boards->read($actor, $board)['tasks'][0]['column_id'])->toBe($destination);
    });
});
