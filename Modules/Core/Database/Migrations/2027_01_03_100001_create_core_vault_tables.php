<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deeds, tax receipts, insurance, licences, certificates ... one record per paper, with the files behind it.
        Schema::create('core_vault_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->cascadeOnDelete();   // null = head office
            $table->string('category', 30);
            $table->string('title', 150);
            $table->string('reference_no', 80)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->unsignedSmallInteger('remind_days')->default(30);
            $table->boolean('confidential')->default(false);        // owner / general manager only
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['building_id', 'category']);
            $table->index('expires_on');
        });

        // Every upload is kept: the newest is the current paper, the older ones stay as history.
        Schema::create('core_vault_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('core_vault_documents')->cascadeOnDelete();
            $table->unsignedInteger('version_no');
            $table->string('path');
            $table->string('original_name', 200);
            $table->string('mime', 100);
            $table->unsignedInteger('size');                         // bytes
            $table->string('note', 250)->nullable();                 // "renewed for 2027", "scanned again" ...
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['document_id', 'version_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_vault_versions');
        Schema::dropIfExists('core_vault_documents');
    }
};
