<?php

namespace App\Modules\FilesStorage\Application;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\FilesStorage\Models\HistoricalFile;
use ErrorException;

final readonly class FindFileAvailability
{
    public function __construct(private TenantContext $tenant, private BinarySource $source) {}

    /**
     * @return array{id: int, status: 'available'|'unavailable', reason: 'checksum_unverified'|'missing_bytes'|'checksum_mismatch'|null}|null
     */
    public function execute(int $fileId): ?array
    {
        $tenantId = $this->tenant->id();
        $file = HistoricalFile::query()->find($fileId);
        if ($file === null) {
            return null;
        }

        $reason = $this->unavailableReason($tenantId, $fileId, $file->expected_sha256);

        return ['id' => $fileId, 'status' => $reason === null ? 'available' : 'unavailable', 'reason' => $reason];
    }

    private function unavailableReason(string $tenantId, int $fileId, ?string $expected): ?string
    {
        if ($expected === null) {
            return 'checksum_unverified';
        }

        $stream = $this->source->open($tenantId, $fileId);
        if ($stream === null) {
            return 'missing_bytes';
        }

        try {
            $digest = hash_init('sha256');
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    return 'missing_bytes';
                }

                hash_update($digest, $chunk);
            }

            return hash_equals($expected, hash_final($digest)) ? null : 'checksum_mismatch';
        } catch (ErrorException) {
            return 'missing_bytes';
        } finally {
            fclose($stream);
        }
    }
}
