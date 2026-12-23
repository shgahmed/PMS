<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_property_documents', function (Blueprint $table) {
            $table->foreignId('property_id')->nullable()->change();
            $table->foreignId('unit_id')->nullable()->after('property_id')->constrained('rental_units')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->after('unit_id')->constrained('rental_tenants')->cascadeOnDelete();
            $table->index(['unit_id', 'document_type']);
            $table->index(['tenant_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::table('core_property_documents', function (Blueprint $table) {
            $table->dropForeign(['unit_id']);
            $table->dropForeign(['tenant_id']);
            $table->dropIndex(['unit_id', 'document_type']);
            $table->dropIndex(['tenant_id', 'document_type']);
            $table->dropColumn(['unit_id', 'tenant_id']);
        });
    }
};
