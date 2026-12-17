<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One counter per series AND period. Before, a document dated in another year (a back-dated receipt, a journal entry
 * for last December) sent the single counter back to zero and the numbers started to repeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_number_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_id')->constrained('core_number_series')->cascadeOnDelete();
            $table->string('period', 10)->default('');   // '' = the series never resets
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['series_id', 'period']);
        });

        // what has been issued so far carries over
        foreach (DB::table('core_number_series')->get() as $s) {
            DB::table('core_number_counters')->insert([
                'series_id' => $s->id, 'period' => $s->current_period ?? '', 'last_number' => $s->last_number,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('core_number_counters');
    }
};