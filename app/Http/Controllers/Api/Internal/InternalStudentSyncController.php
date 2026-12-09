<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Models\Program;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Services\TarbiyahSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InternalStudentSyncController extends Controller
{
    /**
     * Endpoint untuk Tarbiyah menarik (pull) daftar seluruh santri aktif dari SMPT.
     * Dipanggil dengan header X-Internal-Key.
     */
    public function getActiveStudents(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $query = Student::with(['parents', 'hostel:id,name'])
            ->where('status', 'Aktif')
            ->whereNotNull('nis');

        if ($request->filled('since')) {
            $query->where('updated_at', '>=', $request->input('since'));
        }

        $studentModels = $query->get();

        $activeRoomsByStudent = DB::table('student_room_assignments as sra')
            ->join('rooms as r', 'r.id', '=', 'sra.room_id')
            ->leftJoin('hostels as h', 'h.id', '=', 'r.hostel_id')
            ->whereIn('sra.student_id', $studentModels->pluck('id')->all())
            ->where('sra.is_active', true)
            ->select([
                'sra.student_id',
                'r.name as room_name',
                'h.id as hostel_id',
                'h.name as hostel_name',
            ])
            ->get()
            ->keyBy('student_id');

        $hostelsById = DB::table('hostels')->pluck('name', 'id');

        $regionsByVillageId = [];
        $villageIds = $studentModels->pluck('village_id')->filter()->unique()->values()->all();
        if (! empty($villageIds) && Schema::hasTable('indonesia_villages')) {
            $regionRows = DB::table('indonesia_villages as v')
                ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
                ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                ->whereIn('v.id', $villageIds)
                ->orWhereIn('v.code', $villageIds)
                ->select([
                    'v.id as village_pk',
                    'v.code as village_code',
                    'v.name as village_name',
                    'd.name as district_name',
                    'c.name as regency_name',
                ])
                ->get();

            foreach ($regionRows as $row) {
                $regionsByVillageId[$row->village_pk] = $row;
                if (! empty($row->village_code)) {
                    $regionsByVillageId[$row->village_code] = $row;
                }
            }
        }

        $students = $studentModels->map(function ($s) use ($activeRoomsByStudent, $hostelsById, $regionsByVillageId) {
            $parentName = null;
            if ($s->parents) {
                $parentName = trim("{$s->parents->first_name} {$s->parents->last_name}") ?: null;
            }

            $activeRoom = $activeRoomsByStudent->get($s->id);
            $hostelId = $activeRoom?->hostel_id ?: ($s->hostel_id ?: null);
            $hostelName = $activeRoom?->hostel_name ?: ($hostelId ? ($hostelsById->get($hostelId) ?: $s->hostel?->name) : null);
            $roomName = $activeRoom?->room_name ?: null;

            $region = $s->village_id ? ($regionsByVillageId[$s->village_id] ?? null) : null;
            $villageName = $s->village ?: ($region?->village_name ?: null);
            $districtName = $s->district ?: ($region?->district_name ?: null);
            $regencyName = $region?->regency_name ?: null;

            return [
                'santri_id'      => $s->id,
                'parent_id'      => $s->parent_id ?: $s->parents?->nik ?: null,
                'kk'             => $s->kk ?? $s->parents?->kk ?? null,
                'nis'            => $s->nis,
                'period'         => $s->period, // Angkatan (tahun Hijriah, mis. 1445-1446)
                'program_id'     => $s->program_id ?: null,
                'hostel_id'      => $hostelId,
                'hostel_name'    => $hostelName,
                'room_name'      => $roomName,
                'nik'            => $s->nik,
                'name'           => trim("{$s->first_name} {$s->last_name}"),
                'gender'         => $s->gender ?? 'L',
                'status'         => 'aktif',
                'phone'          => $s->phone ?? null,
                'parent_name'    => $parentName,
                'parent_phone'   => $s->parents?->phone ?? $s->phone ?? null,
                'address'        => $s->address,
                'village_id'     => $s->village_id ?: null,
                'village'        => $villageName,
                'district'       => $districtName,
                'regency'        => $regencyName,
                'postal_code'    => $s->postal_code ?? null,
                'last_education' => $s->last_education ?? null,
                'born_in'        => $s->born_in,
                'born_at'        => $s->born_at ? (is_string($s->born_at) ? substr($s->born_at, 0, 10) : $s->born_at->format('Y-m-d')) : null,
                'photo'          => $s->photo,
            ];
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Data santri aktif berhasil diambil',
            'total'   => $students->count(),
            'data'    => $students,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah mengambil informasi asrama dan kamar aktif seorang santri.
     * Dipanggil dengan header X-Internal-Key berdasarkan nis atau santri_id.
     */
    public function getStudentHostelInfo(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $nis = $request->query('nis');
        $santriId = $request->query('santri_id');

        $student = null;
        if (!empty($nis)) {
            $student = Student::where('nis', $nis)->first();
        }
        if (!$student && !empty($santriId)) {
            $student = Student::find($santriId);
        }

        if (!$student) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Santri tidak ditemukan',
            ], 404);
        }

        $student->loadMissing('parents');
        $hostelInfo = TarbiyahSyncService::resolveHostelAndRoom($student);
        $addressInfo = TarbiyahSyncService::resolveAddressAndRegion($student);

        return response()->json([
            'status' => 'success',
            'data'   => [
                'santri_id'      => $student->id,
                'nis'            => $student->nis,
                'hostel_id'      => $hostelInfo['hostel_id'],
                'hostel_name'    => $hostelInfo['hostel_name'],
                'room_name'      => $hostelInfo['room_name'],
                'address'        => $addressInfo['address'],
                'village_id'     => $addressInfo['village_id'],
                'village'        => $addressInfo['village'],
                'district'       => $addressInfo['district'],
                'regency'        => $addressInfo['regency'],
                'postal_code'    => $addressInfo['postal_code'],
                'last_education' => $addressInfo['last_education'],
                'phone'          => $student->phone ?: $student->parents?->phone ?: null,
            ],
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah menarik master Program Pesantren (Tibyan, Kubar, dll) dari SMPT.
     * Dipanggil dengan header X-Internal-Key.
     */
    public function getPrograms(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $programs = Program::all(['id', 'name', 'description']);

        return response()->json([
            'status'  => 'success',
            'message' => 'Data program pesantren berhasil diambil',
            'data'    => $programs,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah menarik master Tahun Akademik dari SMPT.
     * Dipanggil dengan header X-Internal-Key.
     */
    public function getAcademicYears(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $years = \App\Models\AcademicYear::orderBy('year', 'desc')->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Data tahun akademik berhasil diambil',
            'data'    => $years,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah menarik (pull) daftar staf dengan role guru/asatidz/walikelas dari SMPT.
     * Dipanggil dengan header X-Internal-Key.
     */
    public function getTeachers(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $staffList = Staff::with(['user.roles'])
            ->whereHas('user.roles', function ($query) {
                $query->whereIn('name', ['guru', 'asatidz', 'walikelas']);
            })
            ->orderBy('first_name')
            ->get()
            ->map(function ($s) {
                $rawGender = strtoupper(trim($s->gender ?? 'L'));
                $gender = ($rawGender === 'P' || $rawGender === 'PEREMPUAN') ? 'P' : 'L';

                $photo = $s->photo;
                $photoUrl = null;
                if (!empty($photo)) {
                    if (preg_match('/^(https?:\/\/|data:)/i', $photo)) {
                        $photoUrl = $photo;
                    } elseif (str_starts_with(ltrim($photo, '/'), 'uploads/')) {
                        $photoUrl = 'https://api.tamjid.or.id/storage/' . ltrim($photo, '/');
                    } else {
                        $photoUrl = 'https://api.tamjid.or.id/storage/uploads/logos/large/' . ltrim($photo, '/');
                    }
                }

                return [
                    'staff_id'  => $s->id,
                    'nip'       => $s->nip ?: $s->code ?: null,
                    'name'      => trim("{$s->first_name} {$s->last_name}"),
                    'gender'    => $gender,
                    'phone'     => $s->phone,
                    'email'     => $s->email ?: $s->user?->email,
                    'photo'     => $s->photo,
                    'photo_url' => $photoUrl,
                    'status'    => 'tetap',
                    'is_active' => strtolower($s->status ?? 'aktif') === 'aktif',
                    'roles'     => $s->user?->roles->pluck('name')->values() ?? [],
                ];
            });

        return response()->json([
            'status'  => 'success',
            'message' => 'Data guru/staf berhasil diambil',
            'total'   => $staffList->count(),
            'data'    => $staffList,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah mengambil info & foto staf spesifik (berdasarkan staff_id, nip, atau code).
     */
    public function getStaffPhoto(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $staffId = $request->query('staff_id');
        $nip = $request->query('nip');

        $staff = null;
        if ($staffId) {
            $staff = Staff::find($staffId);
        }
        if (!$staff && $nip) {
            $staff = Staff::where('nip', $nip)->orWhere('code', $nip)->first();
        }

        if (!$staff) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Staff tidak ditemukan',
            ], 404);
        }

        $photo = $staff->photo;
        $photoUrl = null;
        if (!empty($photo)) {
            if (preg_match('/^(https?:\/\/|data:)/i', $photo)) {
                $photoUrl = $photo;
            } elseif (str_starts_with(ltrim($photo, '/'), 'uploads/')) {
                $photoUrl = 'https://api.tamjid.or.id/storage/' . ltrim($photo, '/');
            } else {
                $photoUrl = 'https://api.tamjid.or.id/storage/uploads/logos/large/' . ltrim($photo, '/');
            }
        }

        return response()->json([
            'status'    => 'success',
            'staff_id'  => $staff->id,
            'nip'       => $staff->nip ?: $staff->code,
            'name'      => trim("{$staff->first_name} {$staff->last_name}"),
            'photo'     => $photo,
            'photo_url' => $photoUrl,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah menarik riwayat penempatan kelas lama dari SMPT
     * (jika tabel student_classes & class_groups masih tersedia di database SMPT).
     */
    public function getLegacyStudentClasses(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        if (! Schema::hasTable('student_classes') || ! Schema::hasTable('class_groups')) {
            return response()->json([
                'status'  => 'success',
                'message' => 'Tabel kelas lama (student_classes/class_groups) sudah dihapus dari SMPT.',
                'total'   => 0,
                'data'    => [],
            ], 200);
        }

        $rows = DB::table('student_classes as sc')
            ->join('students as s', 's.id', '=', 'sc.student_id')
            ->join('class_groups as cg', 'cg.id', '=', 'sc.class_group_id')
            ->leftJoin('academic_years as ay', 'ay.id', '=', 'sc.academic_year_id')
            ->whereNotNull('s.nis')
            ->select([
                's.nis',
                'cg.name as class_group_name',
                'ay.year as academic_year',
                'sc.approval_status',
                'sc.created_at',
            ])
            ->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Data penempatan kelas lama berhasil diambil',
            'total'   => $rows->count(),
            'data'    => $rows,
        ], 200);
    }

    /**
     * Endpoint untuk Tarbiyah menarik daftar santri yang sedang izin (status disetujui/aktif)
     * dan belum melaporkan kepulangan ke pondok.
     */
    public function getActiveLeaves(Request $request)
    {
        $incomingKey = $request->header('X-Internal-Key');
        $expectedKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        if (empty($incomingKey) || $incomingKey !== $expectedKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid Internal API Key.',
            ], 401);
        }

        $leaves = StudentLeave::with(['student:id,first_name,last_name,nis', 'leaveType:id,name'])
            ->whereIn('status', ['approved', 'active', 'overdue'])
            ->whereNull('actual_return_date')
            ->orderByDesc('approved_at')
            ->orderByDesc('start_date')
            ->limit(50)
            ->get()
            ->map(function (StudentLeave $leave) {
                $studentName = $leave->student
                    ? trim("{$leave->student->first_name} {$leave->student->last_name}")
                    : '-';

                return [
                    'id'                   => $leave->id,
                    'leave_number'         => $leave->leave_number,
                    'student_id'           => $leave->student_id,
                    'nis'                  => $leave->student?->nis,
                    'student_name'         => $studentName,
                    'leave_type'           => $leave->leaveType?->name ?? 'Izin',
                    'reason'               => $leave->reason,
                    'destination'          => $leave->destination,
                    'start_date'           => $leave->start_date?->format('Y-m-d'),
                    'end_date'             => $leave->end_date?->format('Y-m-d'),
                    'expected_return_date' => $leave->expected_return_date?->format('Y-m-d'),
                    'duration_days'        => $leave->duration_days,
                    'status'               => $leave->status,
                    'is_overdue'           => $leave->isOverdue(),
                    'approved_at'          => $leave->approved_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'data'   => $leaves,
        ], 200);
    }
}
