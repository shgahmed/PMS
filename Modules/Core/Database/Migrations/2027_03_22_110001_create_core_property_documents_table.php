<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_property_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('core_properties')->cascadeOnDelete();
            $table->string('document_type', 50);
            $table->string('path');
            $table->string('original_name', 200);
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['property_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_property_documents');
    }
};
