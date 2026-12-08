<?php

namespace App\Console\Commands;

use App\Services\LateLeaveViolationService;
use Illuminate\Console\Command;

class CheckOverdueLeavesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leaves:check-overdue';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Periksa santri yang melewati batas izin kembali dan catat pelanggaran secara otomatis';

    /**
     * Execute the console command.
     */
    public function handle(LateLeaveViolationService $service): int
    {
        $summary = $service->processOverdueLeaves();

        $this->info(sprintf(
            'Selesai: %d izin diubah ke overdue, %d pelanggaran baru dicatat, %d pelanggaran diperbarui.',
            $summary['overdue_updated'],
            $summary['violations_created'],
            $summary['violations_updated']
        ));

        return self::SUCCESS;
    }
}
