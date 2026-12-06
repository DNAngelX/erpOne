<?php

namespace App\Modules\LegacySync\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Modules\LegacySync\Domain\LegacySyncRow;
use App\Modules\LegacySync\Domain\LegacySyncSubjectKind;
use InvalidArgumentException;

final readonly class ApprovedLegacySyncAssignments
{
    /** @var array<string, array<array-key, list<string>>> */
    private array $assignments;

    /** @param array<string, array<array-key, list<string>>> $assignments Complete operator-approved tenant IDs per subject kind and source key. */
    public function __construct(array $assignments)
    {
        foreach ($assignments as $kind => $subjects) {
            if (! is_string($kind) || LegacySyncSubjectKind::tryFrom($kind) === null || ! is_array($subjects)) {
                throw new InvalidArgumentException('Assignments must be grouped by source subject kind.');
            }
            foreach ($subjects as $key => $tenants) {
                if (trim((string) $key) === '' || ! is_array($tenants) || ! array_is_list($tenants)) {
                    throw new InvalidArgumentException('Each source key must have a list of approved tenant IDs.');
                }
                foreach ($tenants as $tenant) {
                    if (! is_string($tenant) || trim($tenant) === '') {
                        throw new InvalidArgumentException('Approved tenant IDs must be nonblank strings.');
                    }
                }
                $tenants = array_values(array_unique($tenants, SORT_STRING));
                sort($tenants, SORT_STRING);
                $subjects[$key] = $tenants;
            }
            ksort($subjects, SORT_STRING);
            $assignments[$kind] = $subjects;
        }
        ksort($assignments, SORT_STRING);
        $this->assignments = $assignments;
    }

    public function snapshotHash(): string
    {
        return hash('sha256', serialize($this->assignments));
    }

    public function rejectionFor(LegacySyncRow $row, string $tenant): ?HistoricalRowRejection
    {
        if ($row->subjects === []) {
            return HistoricalRowRejection::MissingAssignment;
        }
        foreach ($row->subjects as $kind => $keys) {
            foreach ($keys as $key) {
                $assigned = $this->assignments[$kind][$key] ?? [];
                $rejection = match (true) {
                    $assigned === [] => HistoricalRowRejection::MissingAssignment,
                    count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
                    $assigned[0] !== $tenant => HistoricalRowRejection::TenantMismatch,
                    default => null,
                };
                if ($rejection !== null) {
                    return $rejection;
                }
            }
        }

        return null;
    }
}
