<?php

namespace App\Modules\LegacySync\Domain;

use InvalidArgumentException;

final readonly class ConfirmedLegacySyncMapping
{
    /** @var array<string, int> */
    private array $fieldPositions;

    /** @var array<string, true> */
    private array $approvedKeys;

    /**
     * @param  array<string, int>  $fieldPositions  Confirmed field names and one-based source positions.
     * @param  list<string>  $approvedKeys  Canonical source keys approved for new targets.
     */
    public function __construct(
        public LegacySyncTable $table,
        private int $keyPosition,
        array $fieldPositions,
        array $approvedKeys,
    ) {
        if (! $table->isTranslatable() || $fieldPositions === []) {
            throw new InvalidArgumentException('A translation mapping needs a translatable table and confirmed fields.');
        }
        foreach ([$keyPosition, ...array_values($fieldPositions)] as $position) {
            if (! is_int($position) || $position < 1 || $position > $table->width()) {
                throw new InvalidArgumentException('Confirmed positions must be integers within the table width.');
            }
        }
        foreach (array_keys($fieldPositions) as $field) {
            if (! is_string($field) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $field) !== 1) {
                throw new InvalidArgumentException('Confirmed fields require valid names.');
            }
        }
        $keys = [];
        foreach ($approvedKeys as $key) {
            if (! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('Approved source keys must be nonblank canonical strings.');
            }
            $keys[$key] = true;
        }

        ksort($fieldPositions, SORT_STRING);
        ksort($keys, SORT_STRING);
        $this->fieldPositions = $fieldPositions;
        $this->approvedKeys = $keys;
    }

    public function sourceKey(array $row): ?string
    {
        $value = $row[$this->keyPosition - 1] ?? null;

        return is_int($value) || (is_string($value) && trim($value) !== '') ? (string) $value : null;
    }

    public function allows(array $row): bool
    {
        $key = $this->sourceKey($row);

        return $key !== null && isset($this->approvedKeys[$key]);
    }

    /** @return array<string, scalar|null> */
    public function fields(array $row): array
    {
        return array_map(static fn (int $position): mixed => $row[$position - 1], $this->fieldPositions);
    }

    public function projectionHash(): string
    {
        return hash('sha256', serialize([$this->keyPosition, $this->fieldPositions]));
    }

    public function snapshotHash(): string
    {
        return hash('sha256', serialize([$this->projectionHash(), array_keys($this->approvedKeys)]));
    }
}
