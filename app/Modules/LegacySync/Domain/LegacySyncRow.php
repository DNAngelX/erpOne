<?php

namespace App\Modules\LegacySync\Domain;

use InvalidArgumentException;

final readonly class LegacySyncRow
{
    /** @var array<string, list<string>> */
    public array $subjects;

    /**
     * @param  array<mixed>  $positions
     * @param  array<string, list<string>>  $subjects  Complete confirmed source keys by subject kind from trusted intake evidence.
     */
    public function __construct(public array $positions, array $subjects)
    {
        foreach ($subjects as $kind => $keys) {
            if (! is_string($kind) || LegacySyncSubjectKind::tryFrom($kind) === null || ! is_array($keys) || ! array_is_list($keys) || $keys === []) {
                throw new InvalidArgumentException('Each source subject kind requires a nonempty list of source keys.');
            }
            foreach ($keys as $key) {
                if (! is_string($key) || trim($key) === '') {
                    throw new InvalidArgumentException('Source subject keys must be nonblank strings.');
                }
            }
            $keys = array_values(array_unique($keys, SORT_STRING));
            sort($keys, SORT_STRING);
            $subjects[$kind] = $keys;
        }
        ksort($subjects, SORT_STRING);
        $this->subjects = $subjects;
    }
}
