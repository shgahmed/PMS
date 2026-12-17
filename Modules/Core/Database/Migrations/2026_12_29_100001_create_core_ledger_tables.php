<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chart of accounts. "system_key" is how the program finds its own accounts (cash, rent income ...).
        Schema::create('core_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('name_bn', 150)->nullable();
            $table->string('type', 10);                                  // asset | liability | equity | income | expense
            $table->string('group', 60)->nullable();                     // e.g. Current assets
            $table->string('system_key', 40)->nullable()->unique();
            $table->foreignId('expense_category_id')->nullable()->constrained('core_expense_categories')->nullOnDelete();
            $table->boolean('is_system')->default(false);                // cannot be deleted or change type
            $table->boolean('is_active')->default(true);
            $table->string('description', 250)->nullable();
            $table->timestamps();
        });

        // One balanced entry per event. Entries are never edited: a wrong one is reversed by a mirror entry.
        Schema::create('core_journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('entry_no', 30)->unique();
            $table->date('date');
            $table->string('memo', 250)->nullable();
            $table->string('kind', 10)->default('auto');                 // auto | manual | reversal | opening
            $table->string('source_type', 30)->nullable();               // bill | payment | expense ...
            $table->unsignedBigInteger('source_id')->nullable();
            $table->char('signature', 40)->nullable();                   // what the source looked like when posted
            $table->foreignId('reverses_id')->nullable()->constrained('core_journal_entries')->nullOnDelete();
            $table->foreignId('reversed_by_id')->nullable()->constrained('core_journal_entries')->nullOnDelete();
            $table->date('original_date')->nullable();                   // when the books were closed, the date it really belongs to
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['source_type', 'source_id']);
            $table->index('date');
        });

        Schema::create('core_journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('core_journal_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('core_accounts');
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->string('memo', 250)->nullable();

            $table->index(['account_id', 'entry_id']);
            $table->index('building_id');
        });

        // "Books are closed up to this date." Each row is a decision; the latest one counts, so reopening = a row with an earlier date.
        Schema::create('core_ledger_closes', function (Blueprint $table) {
            $table->id();
            $table->date('closed_through')->nullable();                  // null = nothing is closed
            $table->string('note', 250)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_ledger_closes');
        Schema::dropIfExists('core_journal_lines');
        Schema::dropIfExists('core_journal_entries');
        Schema::dropIfExists('core_accounts');
    }
};
