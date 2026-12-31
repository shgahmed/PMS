<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A lease can have one monthly bill and one advance bill in the same month. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rental_bills', 'bill_kind')) {
            Schema::table('rental_bills', function (Blueprint $table) {
                $table->string('bill_kind', 15)->default('monthly')->after('billing_month');
            });
        }

        Schema::table('rental_bills', function (Blueprint $table) {
            // MySQL uses the old unique key for the lease foreign key, so lease_id needs its own index first.
            $table->index('lease_id');
        });

        Schema::table('rental_bills', function (Blueprint $table) {
            $table->dropUnique(['lease_id', 'billing_month']);
            $table->unique(['lease_id', 'billing_month', 'bill_kind']);
        });
    }

    public function down(): void
    {
        Schema::table('rental_bills', function (Blueprint $table) {
            $table->dropUnique(['lease_id', 'billing_month', 'bill_kind']);
            $table->unique(['lease_id', 'billing_month']);
            $table->dropIndex(['lease_id']);
            $table->dropColumn('bill_kind');
        });
    }
};
