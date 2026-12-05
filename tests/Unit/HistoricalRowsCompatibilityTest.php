<?php

use App\Foundation\Import\HistoricalRows;

it('loads a historical rows adapter with the original Closure key extractor', function (): void {
    $adapter = new class implements HistoricalRows
    {
        public function execute(
            string $sourceSystem,
            string $table,
            string $snapshot,
            callable $readAfter,
            int $width,
            Closure $sourceKey,
            Closure $write,
            ?Closure $reject = null,
            ?Closure $rejectedKey = null,
            bool $trackRepeats = false,
            ?Closure $rejectNew = null,
            bool $recoverRejectedKeys = false,
        ): int {
            $count = 0;
            foreach ($readAfter(0) as $row) {
                $write($sourceKey($row), $row);
                $count++;
            }

            return $count;
        }

        public function requireParentStreamReady(string $sourceSystem, string $table, string $snapshot, bool $sealIfAbsent = false): void {}

        public function hasConflict(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
        {
            return false;
        }

        public function wasAcceptedInSnapshot(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
        {
            return false;
        }
    };

    $written = [];
    $count = $adapter->execute(
        'synthetic',
        'users',
        'first',
        fn (int $offset): array => array_slice([[71]], $offset),
        1,
        fn (array $row): string => (string) $row[0],
        function (string $key) use (&$written): string {
            $written[] = $key;

            return 'synthetic-target';
        },
    );
    expect($count)->toBe(1)->and($written)->toBe(['71']);
});
