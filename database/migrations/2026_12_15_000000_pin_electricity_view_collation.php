<?php

use App\Support\ElectricityReadViews;
use Illuminate\Database\Migrations\Migration;

/**
 * Recreate the electricity read views so anomali_tagihan_inbuilding_effective
 * no longer depends on the client's connection collation. Without this,
 * mysqldump (and so simaster:backup) fails on that view. CREATE OR REPLACE
 * only; no table or data changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        ElectricityReadViews::create();
    }

    public function down(): void
    {
        // The previous definition returned the same rows; nothing to undo.
    }
};
