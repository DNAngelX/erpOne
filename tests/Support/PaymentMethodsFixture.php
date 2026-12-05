<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\FinanceMethods\Application\ImportPaymentMethods;
use Illuminate\Encryption\Encrypter;

final class PaymentMethodsFixture
{
    public static function configureEncryptionKey(): void
    {
        $key = Encrypter::generateKey(config('app.cipher'));
        config(['app.key' => 'base64:'.base64_encode($key)]);
    }

    /** Independent synthetic examples at the nine reviewed widths. */
    public static function subset(): array
    {
        return [
            'plenty_pay_method' => [
                self::method('PM-07'),
                [7, 'unverified', 'synthetic-private-marker', 'label-shaped', 2],
            ],
            'plenty_method_of_payment' => [[1, 'fixture', '1.00', '2.30', 4, '0', 7, 'x', 9, 'text', null, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23]],
            'plenty_method_of_payment_information' => [[11, 'x', 'y', 2, 3, 'synthetic-private-marker', null, 1]],
            'plenty_method_of_payment_name' => [[1, 'xx', 'fixture name']],
            'plenty_method_of_payment_default' => [[1, 2, 3, 4]],
            'plenty_method_of_payment_default_name' => [[1, 'xx', 'fixture default']],
            'plenty_order_payment_terms' => [[1, 2, 1.0, null, null, null, '2020-01-01', '2020-01-02']],
            'plenty_referrer_to_psp' => [[1, '0.010']],
            'plenty_preset_payment_methods' => [[1, 7], [1, 7]],
        ];
    }

    public static function method(string $historicalId): array
    {
        return [
            'positions' => [42, 'synthetic-private-marker', 'synthetic opaque text', 'label-shaped', 1],
            'source_key' => $historicalId,
        ];
    }

    /** @param array<string, list<mixed>> $tables */
    public static function readers(array $tables): array
    {
        $readers = [];
        foreach (array_keys(self::subset()) as $table) {
            $readers[$table] = fn (int $offset): array => array_slice($tables[$table] ?? [], $offset);
        }

        return $readers;
    }

    public static function import(IdentityFixture $identity, array $tables, string $snapshot = 'snapshot-a', string $installation = 'finance-a', ?array $assignments = null): array
    {
        return app(TenantContext::class)->run($identity->tenant->id, fn (): array => app(ImportPaymentMethods::class)
            ->execute($installation, $snapshot, $assignments ?? [$installation => [$identity->tenant->id]], self::readers($tables)));
    }
}
