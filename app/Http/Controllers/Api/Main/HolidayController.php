<?php

namespace App\Http\Controllers\Api\Main;

use App\Exports\HolidayReportExport;
use App\Http\Controllers\Controller;
use App\Models\HolidayPeriod;
use App\Models\HolidayRequirement;
use App\Models\StudentHolidayCheck;
use App\Models\StudentHolidayRequirementStatus;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class HolidayController extends Controller
{
    public function index()
    {
        $periods = HolidayPeriod::with('requirements')->orderBy('start_date', 'desc')->get();

        $countsByPeriod = StudentHolidayCheck::selectRaw('
                holiday_period_id,
                COUNT(*) as total_santri,
                SUM(CASE WHEN checkout_at IS NOT NULL THEN 1 ELSE 0 END) as checkout_count,
                SUM(CASE WHEN checkin_at IS NOT NULL THEN 1 ELSE 0 END) as checkin_count
            ')
            ->whereIn('holiday_period_id', $periods->pluck('id'))
            ->groupBy('holiday_period_id')
            ->get()
            ->keyBy('holiday_period_id');

        $periods->each(function ($period) use ($countsByPeriod) {
            $stat = $countsByPeriod->get($period->id);
            $checkout = (int) ($stat->checkout_count ?? 0);
            $checkin = (int) ($stat->checkin_count ?? 0);
            $period->total_santri = (int) ($stat->total_santri ?? 0);
            $period->checkout_count = $checkout;
            $period->checkin_count = $checkin;
            $period->not_returned_count = max(0, $checkout - $checkin);
        });

        return response()->json([
            'status' => 'success',
            'data' => $periods
        ]);
    }

    public function exportReport($id)
    {
        $period = HolidayPeriod::find($id);
        if (!$period) {
            return response()->json(['message' => 'Data tidak ditemukan'], 404);
        }

        $slug = Str::slug($period->name) ?: 'periode-libur';
        $filename = 'laporan_libur_' . $slug . '_' . date('Y-m-d_H-i-s') . '.xlsx';

        return Excel::download(new HolidayReportExport($period), $filename, \Maatwebsite\Excel\Excel::XLSX);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'description' => 'nullable|string',
            'requirements' => 'array',
            'requirements.*.name' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        return DB::transaction(function () use ($request) {
            $period = HolidayPeriod::create($request->only(['name', 'start_date', 'end_date', 'description']));

            if ($request->has('requirements')) {
                foreach ($request->requirements as $req) {
                    $period->requirements()->create([
                        'name' => $req['name'],
                        'description' => $req['description'] ?? null
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Periode libur berhasil dibuat',
                'data' => $period->load('requirements')
            ], 201);
        });
    }

    public function show($id)
    {
        $period = HolidayPeriod::with('requirements')->find($id);
        if (!$period) return response()->json(['message' => 'Data tidak ditemukan'], 404);

        return response()->json(['status' => 'success', 'data' => $period]);
    }

    public function update(Request $request, $id)
    {
        $period = HolidayPeriod::find($id);
        if (!$period) return response()->json(['message' => 'Data tidak ditemukan'], 404);

        $validator = Validator::make($request->all(), [
            'name' => 'required|string',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'status' => 'required|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        return DB::transaction(function () use ($request, $period) {
            $period->update($request->only(['name', 'start_date', 'end_date', 'description', 'status']));

            // Simple requirement sync (delete old, create new) or more complex logic
            // For now, let's keep it simple: if requirements provided, update them.
            if ($request->has('requirements')) {
                $period->requirements()->delete();
                foreach ($request->requirements as $req) {
                    $period->requirements()->create([
                        'name' => $req['name'],
                        'description' => $req['description'] ?? null
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Periode libur berhasil diperbarui',
                'data' => $period->load('requirements')
            ]);
        });
    }

    public function destroy($id)
    {
        $period = HolidayPeriod::find($id);
        if (!$period) return response()->json(['message' => 'Data tidak ditemukan'], 404);
        $period->delete();
        return response()->json(['status' => 'success', 'message' => 'Periode libur berhasil dihapus']);
    }

    public function getStudents(Request $request, $id)
    {
        $period = HolidayPeriod::with('requirements')->find($id);
        if (!$period) return response()->json(['message' => 'Data tidak ditemukan'], 404);

        // Get students with search filter
        // Status in database is 'Aktif', not 'active'
        $query = Student::where('status', 'Aktif');
        
        if ($request->has('search') && $request->search != '') {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('nis', 'like', "%{$search}%");
            });
        }

        if ($request->has('program_id') && $request->program_id != '') {
            $query->where('program_id', $request->program_id);
        }

        if ($request->has('room_id') && $request->room_id != '') {
            $query->whereHas('activeRoom', function($q) use ($request) {
                $q->where('rooms.id', $request->room_id);
            });
        }

        $perPage = $request->input('per_page', 10);
        $students = $query->paginate($perPage);

        $data = collect($students->items())->map(function ($student) use ($period) {
            $check = StudentHolidayCheck::where('holiday_period_id', $period->id)
                ->where('student_id', $student->id)
                ->first();

            $requirementStatuses = $period->requirements->map(function ($req) use ($check) {
                $status = $check ? StudentHolidayRequirementStatus::where('student_holiday_check_id', $check->id)
                    ->where('holiday_requirement_id', $req->id)
                    ->first() : null;

                return [
                    'id' => $req->id,
                    'name' => $req->name,
                    'is_met' => $status ? (bool)$status->is_met : false
                ];
            });

            return [
                'id' => $student->id,
                'name' => trim($student->first_name . ' ' . $student->last_name),
                'nis' => $student->nis,
                'check' => $check ? [
                    'id' => $check->id,
                    'checkout_at' => $check->checkout_at,
                    'checkin_at' => $check->checkin_at,
                ] : null,
                'requirements' => $requirementStatuses,
                'is_all_met' => $requirementStatuses->every(fn($r) => $r['is_met'])
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'current_page' => $students->currentPage(),
            'last_page' => $students->lastPage(),
            'total' => $students->total(),
            'per_page' => $students->perPage(),
        ]);
    }

    public function toggleRequirement(Request $request, $periodId, $studentId, $requirementId)
    {
        return DB::transaction(function () use ($periodId, $studentId, $requirementId) {
            $check = StudentHolidayCheck::firstOrCreate([
                'holiday_period_id' => $periodId,
                'student_id' => $studentId
            ]);

            $status = StudentHolidayRequirementStatus::firstOrNew([
                'student_holiday_check_id' => $check->id,
                'holiday_requirement_id' => $requirementId
            ]);

            $status->is_met = !$status->is_met;
            $status->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Status persyaratan berhasil diperbarui',
                'is_met' => $status->is_met
            ]);
        });
    }

    public function checkout(Request $request, $periodId, $studentId)
    {
        $check = StudentHolidayCheck::firstOrCreate([
            'holiday_period_id' => $periodId,
            'student_id' => $studentId
        ]);

        // Check if all requirements met
        $period = HolidayPeriod::with('requirements')->find($periodId);
        $metCount = StudentHolidayRequirementStatus::where('student_holiday_check_id', $check->id)
            ->where('is_met', true)
            ->count();

        if ($metCount < $period->requirements->count()) {
            return response()->json(['message' => 'Semua persyaratan harus terpenuhi sebelum checkout'], 400);
        }

        $check->update(['checkout_at' => now()]);

        return response()->json([
            'status' => 'success',
            'message' => 'Check-out berhasil dicatat',
            'checkout_at' => $check->checkout_at
        ]);
    }

    public function checkin(Request $request, $periodId, $studentId)
    {
        $check = StudentHolidayCheck::where('holiday_period_id', $periodId)
            ->where('student_id', $studentId)
            ->first();

        if (!$check || !$check->checkout_at) {
            return response()->json(['message' => 'Santri belum melakukan check-out'], 400);
        }

        $check->update(['checkin_at' => now()]);

        $period = HolidayPeriod::find($periodId);
        $this->recordLateReturnViolation($studentId, $period);

        return response()->json([
            'status' => 'success',
            'message' => 'Check-in berhasil dicatat',
            'checkin_at' => $check->checkin_at
        ]);
    }

    public function checkoutByNis(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nis' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        $period = HolidayPeriod::where('status', 'active')->first();
        if (!$period) {
            return response()->json(['message' => 'Tidak ada periode libur aktif'], 404);
        }

        $student = Student::where('nis', $request->nis)->first();
        if (!$student) {
            return response()->json(['message' => 'Santri dengan NIS tersebut tidak ditemukan'], 404);
        }

        $check = StudentHolidayCheck::firstOrCreate([
            'holiday_period_id' => $period->id,
            'student_id' => $student->id
        ]);

        if ($check->checkout_at) {
            return response()->json([
                'status' => 'success',
                'message' => 'Santri sudah melakukan check-out sebelumnya',
                'data' => [
                    'student' => $student,
                    'checkout_at' => $check->checkout_at
                ]
            ]);
        }

        // Check if all requirements met
        $metCount = StudentHolidayRequirementStatus::where('student_holiday_check_id', $check->id)
            ->where('is_met', true)
            ->count();

        if ($metCount < $period->requirements()->count()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Semua persyaratan harus terpenuhi sebelum checkout',
                'data' => [
                    'student' => $student,
                    'requirements_met' => $metCount,
                    'total_requirements' => $period->requirements()->count()
                ]
            ], 400);
        }

        $check->update(['checkout_at' => now()]);

        return response()->json([
            'status' => 'success',
            'message' => 'Check-out berhasil dicatat',
            'data' => [
                'student' => $student,
                'checkout_at' => $check->checkout_at
            ]
        ]);
    }

    public function checkinByNis(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nis' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        $period = HolidayPeriod::where('status', 'active')->first();
        if (!$period) {
            return response()->json(['message' => 'Tidak ada periode libur aktif'], 404);
        }

        $student = Student::where('nis', $request->nis)->first();
        if (!$student) {
            return response()->json(['message' => 'Santri dengan NIS tersebut tidak ditemukan'], 404);
        }

        $check = StudentHolidayCheck::where('holiday_period_id', $period->id)
            ->where('student_id', $student->id)
            ->first();

        if (!$check || !$check->checkout_at) {
            return response()->json(['message' => 'Santri belum melakukan check-out'], 400);
        }

        if ($check->checkin_at) {
            return response()->json([
                'status' => 'success',
                'message' => 'Santri sudah melakukan check-in sebelumnya',
                'data' => [
                    'student' => $student,
                    'checkin_at' => $check->checkin_at
                ]
            ]);
        }

        $check->update(['checkin_at' => now()]);

        $this->recordLateReturnViolation($student->id, $period);

        return response()->json([
            'status' => 'success',
            'message' => 'Check-in berhasil dicatat',
            'data' => [
                'student' => $student,
                'checkin_at' => $check->checkin_at
            ]
        ]);
    }

    private function recordLateReturnViolation($studentId, $period)
    {
        $now = now();
        $endDate = \Carbon\Carbon::parse($period->end_date)->startOfDay();
        $cutoff = $endDate->copy()->setTime(11, 30, 0);

        if ($now->lessThanOrEqualTo($cutoff)) {
            return;
        }

        $daysLate = $endDate->diffInDays($now->copy()->startOfDay());

        $academicYear = \App\Models\AcademicYear::where('active', true)->first();
        if (!$academicYear) return;

        if ($daysLate == 0) {
            $violationType = \App\Models\Violation::firstOrCreate(
                ['name' => 'Terlambat kembali dari liburan (Jam)'],
                [
                    'category_id' => 1,
                    'description' => 'Terlambat kembali dari liburan melewati batas waktu pukul 11:30 di hari yang sama.',
                    'point' => 10,
                    'is_active' => true
                ]
            );

            \App\Models\StudentViolation::create([
                'student_id' => $studentId,
                'violation_id' => $violationType->id,
                'academic_year_id' => $academicYear->id,
                'violation_date' => $now->toDateString(),
                'violation_time' => $now->toTimeString(),
                'location' => 'Pesantren',
                'description' => "Kembali dari liburan '{$period->name}' pada pukul " . $now->format('H:i') . " (Batas 11:30).",
                'reported_by' => auth()->id() ?? 1,
                'status' => 'pending'
            ]);
        } else {
            $violationType = \App\Models\Violation::firstOrCreate(
                ['name' => 'Terlambat kembali dari liburan (Hari)'],
                [
                    'category_id' => 2,
                    'description' => 'Terlambat kembali dari liburan melebihi tanggal yang ditentukan.',
                    'point' => 40,
                    'is_active' => true
                ]
            );

            for ($i = 1; $i <= $daysLate; $i++) {
                $lateDate = $endDate->copy()->addDays($i);
                
                \App\Models\StudentViolation::create([
                    'student_id' => $studentId,
                    'violation_id' => $violationType->id,
                    'academic_year_id' => $academicYear->id,
                    'violation_date' => $lateDate->toDateString(),
                    'violation_time' => '00:00:00',
                    'location' => 'Pesantren',
                    'description' => "Keterlambatan kembali dari liburan '{$period->name}' (Hari ke-{$i}).",
                    'reported_by' => auth()->id() ?? 1,
                    'status' => 'pending'
                ]);
            }
        }
    }
}
