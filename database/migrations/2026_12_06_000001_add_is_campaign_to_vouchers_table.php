<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (! Schema::hasColumn('vouchers', 'is_campaign')) {
                $table->boolean('is_campaign')
                    ->default(false)
                    ->after('discount_type')
                    ->comment('Tampilkan sebagai promo klaim di halaman produk & katalog');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (Schema::hasColumn('vouchers', 'is_campaign')) {
                $table->dropColumn('is_campaign');
            }
        });
    }
};
