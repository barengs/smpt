<?php

namespace App\Services;

use App\Models\AcademicQuarter;
use App\Models\AcademicYear;
use App\Models\Student;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class TarbiyahSyncService
{
    /**
     * Ambil hostel_id, hostel_name, dan room_name terkini dari penempatan kamar aktif santri.
     *
     * @return array{hostel_id: ?int, hostel_name: ?string, room_name: ?string}
     */
    public static function resolveHostelAndRoom(Student $student): array
    {
        $activeRoom = DB::table('student_room_assignments as sra')
            ->join('rooms as r', 'r.id', '=', 'sra.room_id')
            ->leftJoin('hostels as h', 'h.id', '=', 'r.hostel_id')
            ->where('sra.student_id', $student->id)
            ->where('sra.is_active', true)
            ->select([
                'r.name as room_name',
                'h.id as hostel_id',
                'h.name as hostel_name',
            ])
            ->first();

        if ($activeRoom) {
            $hostelId = $activeRoom->hostel_id ? (int) $activeRoom->hostel_id : ($student->hostel_id ? (int) $student->hostel_id : null);
            $hostelName = $activeRoom->hostel_name ?: ($hostelId ? DB::table('hostels')->where('id', $hostelId)->value('name') : null);

            return [
                'hostel_id'   => $hostelId,
                'hostel_name' => $hostelName,
                'room_name'   => $activeRoom->room_name ?: null,
            ];
        }

        $hostelId = $student->hostel_id ? (int) $student->hostel_id : null;
        $hostelName = $hostelId ? DB::table('hostels')->where('id', $hostelId)->value('name') : null;

        return [
            'hostel_id'   => $hostelId,
            'hostel_name' => $hostelName,
            'room_name'   => null,
        ];
    }

    /**
     * Resolve alamat lengkap dan wilayah (desa, kecamatan, kabupaten) dari tabel indonesia_*.
     *
     * @return array{address: ?string, village_id: ?int, village: ?string, district: ?string, regency: ?string, postal_code: ?string, last_education: ?string}
     */
    public static function resolveAddressAndRegion(Student $student): array
    {
        $village = $student->village ?: null;
        $district = $student->district ?: null;
        $regency = null;

        if ($student->village_id && Schema::hasTable('indonesia_villages')) {
            $region = DB::table('indonesia_villages as v')
                ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
                ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                ->where('v.id', $student->village_id)
                ->orWhere('v.code', $student->village_id)
                ->select([
                    'v.name as village_name',
                    'd.name as district_name',
                    'c.name as regency_name',
                ])
                ->first();

            if ($region) {
                $village = $village ?: $region->village_name;
                $district = $district ?: $region->district_name;
                $regency = $region->regency_name ?: null;
            }
        }

        return [
            'address'        => $student->address ?: null,
            'village_id'     => $student->village_id ? (int) $student->village_id : null,
            'village'        => $village,
            'district'       => $district,
            'regency'        => $regency,
            'postal_code'    => $student->postal_code ?: null,
            'last_education' => $student->last_education ?: null,
        ];
    }

    /**
     * Kirim data santri aktif ke Tarbiyah secara push (service-to-service).
     */
    public static function syncStudent(Student $student): bool
    {
        $tarbiyahUrl = config('services.tarbiyah.url', 'http://127.0.0.1:8002');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($student->nis)) {
            Log::warning("TarbiyahSync: Santri ID {$student->id} tidak memiliki NIS, sinkronisasi dibatalkan.");
            return false;
        }

        try {
            $student->loadMissing('parents');
            $hostelInfo = self::resolveHostelAndRoom($student);
            $addressInfo = self::resolveAddressAndRegion($student);

            $parentName = null;
            if ($student->parents) {
                $parentName = trim("{$student->parents->first_name} {$student->parents->last_name}") ?: null;
            }

            $bornAt = null;
            if ($student->born_at) {
                $bornAt = is_string($student->born_at) 
                    ? substr($student->born_at, 0, 10) 
                    : $student->born_at->format('Y-m-d');
            }

            $response = Http::timeout(5)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept'         => 'application/json',
                'Content-Type'   => 'application/json',
            ])->post("{$tarbiyahUrl}/api/internal/students/sync", [
                'santri_id'      => $student->id,
                'parent_id'      => $student->parent_id ?: $student->parents?->nik ?: null,
                'nis'            => $student->nis,
                'period'         => $student->period ?? null,
                'program_id'     => $student->program_id ?: null,
                'hostel_id'      => $hostelInfo['hostel_id'],
                'hostel_name'    => $hostelInfo['hostel_name'],
                'room_name'      => $hostelInfo['room_name'],
                'name'           => trim("{$student->first_name} {$student->last_name}"),
                'gender'         => $student->gender ?? 'L',
                'status'         => $student->status ?? 'Aktif',
                'phone'          => $student->phone ?? null,
                'parent_name'    => $parentName,
                'parent_phone'   => $student->parents?->phone ?? $student->phone ?? null,
                'address'        => $addressInfo['address'],
                'village_id'     => $addressInfo['village_id'],
                'village'        => $addressInfo['village'],
                'district'       => $addressInfo['district'],
                'postal_code'    => $addressInfo['postal_code'],
                'last_education' => $addressInfo['last_education'],
                'nik'            => $student->nik ?? null,
                'born_in'        => $student->born_in ?? null,
                'born_at'        => $bornAt,
                'photo'          => $student->photo ?? null,
            ]);

            if ($response->successful()) {
                Log::info("TarbiyahSync: Sukses sinkronisasi santri {$student->nis} ke Tarbiyah.");
                return true;
            }

            Log::warning("TarbiyahSync: Gagal sinkronisasi santri {$student->nis}: " . $response->body());
            return false;
        } catch (\Exception $e) {
            Log::error("TarbiyahSync: Error koneksi ke Tarbiyah untuk NIS {$student->nis}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Ambil kelas aktif (current_class) secara batch dari Tarbiyah berdasarkan daftar NIS.
     * Hasil di-cache singkat per NIS agar daftar santri tetap cepat & aman jika Tarbiyah offline.
     */
    public static function fetchCurrentClasses(array $nisList): array
    {
        $nisList = array_values(array_unique(array_filter($nisList)));
        if (empty($nisList)) {
            return [];
        }

        $result = [];
        $missingNis = [];

        foreach ($nisList as $nis) {
            $cacheKey = "tarbiyah:current_class:{$nis}";
            if (Cache::has($cacheKey)) {
                $cached = Cache::get($cacheKey);
                if ($cached !== null) {
                    $result[$nis] = $cached;
                }
            } else {
                $missingNis[] = $nis;
            }
        }

        if (empty($missingNis)) {
            return $result;
        }

        $tarbiyahUrl = config('services.tarbiyah.url', 'http://127.0.0.1:8002');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        try {
            $response = Http::timeout(4)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept'         => 'application/json',
            ])->post("{$tarbiyahUrl}/api/internal/students/current-classes", [
                'nis_list' => $missingNis,
            ]);

            if ($response->successful()) {
                $fetched = $response->json('data', []);
                foreach ($missingNis as $nis) {
                    $item = $fetched[$nis] ?? null;
                    Cache::put("tarbiyah:current_class:{$nis}", $item, now()->addMinutes(5));
                    if ($item !== null) {
                        $result[$nis] = $item;
                    }
                }
            }
        } catch (\Exception $e) {
            Log::warning('TarbiyahSync: Gagal mengambil batch current_class: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Sinkronisasi master academic_quarters dari Tarbiyah (SSOT) ke SMPT.
     */
    public static function syncAcademicQuarters(): int
    {
        $tarbiyahUrl = config('services.tarbiyah.url', 'http://127.0.0.1:8002');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        try {
            $response = Http::timeout(6)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept'         => 'application/json',
            ])->get("{$tarbiyahUrl}/api/internal/academic-quarters");

            if (! $response->successful()) {
                Log::warning('TarbiyahSync: Gagal menarik academic_quarters, status ' . $response->status());
                return 0;
            }

            $quarters = $response->json('data', []);
            $synced = 0;

            foreach ($quarters as $q) {
                if (empty($q['id']) || empty($q['name'])) {
                    continue;
                }

                $academicYearId = null;
                if (! empty($q['academic_year'])) {
                    $academicYearId = AcademicYear::where('year', $q['academic_year'])->value('id');
                }
                if (! $academicYearId && ! empty($q['academic_year_id'])) {
                    $academicYearId = AcademicYear::where('id', $q['academic_year_id'])->value('id');
                }
                if (! $academicYearId) {
                    continue;
                }

                AcademicQuarter::updateOrCreate(
                    ['id' => $q['id']],
                    [
                        'academic_year_id' => $academicYearId,
                        'name'             => $q['name'],
                        'start_date'       => $q['start_date'] ?? null,
                        'end_date'         => $q['end_date'] ?? null,
                        'active'           => (bool) ($q['active'] ?? false),
                    ]
                );
                $synced++;
            }

            return $synced;
        } catch (\Exception $e) {
            Log::error('TarbiyahSync: Error sync academic_quarters: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Push daftar Tahun Akademik dari SMPT ke Tarbiyah secara otomatis.
     */
    public static function syncAcademicYears(): bool
    {
        $tarbiyahUrl = config('services.tarbiyah.url', 'http://127.0.0.1:8002');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        try {
            $years = AcademicYear::orderBy('year', 'desc')->get()->map(fn ($y) => [
                'year'        => $y->year,
                'start_date'  => $y->start_date ? (is_string($y->start_date) ? substr($y->start_date, 0, 10) : $y->start_date->format('Y-m-d')) : null,
                'end_date'    => $y->end_date ? (is_string($y->end_date) ? substr($y->end_date, 0, 10) : $y->end_date->format('Y-m-d')) : null,
                'active'      => (bool) $y->active,
                'description' => $y->description,
            ])->values()->all();

            $response = Http::timeout(5)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept'         => 'application/json',
            ])->post("{$tarbiyahUrl}/api/internal/academic-years/sync", [
                'academic_years' => $years,
            ]);

            if ($response->successful()) {
                Log::info('TarbiyahSync: Sukses push sync tahun akademik ke Tarbiyah.');
                return true;
            }

            Log::warning('TarbiyahSync: Gagal push sync tahun akademik: ' . $response->body());
            return false;
        } catch (\Exception $e) {
            Log::error('TarbiyahSync: Error push sync tahun akademik: ' . $e->getMessage());
            return false;
        }
    }
}
