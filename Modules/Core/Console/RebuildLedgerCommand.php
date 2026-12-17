<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\JournalLine;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Services\LedgerService;

class RebuildLedgerCommand extends Command
{
    protected $signature = 'ledger:rebuild {--fresh : first delete every automatic entry, then post everything again} {--force : allow --fresh even though bank lines were already matched to a statement}';

    protected $description = 'Post bills, receipts, expenses ... that are not in the books yet (use --fresh to start the automatic entries over). Manual journals are never touched.';

    public function handle(LedgerRegistry $registry, LedgerService $ledger): int
    {
        if (! $ledger->enabled()) {
            $this->warn('The ledger is switched off (LEDGER_ENABLED=false).');

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            if (! $this->option('force') && JournalLine::query()->whereNotNull('reconciliation_id')->exists()) {
                $this->error('Some bank lines are already matched to a bank statement. Starting over would lose that. Use --force only if you are sure.');

                return self::FAILURE;
            }
            DB::transaction(function () {
                // mirrors of manual entries have no source, so only what the program posted itself goes
                JournalEntry::query()->whereNotNull('source_type')->update(['reverses_id' => null, 'reversed_by_id' => null]);
                JournalEntry::query()->whereNotNull('source_type')->delete();
            });
            $this->info('Automatic entries removed.');
        }

        $before = JournalEntry::query()->count();

        // an old record belongs on its own date, even when that month has been closed since
        $ledger->withoutClose(function () use ($registry) {
            foreach ($registry->sources() as $type => $source) {
                $n = 0;
                $source['model']::query()->orderBy((new $source['model'])->getKeyName())->chunkById(200, function ($records) use ($registry, $type, &$n) {
                    foreach ($records as $record) {
                        $registry->sync($type, $record);
                        $n++;
                    }
                });
                $this->line(str_pad($type, 14)." $n record(s) looked at");
            }
        });

        $this->info('Done. '.(JournalEntry::query()->count() - $before).' entries posted.');

        return self::SUCCESS;
    }
}
