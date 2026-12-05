<?php

namespace App\Modules\Reference\Domain;

enum EntryStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
