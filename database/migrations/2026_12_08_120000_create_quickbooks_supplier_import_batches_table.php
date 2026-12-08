<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quickbooks_supplier_import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('realm_id', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('file_name', 255);
            $table->string('file_sha256', 64);
            $table->string('status', 24)->default('previewed');
            $table->json('summary');
            $table->json('rows');
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quickbooks_supplier_import_batches');
    }
};
