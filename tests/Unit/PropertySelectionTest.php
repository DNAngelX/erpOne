<?php

use App\Modules\PimProperties\Application\ValidatePropertySelection;
use App\Modules\PimProperties\Domain\PropertySelectionOption;
use App\Modules\PimProperties\Domain\PropertyType;
use App\Modules\PimProperties\Domain\RetainedPropertyPayload;

it('rejects selecting an option for a scalar property', function (): void {
    $validate = new ValidatePropertySelection;
    $option = new PropertySelectionOption('blue', 'finish');

    expect(fn () => $validate->execute('finish', PropertyType::Scalar, $option))
        ->toThrow(InvalidArgumentException::class, 'This property type does not accept a selection.');
});

it('accepts a selection for its own property and rejects other owners', function (): void {
    $validate = new ValidatePropertySelection;
    $option = new PropertySelectionOption('blue', 'finish');

    expect($validate->execute('finish', PropertyType::Selection, $option))->toBeNull();
    expect(fn () => $validate->execute('size', PropertyType::Selection, $option))
        ->toThrow(InvalidArgumentException::class, 'The selection option belongs to a different property.');
});

it('retains scalar literals without coercion or dependence on PHP precision', function (): void {
    $row = ['007', null, 0.123456789012345, "\xff", false];
    $previous = ini_set('serialize_precision', '3');
    try {
        $encoded = RetainedPropertyPayload::encode($row);
        expect(ini_get('serialize_precision'))->toBe('3');
        foreach ($row as $offset => $field) {
            expect(RetainedPropertyPayload::field($encoded, $offset + 1))->toBe($field);
        }
        ini_set('serialize_precision', '17');
        expect(RetainedPropertyPayload::encode($row))->toBe($encoded);
    } finally {
        ini_set('serialize_precision', $previous);
    }
});
