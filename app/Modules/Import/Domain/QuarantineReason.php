<?php

namespace App\Modules\Import\Domain;

enum QuarantineReason: string
{
    case UnknownShape = 'unknown_shape';
    case MissingKey = 'missing_key';
    case ChangedRow = 'changed_row';
}
