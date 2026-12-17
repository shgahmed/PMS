<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NID copies, photos, agreements ... Files live on the private disk and are only served through a checked route.
        Schema::create('rental_tenant_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('rental_tenants')->cascadeOnDelete();
            $table->string('type', 30);                          // nid | photo | passport | agreement | police_verification | trade_license | utility_bill | other
            $table->string('title', 150)->nullable();
            $table->string('path');
            $table->string('original_name', 200);
            $table->string('mime', 100);
            $table->unsignedInteger('size');                     // bytes
            $table->string('status', 15)->default('pending');    // pending | verified | rejected
            $table->string('source', 10)->default('staff');      // staff | tenant (who uploaded it)
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 250)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_tenant_documents');
    }
};
