<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A tenant is residential, commercial or mixed; commercial tenants carry their business details. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_tenants', function (Blueprint $table) {
            $table->string('category', 12)->default('residential')->after('name');   // residential | commercial | mixed
            $table->string('business_name', 150)->nullable()->after('type');
            $table->string('business_type', 100)->nullable()->after('business_name');  // what the business does
            $table->string('authorized_person', 150)->nullable()->after('business_type');
            $table->string('designation', 100)->nullable()->after('authorized_person');

            $table->index('category');
        });

        DB::table('rental_tenants')->whereIn('type', ['corporate', 'business'])->update(['category' => 'commercial']);
    }

    public function down(): void
    {
        Schema::table('rental_tenants', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn(['category', 'business_name', 'business_type', 'authorized_person', 'designation']);
        });
    }
};
