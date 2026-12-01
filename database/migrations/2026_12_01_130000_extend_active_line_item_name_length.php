<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'mrf_line_items',
        'srf_line_items',
        'mrf_items',
        'srf_items',
        'rfq_items',
        'quotation_items',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'item_name')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('item_name', 1000)->change();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'item_name')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('item_name', 255)->change();
                });
            }
        }
    }
};
