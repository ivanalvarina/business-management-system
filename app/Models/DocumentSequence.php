<?php

namespace App\Models;

use Database\Factories\DocumentSequenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DocumentSequence extends Model
{
    /** @use HasFactory<DocumentSequenceFactory> */
    use HasFactory;

    protected $fillable = [
        'series',
        'year',
        'last_number',
    ];

    public static function nextQuotationNumber(Carbon|string $quotationDate): string
    {
        $year = Carbon::parse($quotationDate)->year;
        $number = self::nextNumber('QT', $year);

        return sprintf('QT-%d-%06d', $year, $number);
    }

    public static function nextPurchaseOrderNumber(Carbon|string $purchaseOrderDate): string
    {
        $year = Carbon::parse($purchaseOrderDate)->year;
        $number = self::nextNumber('PO', $year);

        return sprintf('PO-%d-%06d', $year, $number);
    }

    public static function nextPurchaseRequestNumber(Carbon|string $requestDate): string
    {
        $year = Carbon::parse($requestDate)->year;
        $number = self::nextNumber('PR', $year);

        return sprintf('PR-%d-%06d', $year, $number);
    }

    public static function nextReceivingReceiptNumber(Carbon|string $receivedDate): string
    {
        $year = Carbon::parse($receivedDate)->year;
        $number = self::nextNumber('RR', $year);

        return sprintf('RR-%d-%06d', $year, $number);
    }

    public const MASTER_CODES = [
        'company' => ['prefix' => 'CMP', 'digits' => 4, 'table' => 'companies', 'column' => 'company_code'],
        'client' => ['prefix' => 'CLT', 'digits' => 6, 'table' => 'clients', 'column' => 'client_code'],
        'vendor' => ['prefix' => 'VEN', 'digits' => 6, 'table' => 'vendors', 'column' => 'vendor_code'],
        'product' => ['prefix' => 'PRD', 'digits' => 6, 'table' => 'product_services', 'column' => 'code'],
        'service' => ['prefix' => 'SVC', 'digits' => 6, 'table' => 'product_services', 'column' => 'code'],
    ];

    /**
     * Next master data code, e.g. CMP-0001, CLT-000001, VEN-000001, PRD-000001, SVC-000001.
     * One running series per prefix (year 0), since these codes do not restart yearly.
     * Skips any code that already exists (older or hand-typed codes are kept as they are).
     *
     * @param  key-of<self::MASTER_CODES>  $kind
     */
    public static function nextMasterCode(string $kind): string
    {
        ['prefix' => $prefix, 'digits' => $digits, 'table' => $table, 'column' => $column] = self::MASTER_CODES[$kind];

        do {
            $code = sprintf('%s-%0'.$digits.'d', $prefix, self::nextNumber($prefix, 0));
        } while (DB::table($table)->where($column, $code)->exists());

        return $code;
    }

    public static function nextPayrollVoucherNumber(Carbon|string $payDate): string
    {
        $year = Carbon::parse($payDate)->year;
        $number = self::nextNumber('PV', $year);

        return sprintf('%02d%03d', $year % 100, $number);
    }

    private static function nextNumber(string $series, int $year): int
    {
        return DB::transaction(function () use ($series, $year): int {
            $sequence = self::query()
                ->where('series', $series)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                try {
                    $sequence = self::create([
                        'series' => $series,
                        'year' => $year,
                        'last_number' => 0,
                    ]);
                } catch (QueryException) {
                    $sequence = self::query()
                        ->where('series', $series)
                        ->where('year', $year)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
            }

            $sequence->increment('last_number');

            return (int) $sequence->refresh()->last_number;
        }, attempts: 5);
    }
}
