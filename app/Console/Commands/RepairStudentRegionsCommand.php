<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\RegionResolverService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairStudentRegionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'students:repair-regions {--dry-run : Tampilkan jumlah data yang akan diperbaiki tanpa mengubah database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Perbaiki village_id, desa, dan kecamatan santri yang korup (misal default village_id=1 Aceh Selatan)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! RegionResolverService::hasRegionTables()) {
            $this->error('Tabel referensi wilayah (indonesia_villages/districts/cities) tidak tersedia.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $scanned = 0;
        $repaired = 0;

        Student::query()
            ->select(['id', 'village_id', 'village', 'district', 'nik', 'address'])
            ->chunkById(200, function ($students) use ($dryRun, &$scanned, &$repaired) {
                foreach ($students as $student) {
                    $scanned++;

                    $resolved = RegionResolverService::resolve(
                        $student->village_id,
                        $student->village,
                        $student->district,
                        $student->nik,
                        null,
                        $student->address
                    );

                    $updates = [];

                    $origVillageId = ($student->village_id !== null && trim((string) $student->village_id) !== '')
                        ? (int) $student->village_id
                        : null;
                    if (! $resolved['is_village_id_valid'] && $origVillageId !== $resolved['village_id']) {
                        $updates['village_id'] = $resolved['village_id'];
                    }

                    $origVillage = ($student->village !== null && trim($student->village) !== '' && trim($student->village) !== '-')
                        ? trim($student->village)
                        : null;
                    if ($origVillage !== $resolved['village']) {
                        $updates['village'] = $resolved['village'];
                    }

                    $origDistrict = ($student->district !== null && trim($student->district) !== '' && trim($student->district) !== '-')
                        ? trim($student->district)
                        : null;
                    if ($origDistrict !== $resolved['district']) {
                        $updates['district'] = $resolved['district'];
                    }

                    if (! empty($updates)) {
                        $repaired++;
                        if (! $dryRun) {
                            DB::table('students')
                                ->where('id', $student->id)
                                ->update($updates);
                        }
                    }
                }
            });

        if ($dryRun) {
            $this->info("[DRY RUN] Diperiksa: {$scanned} santri. Akan diperbaiki: {$repaired} santri.");
        } else {
            $this->info("Selesai. Diperiksa: {$scanned} santri. Diperbaiki: {$repaired} santri.");
        }

        return self::SUCCESS;
    }
}
