<?php

use App\Modules\Workspace\Application\OrderFilterPanel;

it('reveals the order filter controls on open and hides them again on close', function (): void {
    $panel = app(OrderFilterPanel::class);
    expect($panel->isVisible())->toBeFalse()
        ->and($panel->visibleControls())->toBe([]);

    $panel->open();
    expect($panel->isVisible())->toBeTrue()
        ->and($panel->visibleControls())->toContain('order_status', 'tenant', 'order_type');

    $panel->close();
    expect($panel->isVisible())->toBeFalse()
        ->and($panel->visibleControls())->toBe([]);
});
