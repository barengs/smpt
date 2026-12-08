<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\StudentLeave;
use App\Models\StudentViolation;
use App\Models\Violation;
use App\Models\ViolationCategory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LateLeaveViolationService
{
    /**
     * Hitung keterlambatan santri berdasarkan expected_return_date (atau end_date jika null).
     *
     * @return array{is_late: bool, late_days: int, deadline: ?Carbon}
     */
    public function calculateLateness(StudentLeave $leave, ?Carbon $referenceDate = null): array
    {
        $rawDeadline = $leave->expected_return_date ?? $leave->end_date;
        if (!$rawDeadline) {
            return [
                'is_late' => false,
                'late_days' => 0,
                'deadline' => null,
            ];
        }

        $deadline = Carbon::parse($rawDeadline)->startOfDay();
        $ref = ($referenceDate ? $referenceDate->copy() : Carbon::today())->startOfDay();

        $isLate = $ref->gt($deadline);
        $lateDays = $isLate ? (int) $deadline->diffInDays($ref) : 0;

        return [
            'is_late' => $isLate,
            'late_days' => $lateDays,
            'deadline' => $deadline,
        ];
    }

    /**
     * Cari master pelanggaran aktif untuk keterlambatan kembali dari izin,
     * atau buat default jika belum tersedia di master pelanggaran.
     */
    public function resolveLateReturnViolation(): Violation
    {
        $existing = Violation::where('is_active', true)
            ->whereRaw('LOWER(name) LIKE ?', ['%terlambat%'])
            ->whereRaw('LOWER(name) LIKE ?', ['%izin%'])
            ->first();

        if ($existing) {
            return $existing;
        }

        $category = ViolationCategory::where('is_active', true)
            ->where('severity_level', 2)
            ->first()
            ?? ViolationCategory::where('is_active', true)->first();

        if (!$category) {
            $category = ViolationCategory::create([
                'name' => 'Pelanggaran Sedang',
                'description' => 'Pelanggaran yang memerlukan perhatian khusus',
                'severity_level' => 2,
                'is_active' => true,
            ]);
        }

        return Violation::create([
            'category_id' => $category->id,
            'name' => 'Terlambat kembali dari izin',
            'description' => 'Santri kembali melebihi batas waktu izin yang telah diberikan',
            'point' => 15,
            'is_active' => true,
        ]);
    }

    /**
     * Catat atau perbarui pelanggaran keterlambatan kembali dari izin secara idempoten.
     *
     * @return array{violation: StudentViolation, created: bool}
     */
    public function recordLateReturnViolation(
        StudentLeave $leave,
        int $lateDays,
        Carbon $violationDate,
        ?string $violationTime = null,
        ?int $reportedBy = null,
        ?string $reportNotes = null,
        bool $isStillAbsent = false
    ): array {
        $leave->loadMissing('leaveType');

        $violationMaster = $this->resolveLateReturnViolation();
        $academicYearId = $leave->academic_year_id ?? AcademicYear::where('active', true)->value('id');
        $resolvedReportedBy = $reportedBy ?? Auth::user()?->staff?->id ?? $leave->approved_by;

        $normalizedTime = null;
        if (!empty($violationTime)) {
            $normalizedTime = Carbon::parse($violationTime)->format('H:i');
        }

        $rawDeadline = $leave->expected_return_date ?? $leave->end_date;
        $deadlineFormatted = $rawDeadline ? Carbon::parse($rawDeadline)->format('d/m/Y') : '-';

        if ($isStillAbsent) {
            $description = "Santri belum kembali dari izin ({$leave->leave_number}) dan terlambat {$lateDays} hari sejak batas kembali {$deadlineFormatted}.";
        } else {
            $description = "Santri terlambat kembali dari izin ({$leave->leave_number}) selama {$lateDays} hari. Batas kembali: {$deadlineFormatted}, kembali aktual: {$violationDate->format('d/m/Y')}.";
        }

        $noteParts = array_filter([
            $leave->leaveType?->name ? 'Jenis Izin: ' . $leave->leaveType->name : null,
            $leave->reason ? 'Alasan Izin: ' . $leave->reason : null,
            !empty($reportNotes) ? 'Catatan Laporan: ' . $reportNotes : null,
        ]);
        $notes = implode(' | ', $noteParts);

        $existing = StudentViolation::where('student_leave_id', $leave->id)->first();

        if ($existing) {
            $updatePayload = [
                'description' => $description,
                'notes' => $notes,
            ];

            if ($existing->reported_by === null && $resolvedReportedBy !== null) {
                $updatePayload['reported_by'] = $resolvedReportedBy;
            }

            if ($existing->violation_time === null && $normalizedTime !== null) {
                $updatePayload['violation_time'] = $normalizedTime;
            }

            if (!$isStillAbsent && $existing->status === 'pending') {
                $updatePayload['violation_date'] = $violationDate->toDateString();
                if ($normalizedTime !== null) {
                    $updatePayload['violation_time'] = $normalizedTime;
                }
            }

            $existing->update($updatePayload);

            return [
                'violation' => $existing->fresh(),
                'created' => false,
            ];
        }

        $studentViolation = StudentViolation::create([
            'student_id' => $leave->student_id,
            'violation_id' => $violationMaster->id,
            'student_leave_id' => $leave->id,
            'academic_year_id' => $academicYearId,
            'violation_date' => $violationDate->toDateString(),
            'violation_time' => $normalizedTime,
            'location' => 'Pesantren (Otomatis dari Perizinan)',
            'description' => $description,
            'reported_by' => $resolvedReportedBy,
            'status' => 'pending',
            'notes' => $notes,
        ]);

        $leave->logActivity(
            'penalty_assigned',
            $resolvedReportedBy,
            null,
            "Pelanggaran otomatis dicatat: terlambat kembali {$lateDays} hari",
            [
                'student_violation_id' => $studentViolation->id,
                'late_days' => $lateDays,
                'is_still_absent' => $isStillAbsent,
            ]
        );

        return [
            'violation' => $studentViolation,
            'created' => true,
        ];
    }

    /**
     * Periksa semua izin yang melewati batas waktu kembali tanpa laporan kepulangan,
     * perbarui statusnya menjadi overdue, dan catat pelanggaran otomatis.
     *
     * @return array{overdue_updated: int, violations_created: int, violations_updated: int}
     */
    public function processOverdueLeaves(?Carbon $asOfDate = null): array
    {
        $today = ($asOfDate ? $asOfDate->copy() : Carbon::today())->startOfDay();

        $overdueLeaves = StudentLeave::with(['leaveType', 'report'])
            ->whereIn('status', ['approved', 'active', 'overdue'])
            ->whereDoesntHave('report')
            ->whereNotNull('expected_return_date')
            ->whereDate('expected_return_date', '<', $today->toDateString())
            ->get();

        $overdueUpdated = 0;
        $violationsCreated = 0;
        $violationsUpdated = 0;

        foreach ($overdueLeaves as $leave) {
            DB::transaction(function () use ($leave, $today, &$overdueUpdated, &$violationsCreated, &$violationsUpdated) {
                if ($leave->status !== 'overdue' || !$leave->has_penalty) {
                    $leave->update([
                        'status' => 'overdue',
                        'has_penalty' => true,
                    ]);
                    $overdueUpdated++;
                }

                $lateness = $this->calculateLateness($leave, $today);
                if ($lateness['is_late'] && $lateness['late_days'] > 0) {
                    $result = $this->recordLateReturnViolation(
                        $leave,
                        $lateness['late_days'],
                        $today,
                        null,
                        null,
                        null,
                        true
                    );

                    if ($result['created']) {
                        $violationsCreated++;
                    } else {
                        $violationsUpdated++;
                    }
                }
            });
        }

        return [
            'overdue_updated' => $overdueUpdated,
            'violations_created' => $violationsCreated,
            'violations_updated' => $violationsUpdated,
        ];
    }
}
