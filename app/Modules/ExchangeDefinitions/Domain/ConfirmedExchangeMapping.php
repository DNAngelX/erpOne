<?php

namespace App\Modules\ExchangeDefinitions\Domain;

use InvalidArgumentException;

final readonly class ConfirmedExchangeMapping
{
    /** @var array<string, int> */
    private array $fieldPositions;

    /** @var array<string, true> */
    private array $approvedKeys;

    /**
     * @param  array<string, int>  $fieldPositions  Confirmed field names and one-based source positions.
     * @param  list<string>  $approvedKeys  Explicitly approved canonical keys for this table and snapshot.
     */
    public function __construct(
        public ExchangeSourceTable $table,
        private int $keyPosition,
        array $fieldPositions,
        array $approvedKeys,
        private ?int $parentPosition = null,
    ) {
        if ($table === ExchangeSourceTable::ApiFilter || $table->hasExportParent() !== ($parentPosition !== null) || $fieldPositions === []) {
            throw new InvalidArgumentException('A projectable table needs confirmed fields and a parent position only for an export child.');
        }
        $positions = [$keyPosition, ...array_values($fieldPositions)];
        if ($parentPosition !== null) {
            $positions[] = $parentPosition;
        }
        foreach ($positions as $position) {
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
            if (! is_string($key) || self::canonicalKey($key) === null) {
                throw new InvalidArgumentException('The allowlist must contain nonblank canonical key strings.');
            }
            $keys[$key] = true;
        }

        ksort($fieldPositions, SORT_STRING);
        ksort($keys, SORT_STRING);
        $this->fieldPositions = $fieldPositions;
        $this->approvedKeys = $keys;
    }

    public function sourceKey(mixed $row): ?string
    {
        return is_array($row) && array_is_list($row) ? self::canonicalKey($row[$this->keyPosition - 1] ?? null) : null;
    }

    /** @param list<scalar|null> $row */
    public function parentKey(array $row): ?string
    {
        return $this->parentPosition === null ? null : self::canonicalKey($row[$this->parentPosition - 1] ?? null);
    }

    /**
     * @param  list<scalar|null>  $row
     * @return array<string, scalar|null>
     */
    public function fields(array $row): array
    {
        return array_map(static fn (int $position): mixed => $row[$position - 1], $this->fieldPositions);
    }

    public function allows(?string $key): bool
    {
        return $key !== null && isset($this->approvedKeys[$key]);
    }

    public function projectionHash(): string
    {
        return hash('sha256', serialize([$this->keyPosition, $this->parentPosition, $this->fieldPositions]));
    }

    public function snapshotHash(): string
    {
        return hash('sha256', serialize([$this->projectionHash(), array_keys($this->approvedKeys)]));
    }

    private static function canonicalKey(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && trim($value) !== '') ? (string) $value : null;
    }
}
