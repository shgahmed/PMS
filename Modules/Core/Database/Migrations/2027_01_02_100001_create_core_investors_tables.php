<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People who own a part of a building and want to see how it does.
        Schema::create('core_investors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();   // the login for the portal
            $table->boolean('email_statements')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('note', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('core_investor_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investor_id')->constrained('core_investors')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('core_buildings')->cascadeOnDelete();
            $table->decimal('share_percent', 5, 2);
            $table->timestamps();

            $table->unique(['investor_id', 'building_id']);
        });

        // One monthly statement is mailed once, however often the job runs.
        Schema::create('core_investor_mails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investor_id')->constrained('core_investors')->cascadeOnDelete();
            $table->string('period', 7);                       // 2027-01
            $table->string('sent_to', 150);
            $table->timestamp('sent_at');

            $table->unique(['investor_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_investor_mails');
        Schema::dropIfExists('core_investor_shares');
        Schema::dropIfExists('core_investors');
    }
};