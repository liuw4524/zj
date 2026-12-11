<?php

use App\Enums\EscrowStatus;
use App\Enums\RefundStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('escrow_orders', function (Blueprint $table) {
            $table->timestamp('refund_review_at')->nullable()->after('paid_at');
            $table->timestamp('refunded_at')->nullable()->after('refund_review_at');
        });

        $refunded = DB::table('refunds')
            ->select('escrow_order_id', DB::raw('MAX(updated_at) as at'))
            ->where('status', RefundStatus::Refunded->value)
            ->groupBy('escrow_order_id')
            ->get();

        foreach ($refunded as $row) {
            DB::table('escrow_orders')
                ->where('id', $row->escrow_order_id)
                ->whereNull('refunded_at')
                ->update(['refunded_at' => $row->at]);
        }

        DB::table('escrow_orders')
            ->where('status', EscrowStatus::Refunded->value)
            ->whereNull('refunded_at')
            ->update(['refunded_at' => DB::raw('updated_at')]);

        DB::table('escrow_orders')
            ->where('status', EscrowStatus::RefundReview->value)
            ->whereNull('refund_review_at')
            ->update(['refund_review_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('escrow_orders', function (Blueprint $table) {
            $table->dropColumn(['refund_review_at', 'refunded_at']);
        });
    }
};
