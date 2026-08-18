<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('slip_gaji_detail', function (Blueprint $table) {
            if (! Schema::hasColumn('slip_gaji_detail', 'potongan_lain_lain')) {
                $table->decimal('potongan_lain_lain', 15, 2)->nullable()->after('potongan_bkd');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('slip_gaji_detail', function (Blueprint $table) {
            if (Schema::hasColumn('slip_gaji_detail', 'potongan_lain_lain')) {
                $table->dropColumn('potongan_lain_lain');
            }
        });
    }
};
