<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('logistics_material_movements', 'vendor_address')) {
            Schema::table('logistics_material_movements', function (Blueprint $table) {
                $table->string('vendor_address', 500)->nullable()->after('vendor_phone');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('logistics_material_movements', 'vendor_address')) {
            Schema::table('logistics_material_movements', function (Blueprint $table) {
                $table->dropColumn('vendor_address');
            });
        }
    }
};
