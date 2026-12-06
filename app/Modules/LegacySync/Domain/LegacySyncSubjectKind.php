<?php

namespace App\Modules\LegacySync\Domain;

enum LegacySyncSubjectKind: string
{
    case Shop = 'shop';
    case Warehouse = 'warehouse';
    case AccountingLocation = 'accounting_location';
}
