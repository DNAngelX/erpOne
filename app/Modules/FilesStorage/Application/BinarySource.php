<?php

namespace App\Modules\FilesStorage\Application;

interface BinarySource
{
    /**
     * Open the authorized candidate for a tenant-owned target. The caller closes the stream.
     *
     * @return resource|null
     */
    public function open(string $tenantId, int $fileId);
}
