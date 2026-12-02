<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'promo_discount')) {
                $table->unsignedInteger('promo_discount')->default(0)->after('shipping_discount');
            }
            if (!Schema::hasColumn('orders', 'promo_percent')) {
                $table->decimal('promo_percent', 5, 2)->default(0)->after('promo_discount');
            }
            if (!Schema::hasColumn('orders', 'promo_label')) {
                $table->string('promo_label')->nullable()->after('promo_percent');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['promo_discount', 'promo_percent', 'promo_label']);
        });
    }
};