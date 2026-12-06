<?php

use App\Modules\PimAttributes\Domain\AttributeSourceTable as Table;
use Tests\Support\PimAttributesFixture as Attributes;

it('checks the marketplace options and the selection descriptor independently without guessing enumerations', function (int $position, mixed $invalid): void {
    $row = Attributes::definition(71);
    expect(Table::Definition->hasValidFields($row))->toBeTrue();
    $row[$position - 1] = $invalid;
    expect(Table::Definition->hasValidFields($row))->toBeFalse();
})->with([
    'numeric amazon option' => [8, 77],
    'null fruugo option' => [9, null],
    'boolean la Redoute option' => [19, false],
    'numeric selection descriptor' => [18, 77],
]);

it('uses canonical integer and exact translation keys and keeps the unverified one-based positions', function (): void {
    expect(Table::Definition->sourceKey(['00071']))->toBe('71')
        ->and(Table::Definition->sourceKey([71.0]))->toBeNull()
        ->and(Table::Translation->sourceKey(['00071', 'en']))->toBe('["71","en"]')
        ->and(Table::Translation->sourceKey([71, 'EN']))->toBe('["71","EN"]')
        ->and(Table::Translation->sourceKey([71, 1]))->toBeNull();

    $row = Attributes::definition(71);
    $fields = Table::definitionFields($row);
    expect($fields['amazon_attribute'])->toBe('  option a  ')
        ->and($fields['fruugo_attribute'])->toBe('007')
        ->and($fields['type_of_selection_in_online_store'])->toBe(' custom selection ');

    $retained = json_decode(Table::retainedPositions($row), true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($retained))->toBe([3, 5, 6, 7, 10, 11, 12, 13, 14, 15, 16, 17, 20, 21])
        ->and($retained[20])->toBe('retained 20')
        ->and($retained[21])->toBe(0.125);
});

it('preserves exact integer positions supplied as decimal text and rejects overflow', function (): void {
    $row = Attributes::definition(71);
    $row[3] = '-0004';
    expect(Table::Definition->hasValidFields($row))->toBeTrue()
        ->and(Table::definitionFields($row)['position'])->toBe(-4);

    $row[3] = '9223372036854775808';
    expect(Table::Definition->hasValidFields($row))->toBeFalse();
});
