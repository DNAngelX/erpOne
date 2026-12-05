<?php

namespace Database\Factories;

use App\Modules\Reference\Domain\EntryStatus;
use App\Modules\Reference\Models\Entry;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Entry> */
final class EntryFactory extends Factory
{
    protected $model = Entry::class;

    public function definition(): array
    {
        return ['name' => fake()->words(3, true), 'status' => EntryStatus::Open];
    }
}
