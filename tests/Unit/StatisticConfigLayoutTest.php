<?php

use App\Modules\AnalyticsSettings\Domain\StatisticConfigLayout;

it('recognizes the profiled literal kinds without interpreting their values', function (): void {
    expect(StatisticConfigLayout::recognizes([-7, '', 'synthetic label', 0]))->toBeTrue();
});

it('rejects unrecognized statistics row layouts', function (mixed $row): void {
    expect(StatisticConfigLayout::recognizes($row))->toBeFalse();
})->with([
    'scalar' => ['synthetic'],
    'short row' => [[1, 'a', 'b']],
    'named fields' => [['first' => 1, 'a', 'b', 2]],
    'numeric text in first position' => [['1', 'a', 'b', 2]],
    'nested second position' => [[1, ['a'], 'b', 2]],
    'null third position' => [[1, 'a', null, 2]],
    'float in final position' => [[1, 'a', 'b', 2.0]],
]);
