<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cons_handover_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('core_buildings')->cascadeOnDelete();
            $table->timestamp('handed_over_at');
            $table->foreignId('handed_over_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('construction_cost', 14, 2)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('core_journal_entries')->nullOnDelete();
            $table->unsignedSmallInteger('dlp_months')->default(12);
            $table->date('dlp_ends_on')->nullable();
            $table->foreignId('dlp_vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->unsignedSmallInteger('floors_created')->default(0);
            $table->unsignedSmallInteger('units_created')->default(0);
            $table->unsignedSmallInteger('assets_created')->default(0);
            $table->boolean('checklist_applied')->default(false);
            $table->boolean('meters_created')->default(false);
            $table->text('notes')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['building_id', 'dlp_ends_on']);
        });

        if (Schema::hasTable('rental_complaints') && ! Schema::hasColumn('rental_complaints', 'vendor_id')) {
            Schema::table('rental_complaints', function (Blueprint $table) {
                $table->foreignId('vendor_id')->nullable()->after('assigned_to')->constrained('core_vendors')->nullOnDelete();
            });
        }

        if (Schema::hasTable('core_buildings') && ! Schema::hasColumn('core_buildings', 'dlp_ends_on')) {
            Schema::table('core_buildings', function (Blueprint $table) {
                $table->date('dlp_ends_on')->nullable()->after('handover_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('core_buildings', 'dlp_ends_on')) {
            Schema::table('core_buildings', function (Blueprint $table) {
                $table->dropColumn('dlp_ends_on');
            });
        }
        if (Schema::hasColumn('rental_complaints', 'vendor_id')) {
            Schema::table('rental_complaints', function (Blueprint $table) {
                $table->dropConstrainedForeignId('vendor_id');
            });
        }
        Schema::dropIfExists('cons_handover_log');
    }
};
