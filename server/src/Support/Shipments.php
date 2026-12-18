<?php

namespace Fleetbase\Dhl\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The extension's own memory of what it booked with DHL Express (table `dhl_express_shipments`), by the reference
 * the product gave. It is what makes booking the same reference twice one shipment, and what says "DHL may have
 * taken this" after a call that got no answer.
 */
class Shipments
{
    public const BOOKING = 'booking';
    public const BOOKED  = 'booked';
    public const UNKNOWN = 'unknown';

    private static ?bool $isReady = null;

    public static function ready(): bool
    {
        return self::$isReady ??= rescue(fn () => Schema::hasTable('dhl_express_shipments'), false, false);
    }

    public static function flush(): void
    {
        self::$isReady = null;
    }

    private static function table(): Builder
    {
        return DB::table('dhl_express_shipments');
    }

    public static function find(string $companyUuid, string $reference, string $product = 'pallet'): ?object
    {
        return self::ready() ? self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->first() : null;
    }

    /** Written before DHL is asked, so an answer that never comes leaves a trace. */
    public static function booking(string $companyUuid, string $reference, bool $isSandbox, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->updateOrInsert(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference], ['state' => self::BOOKING, 'is_sandbox' => $isSandbox, 'waybill' => null, 'answer' => null, 'updated_at' => now(), 'created_at' => now()]);
        }
    }

    /** DHL's answer is kept encrypted: the labels in it carry a name and an address. */
    public static function booked(string $companyUuid, string $reference, string $waybill, array $answer, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->update(['state' => self::BOOKED, 'waybill' => $waybill, 'answer' => Crypt::encryptString(json_encode($answer)), 'updated_at' => now()]);
        }
    }

    public static function unknown(string $companyUuid, string $reference, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->update(['state' => self::UNKNOWN, 'updated_at' => now()]);
        }
    }

    /** DHL refused cleanly: there is no shipment, and the reference can be tried again. */
    public static function forget(string $companyUuid, string $reference, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->delete();
        }
    }

    public static function answer(object $row): array
    {
        return rescue(fn () => (array) json_decode(Crypt::decryptString((string) $row->answer), true), [], false);
    }
}
