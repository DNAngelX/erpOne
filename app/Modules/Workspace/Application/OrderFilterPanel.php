<?php

namespace App\Modules\Workspace\Application;

final class OrderFilterPanel
{
    private bool $open = false;

    public function open(): void
    {
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
    }

    public function isVisible(): bool
    {
        return $this->open;
    }

    /** @return list<string> */
    public function visibleControls(): array
    {
        return $this->open ? ['order_status', 'tenant', 'order_type'] : [];
    }
}
