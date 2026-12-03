<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (! Schema::hasColumn('vouchers', 'discount_type')) {
                $table->string('discount_type', 20)
                    ->default('fixed')
                    ->after('type')
                    ->comment('fixed: potongan harga produk, shipping: gratis ongkir');
            }
            if (! Schema::hasColumn('vouchers', 'excluded_category_id')) {
                $table->foreignId('excluded_category_id')
                    ->nullable()
                    ->after('category_id')
                    ->constrained('categories')
                    ->nullOnDelete();
            }
        });

        Schema::table('voucher_usages', function (Blueprint $table) {
            if (! Schema::hasColumn('voucher_usages', 'traffic_source')) {
                $table->string('traffic_source', 50)->nullable()->after('user_agent');
            }
            if (! Schema::hasColumn('voucher_usages', 'traffic_label')) {
                $table->string('traffic_label', 120)->nullable()->after('traffic_source');
            }
            if (! Schema::hasColumn('voucher_usages', 'traffic_campaign')) {
                $table->string('traffic_campaign', 120)->nullable()->after('traffic_label');
            }

            $table->index(['voucher_id', 'traffic_source']);
        });
    }

    public function down(): void
    {
        Schema::table('voucher_usages', function (Blueprint $table) {
            $table->dropIndex(['voucher_id', 'traffic_source']);
            $table->dropColumn(['traffic_source', 'traffic_label', 'traffic_campaign']);
        });

        Schema::table('vouchers', function (Blueprint $table) {
            if (Schema::hasColumn('vouchers', 'excluded_category_id')) {
                $table->dropForeign(['excluded_category_id']);
                $table->dropColumn('excluded_category_id');
            }
            if (Schema::hasColumn('vouchers', 'discount_type')) {
                $table->dropColumn('discount_type');
            }
        });
    }
};
