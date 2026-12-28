<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - client_purchase_orders.quotation_id was replaced by the client_purchase_order_quotation table.
     * - Client PO statuses "in_review" and "confirmed" had no action behind them; they become "received".
     * - Quotation statuses "sent" and "declined" could not be reached; a quotation is now accepted through a Client PO.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $legacyLinks = DB::table('client_purchase_orders')
                ->whereNotNull('quotation_id')
                ->whereNotExists(fn ($query) => $query
                    ->from('client_purchase_order_quotation')
                    ->whereColumn('client_purchase_order_quotation.client_purchase_order_id', 'client_purchase_orders.id')
                    ->whereColumn('client_purchase_order_quotation.quotation_id', 'client_purchase_orders.quotation_id'))
                ->get(['id', 'quotation_id']);

            foreach ($legacyLinks as $link) {
                DB::table('client_purchase_order_quotation')->insert([
                    'client_purchase_order_id' => $link->id,
                    'quotation_id' => $link->quotation_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('client_purchase_orders')->whereIn('status', ['in_review', 'confirmed'])->update(['status' => 'received']);
            DB::table('quotations')->where('status', 'sent')->update(['status' => 'approved']);
            DB::table('quotations')->where('status', 'declined')->update(['status' => 'cancelled']);

            // Quotations linked to an open Client PO were accepted by the client.
            DB::table('quotations')
                ->where('status', 'approved')
                ->whereExists(fn ($query) => $query
                    ->from('client_purchase_order_quotation')
                    ->join('client_purchase_orders', 'client_purchase_orders.id', '=', 'client_purchase_order_quotation.client_purchase_order_id')
                    ->whereColumn('client_purchase_order_quotation.quotation_id', 'quotations.id')
                    ->where('client_purchase_orders.status', '!=', 'cancelled'))
                ->update(['status' => 'accepted']);
        });

        Schema::table('client_purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quotation_id');
        });
    }

    /**
     * Brings the column back; the status changes stay, the old values cannot be told apart anymore.
     */
    public function down(): void
    {
        Schema::table('client_purchase_orders', function (Blueprint $table) {
            $table->foreignId('quotation_id')->nullable()->after('client_id')->constrained()->nullOnDelete();
        });
    }
};
