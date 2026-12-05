<?php

use App\Modules\FinanceMethods\Domain\PaymentSourceTable;

it('derives catalog keys only from explicit historical identity metadata', function (): void {
    $table = PaymentSourceTable::Method;
    $positions = [73, 'identifier-shaped', 'text', 'private', 5];
    $snapshot = hash('sha256', 'fixture');
    expect($table->prepare($positions, $snapshot, 8))->toBe([...$positions, 'occurrence:'.$snapshot.':8'])
        ->and($table->prepare(['positions' => $positions, 'source_key' => '007'], $snapshot, 8))->toBe([...$positions, 'historical:007']);
    foreach (['', "a\0b", "a\nb", '  ', str_repeat('x', 256), 73, null, []] as $invalidKey) {
        expect($table->prepare(['positions' => $positions, 'source_key' => $invalidKey], $snapshot, 8))->toBeNull();
    }
    expect($table->prepare([...$positions, 'historical:007'], $snapshot, 8))->toBeNull()
        ->and(PaymentSourceTable::Preset->prepare(['positions' => [1, 2], 'source_key' => '007'], $snapshot, 8))->toBeNull();
});
