<?php

namespace App\Modules\SettingsBoards\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Identity\TenantAuthorization;
use App\Foundation\Settings\AccountingLocationIdentity;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsBoards\Domain\ObjectLink;
use App\Modules\SettingsBoards\Models\Board;
use App\Modules\SettingsBoards\Models\BoardColumn;
use App\Modules\SettingsBoards\Models\BoardTask;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class Boards
{
    public const READ = 'settings.boards.read';

    public const WRITE = 'settings.boards.write';

    public function __construct(
        private TenantContext $tenant,
        private TenantAuthorization $authorization,
        private AccountingLocationIdentity $locations,
        private AuditLog $audit,
    ) {}

    public function createBoard(int $actorId, string $name): string
    {
        return DB::transaction(function () use ($actorId, $name): string {
            $this->authorize($actorId, write: true);
            $board = Board::query()->create(['name' => $this->label($name), 'creator_id' => $actorId]);
            $this->audit->record($actorId, 'settings.boards.created', $board->id);

            return $board->id;
        });
    }

    /**
     * @return array{
     *     id: string, name: string, columns: list<array{id: string, name: string}>,
     *     tasks: list<array{id: string, column_id: string, title: string, object_type: ?string, object_id: ?string}>
     * }
     */
    public function read(int $actorId, string $boardId): array
    {
        return $this->withinBoard($actorId, $boardId, false, function (Board $board): array {
            return [
                'id' => $board->id,
                'name' => $board->name,
                'columns' => BoardColumn::query()->where('board_id', $board->id)
                    ->orderBy('id')->sharedLock()->get(['id', 'name'])->map->getAttributes()->all(),
                'tasks' => BoardTask::query()->where('board_id', $board->id)
                    ->orderBy('id')->sharedLock()->get(['id', 'column_id', 'title', 'object_type', 'object_id'])
                    ->map->getAttributes()->all(),
            ];
        });
    }

    public function setVisibility(int $actorId, string $boardId, int $memberId, bool $visible): void
    {
        $this->withinBoard($actorId, $boardId, true, function (Board $board) use ($actorId, $memberId, $visible): void {
            if ($board->creator_id !== $actorId) {
                throw new AuthorizationException('Only the board creator can manage visibility.');
            }
            if ($memberId === $actorId || ($visible && ! $this->authorization->permits($memberId, $this->tenant->id()))) {
                throw new InvalidArgumentException('Visibility can be granted to another active tenant member.');
            }

            $visibility = $this->visibility($board, $memberId);
            if ($visible === ($visibility->lockForUpdate()->first(['user_id']) !== null)) {
                return;
            }

            if ($visible) {
                $visibility->insert(['tenant_id' => $this->tenant->id(), 'board_id' => $board->id, 'user_id' => $memberId]);
            } else {
                $visibility->delete();
            }
            $this->audit->record($actorId, $visible ? 'settings.boards.visibility.granted' : 'settings.boards.visibility.revoked', $board->id);
        });
    }

    public function addColumn(int $actorId, string $boardId, string $name): string
    {
        return $this->withinBoard($actorId, $boardId, true, function (Board $board) use ($actorId, $name): string {
            $column = BoardColumn::query()->create(['board_id' => $board->id, 'name' => $this->label($name)]);
            $this->audit->record($actorId, 'settings.boards.column.created', $column->id);

            return $column->id;
        });
    }

    public function createTask(int $actorId, string $boardId, string $columnId, string $title, ?ObjectLink $link = null): string
    {
        return $this->withinBoard($actorId, $boardId, true, function (Board $board) use ($actorId, $columnId, $title, $link): string {
            $column = $this->column($board, $columnId);
            $task = BoardTask::query()->create([
                'board_id' => $board->id,
                'column_id' => $column->id,
                'title' => $this->label($title),
                ...$this->linkAttributes($link),
            ]);
            $this->audit->record($actorId, 'settings.boards.task.created', $task->id);

            return $task->id;
        });
    }

    public function moveTask(int $actorId, string $boardId, string $taskId, string $destinationColumnId): void
    {
        $this->withinBoard($actorId, $boardId, true, function (Board $board) use ($actorId, $taskId, $destinationColumnId): void {
            $task = $this->task($board, $taskId);
            $column = $this->column($board, $destinationColumnId);
            if ($task->column_id === $column->id) {
                return;
            }

            $task->update(['column_id' => $column->id]);
            $this->audit->record($actorId, 'settings.boards.task.moved', $task->id);
        });
    }

    public function setTaskLink(int $actorId, string $boardId, string $taskId, ?ObjectLink $link): void
    {
        $this->withinBoard($actorId, $boardId, true, function (Board $board) use ($actorId, $taskId, $link): void {
            $task = $this->task($board, $taskId);
            $task->fill($this->linkAttributes($link));
            if ($task->isDirty()) {
                $task->save();
                $this->audit->record($actorId, 'settings.boards.task.link.changed', $task->id);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Board): T  $operation
     * @return T
     */
    private function withinBoard(int $actorId, string $boardId, bool $write, Closure $operation): mixed
    {
        return DB::transaction(function () use ($actorId, $boardId, $write, $operation): mixed {
            $this->authorize($actorId, $write);
            $query = Board::query();
            $board = ($write ? $query->lockForUpdate() : $query->sharedLock())->findOrFail($boardId);
            if ($board->creator_id !== $actorId
                && $this->visibility($board, $actorId)->sharedLock()->first(['user_id']) === null) {
                throw (new ModelNotFoundException)->setModel(Board::class, [$boardId]);
            }

            return $operation($board);
        });
    }

    private function authorize(int $actorId, bool $write): void
    {
        $tenantId = $this->tenant->id();
        if (! $this->authorization->permits($actorId, $tenantId, self::READ)
            || ($write && ! $this->authorization->permits($actorId, $tenantId, self::WRITE))) {
            throw new AuthorizationException('The actor lacks the required board permission.');
        }
    }

    private function visibility(Board $board, int $memberId): Builder
    {
        return DB::table('settings_board_visibility')
            ->where('tenant_id', $this->tenant->id())
            ->where('board_id', $board->id)
            ->where('user_id', $memberId);
    }

    private function column(Board $board, string $id): BoardColumn
    {
        return BoardColumn::query()->where('board_id', $board->id)->lockForUpdate()->findOrFail($id);
    }

    private function task(Board $board, string $id): BoardTask
    {
        return BoardTask::query()->where('board_id', $board->id)->lockForUpdate()->findOrFail($id);
    }

    /** @return array{object_type: ?string, object_id: ?string} */
    private function linkAttributes(?ObjectLink $link): array
    {
        if ($link !== null && $this->locations->sourceHash($link->id) === null) {
            throw new InvalidArgumentException('The linked object is unavailable.');
        }

        return ['object_type' => $link?->type, 'object_id' => $link?->id];
    }

    private function label(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 255) {
            throw new InvalidArgumentException('A non-empty label of up to 255 characters is required.');
        }

        return $value;
    }
}
