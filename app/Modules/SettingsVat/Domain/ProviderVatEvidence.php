<?php

namespace App\Modules\SettingsVat\Domain;

final class ProviderVatEvidence
{
    private array $byId = [];

    /** @param list<array<string, mixed>> $entries */
    public function __construct(array $entries)
    {
        foreach ($entries as $entry) {
            $id = is_array($entry) ? VatSourceTable::integer($entry['id'] ?? null, minimum: 1) : null;
            if ($id !== null) {
                $this->byId[$id][] = $entry;
            }
        }
    }

    /** @return array{status: string, started_at?: string, invalid_from?: ?string, rates?: list<array<string, mixed>>} */
    public function forConfiguration(array $fields): array
    {
        $matches = $this->byId[$fields['source_id']] ?? [];
        if (count($matches) !== 1) {
            return ['status' => $matches === [] ? 'missing' : 'ambiguous'];
        }

        $entry = $matches[0];
        if (VatSourceTable::integer($entry['countryId'] ?? null) !== $fields['country_source_id']
            || VatSourceTable::integer($entry['locationId'] ?? null, minimum: 1) !== $fields['location_source_id']) {
            return ['status' => 'unmatched'];
        }
        $start = $entry['startedAt'] ?? null;
        $end = $entry['invalidFrom'] ?? null;
        $rates = $this->rates($entry['vatRates'] ?? null);
        if (! self::isCalendarDate($start) || ! array_key_exists('invalidFrom', $entry)
            || ($end !== null && (! self::isCalendarDate($end) || $end <= $start)) || $rates === null) {
            return ['status' => 'invalid'];
        }

        return ['status' => 'confirmed', 'started_at' => $start, 'invalid_from' => $end, 'rates' => $rates];
    }

    public static function isCalendarDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function rates(mixed $entries): ?array
    {
        if (! is_array($entries) || ! array_is_list($entries) || $entries === []) {
            return null;
        }

        $rates = [];
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! array_key_exists('revenueAccount', $entry)) {
                return null;
            }

            $id = VatSourceTable::integer($entry['id'] ?? null, minimum: 1);
            $percent = $entry['vatRate'] ?? null;
            $name = VatSourceTable::text($entry['name'] ?? null);
            $account = $entry['revenueAccount'];
            if ($id === null || isset($rates[$id]) || $name === null
                || ! is_string($percent) || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $percent) !== 1
                || ($account !== null && VatSourceTable::text($account) === null)) {
                return null;
            }

            $rates[$id] = ['source_id' => $id, 'percentage' => $percent, 'name' => $name, 'revenue_account' => $account];
        }

        ksort($rates, SORT_NUMERIC);

        return array_values($rates);
    }
}
