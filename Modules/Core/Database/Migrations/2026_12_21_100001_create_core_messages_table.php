<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every SMS we try to send: one row, whatever the outcome.
        Schema::create('core_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->string('channel', 15)->default('sms');
            $table->string('event', 40);                       // bill_issued, payment_received, bill_due_soon, bill_overdue, manual ...
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->string('ref_type', 30)->nullable();        // bill, payment, lease ...
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->text('body');
            $table->string('status', 10)->default('queued');   // queued | sent | failed | skipped
            $table->string('provider', 30)->nullable();
            $table->string('provider_ref', 100)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['building_id', 'created_at']);
            $table->index(['event', 'ref_type', 'ref_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_messages');
    }
};
