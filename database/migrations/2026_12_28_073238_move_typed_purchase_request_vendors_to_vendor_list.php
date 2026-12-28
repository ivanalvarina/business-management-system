<?php

use App\Models\PurchaseRequest;
use App\Models\Vendor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Purchase requests with a typed vendor name now point to a real vendor,
     * so purchase orders made from them can fill in the vendor.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            PurchaseRequest::query()
                ->whereNull('vendor_id')
                ->whereNotNull('vendor_name')
                ->where('vendor_name', '!=', '')
                ->each(function (PurchaseRequest $purchaseRequest): void {
                    $vendor = Vendor::findOrCreateForCompany($purchaseRequest->vendor_name, (int) $purchaseRequest->company_id, $purchaseRequest->created_by);

                    $purchaseRequest->updateQuietly(['vendor_id' => $vendor->id, 'vendor_name' => null]);
                });
        });
    }

    /**
     * The created vendors stay; they may already be used on purchase orders.
     */
    public function down(): void {}
};
