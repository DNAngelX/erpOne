<?php

namespace App\Foundation\Import;

use RuntimeException;

final class IncompleteRejectedKeyProvenance extends RuntimeException
{
    public function __construct(string $table)
    {
        parent::__construct('Complete the original immutable snapshot for '.$table.' and verify its rejected keys before linking new targets.');
    }
}
