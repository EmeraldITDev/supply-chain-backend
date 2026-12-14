<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-line RFQ document fields from the Emerald RFQ template: Incoterm, quote validity,
 * requester phone, item reference / part number, and creator-defined custom fields
 * (header label/value pairs and extra line-item columns).
 *
 * Each column is guarded so a part-applied run can be re-run safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rfqColumns = [
            'incoterm' => fn (Blueprint $t) => $t->string('incoterm', 10)->nullable(),
            'quote_validity_days' => fn (Blueprint $t) => $t->unsignedSmallInteger('quote_validity_days')->nullable(),
            'requester_phone' => fn (Blueprint $t) => $t->string('requester_phone', 50)->nullable(),
            'custom_fields' => fn (Blueprint $t) => $t->json('custom_fields')->nullable(),
            'line_custom_columns' => fn (Blueprint $t) => $t->json('line_custom_columns')->nullable(),
        ];
        foreach ($rfqColumns as $column => $define) {
            if (! Schema::hasColumn('r_f_q_s', $column)) {
                Schema::table('r_f_q_s', fn (Blueprint $table) => $define($table));
            }
        }

        $itemColumns = [
            'part_number' => fn (Blueprint $t) => $t->string('part_number', 100)->nullable(),
            'custom_values' => fn (Blueprint $t) => $t->json('custom_values')->nullable(),
        ];
        foreach ($itemColumns as $column => $define) {
            if (! Schema::hasColumn('rfq_items', $column)) {
                Schema::table('rfq_items', fn (Blueprint $table) => $define($table));
            }
        }
    }

    public function down(): void
    {
        foreach (['incoterm', 'quote_validity_days', 'requester_phone', 'custom_fields', 'line_custom_columns'] as $column) {
            if (Schema::hasColumn('r_f_q_s', $column)) {
                Schema::table('r_f_q_s', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        foreach (['part_number', 'custom_values'] as $column) {
            if (Schema::hasColumn('rfq_items', $column)) {
                Schema::table('rfq_items', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
