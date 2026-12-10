<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('po_creation_attestations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mrf_id')->constrained('m_r_f_s')->cascadeOnDelete();
            $table->uuid('procurement_event_id')->unique();
            $table->uuid('scm_transaction_id');
            $table->string('mrf_reference', 255);
            $table->string('formatted_mrf_id', 255)->nullable();
            $table->string('po_number', 255);
            $table->string('source', 32);
            $table->timestamp('integration_activated_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('mrf_id');
            $table->index(['scm_transaction_id', 'po_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('po_creation_attestations');
    }
};
