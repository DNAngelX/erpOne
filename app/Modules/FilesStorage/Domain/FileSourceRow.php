<?php

namespace App\Modules\FilesStorage\Domain;

final class FileSourceRow
{
    public const POSITION_COUNT = 7;

    public const KEY_INDEX = self::POSITION_COUNT;

    public const CHECKSUM_INDEX = self::POSITION_COUNT + 1;

    public const IMPORT_WIDTH = self::POSITION_COUNT + 2;

    /**
     * Append verified metadata to the opaque positions for Core Import's fingerprint.
     *
     * @return list<int|string|false|null>|null
     */
    public static function forImport(mixed $row): ?array
    {
        if (! is_array($row) || array_diff_key($row, ['positions' => true, 'source_key' => true, 'sha256' => true]) !== []) {
            return null;
        }

        $positions = $row['positions'] ?? null;
        if (! is_array($positions) || ! array_is_list($positions) || count($positions) !== self::POSITION_COUNT) {
            return null;
        }

        foreach ($positions as $index => $value) {
            if ($index < 5 ? ! is_int($value) : ! is_string($value) || preg_match('//u', $value) !== 1) {
                return null;
            }
        }

        $key = $row['source_key'] ?? null;
        $checksum = $row['sha256'] ?? null;

        return [
            ...$positions,
            is_string($key) && trim($key) !== '' ? $key : null,
            match (true) {
                $checksum === null => null,
                is_string($checksum) && preg_match('/\A[0-9a-fA-F]{64}\z/', $checksum) === 1 => strtolower($checksum),
                default => false,
            },
        ];
    }
}
