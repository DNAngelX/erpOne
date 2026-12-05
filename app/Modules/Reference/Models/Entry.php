<?php

namespace App\Modules\Reference\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use App\Modules\Reference\Domain\EntryStatus;
use Database\Factories\EntryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class Entry extends Model
{
    /** @use HasFactory<EntryFactory> */
    use BelongsToTenant, HasFactory, HasUlids;

    protected $table = 'reference_entries';

    protected $fillable = ['name', 'status'];

    protected function casts(): array
    {
        return ['status' => EntryStatus::class, 'processed_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): EntryFactory
    {
        return EntryFactory::new();
    }
}
