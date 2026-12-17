<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A unit is residential, commercial or mixed; commercial units carry a few shop / office details. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_units', function (Blueprint $table) {
            $table->string('category', 12)->default('residential')->after('unit_no');   // residential | commercial | mixed
            $table->string('business_use', 60)->nullable()->after('type');                // shop, restaurant, clinic, office ...
            $table->decimal('frontage_ft', 8, 2)->nullable()->after('size_sqft');         // width facing the road
            $table->decimal('power_load_kw', 8, 2)->nullable()->after('frontage_ft');

            $table->index(['building_id', 'category']);
        });

        DB::table('rental_units')->whereIn('type', ['shop', 'office', 'godown'])->update(['category' => 'commercial']);
    }

    public function down(): void
    {
        Schema::table('rental_units', function (Blueprint $table) {
            $table->dropIndex(['building_id', 'category']);
            $table->dropColumn(['category', 'business_use', 'frontage_ft', 'power_load_kw']);
        });
    }
};
