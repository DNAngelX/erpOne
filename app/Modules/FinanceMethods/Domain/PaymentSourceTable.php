<?php

namespace App\Modules\FinanceMethods\Domain;

enum PaymentSourceTable: string
{
    case Method = 'plenty_pay_method';
    case Configuration = 'plenty_method_of_payment';
    case Information = 'plenty_method_of_payment_information';
    case Name = 'plenty_method_of_payment_name';
    case DefaultMethod = 'plenty_method_of_payment_default';
    case DefaultName = 'plenty_method_of_payment_default_name';
    case Terms = 'plenty_order_payment_terms';
    case Referrer = 'plenty_referrer_to_psp';
    case Preset = 'plenty_preset_payment_methods';

    public function width(): int
    {
        return match ($this) {
            self::Method => 5,
            self::Configuration => 23,
            self::Information, self::Terms => 8,
            self::Name, self::DefaultName => 3,
            self::DefaultMethod => 4,
            self::Referrer, self::Preset => 2,
        };
    }

    /**
     * Append a private occurrence key or independently verified catalog key for Core Import.
     *
     * @return list<scalar|null>|string|null A prepared row, or only its verified key for quarantine if positions are malformed.
     */
    public function prepare(mixed $input, string $snapshotHash, int $position): array|string|null
    {
        $historicalKey = null;
        if ($this === self::Method && is_array($input) && array_key_exists('positions', $input)) {
            if (count($input) !== 2 || ! array_key_exists('source_key', $input)) {
                return null;
            }
            $historicalId = $input['source_key'];
            if (! is_string($historicalId) || strlen($historicalId) > 255 || preg_match('/(*UCP)\S/u', $historicalId) !== 1
                || preg_match('/[[:cntrl:]]/u', $historicalId) !== 0) {
                return null;
            }
            $historicalKey = 'historical:'.$historicalId;
            $input = $input['positions'];
        }

        if (! is_array($input) || ! array_is_list($input) || count($input) !== $this->width()) {
            return $historicalKey;
        }
        foreach ($input as $cell) {
            if ($cell !== null && ! is_scalar($cell)) {
                return $historicalKey;
            }
        }

        return [...$input, $historicalKey ?? 'occurrence:'.$snapshotHash.':'.$position];
    }

    public function disposition(?string $historicalId): string
    {
        return match ($this) {
            self::Method => $historicalId === null ? 'retained_unmapped' : 'mapped',
            self::Preset => 'stage_payment_preset_rules_pending_semantic_mapping',
            default => 'stage_until_mapped',
        };
    }
}
