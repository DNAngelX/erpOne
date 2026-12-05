<?php

namespace App\Modules\FilesStorage\Infrastructure;

use App\Modules\FilesStorage\Application\BinarySource;
use Illuminate\Contracts\Filesystem\Filesystem;

final readonly class LocalBinarySource implements BinarySource
{
    public function __construct(private Filesystem $disk) {}

    /** @return resource|null */
    public function open(string $tenantId, int $fileId)
    {
        return $this->disk->readStream($tenantId.'/'.$fileId);
    }
}
