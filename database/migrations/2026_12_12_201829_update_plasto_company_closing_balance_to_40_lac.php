<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $vendorIds = DB::table('vendors')
            ->where('Party_name', 'PLASTO COMAPNY')
            ->pluck('id');

        if ($vendorIds->isNotEmpty()) {
            DB::table('vendor_ledgers')
                ->whereIn('vendor_id', $vendorIds)
                ->update([
                    'closing_balance' => 4000000,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // One-time data fix; no automatic rollback.
    }
};
