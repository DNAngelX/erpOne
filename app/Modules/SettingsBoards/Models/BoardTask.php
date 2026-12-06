<?php

namespace App\Modules\SettingsBoards\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class BoardTask extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'settings_board_tasks';

    protected $fillable = ['board_id', 'column_id', 'title', 'object_type', 'object_id'];
}
