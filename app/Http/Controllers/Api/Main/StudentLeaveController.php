<?php

namespace App\Http\Controllers\Api\Main;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStudentLeaveRequest;
use App\Http\Requests\UpdateStudentLeaveRequest;
use App\Http\Requests\StoreLeaveReportRequest;
use App\Http\Resources\StudentLeaveResource;
use App\Models\StudentLeave;
use App\Models\StudentLeaveReport;
use App\Models\StudentLeavePenalty;
use App\Models\StudentLeaveApproval;
use App\Models\StudentLeaveActivity;
use App\Models\AcademicYear;
use App\Exports\StudentLeavesReportExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;
use Exception;
use App\Services\DataScopeService;
use App\Services\LateLeaveViolationService;

class StudentLeaveController extends Controller
{
    /**
     * List student leaves with filters
     *
     * Query params:
     * - leave_number: string (optional)
     * - student_id: integer (optional)
     * - leave_type_id: integer (optional)
     * - status: enum(pending,approved,rejected,active,completed,overdue,cancelled) (optional)
     * - academic_year_id: integer (optional)
     * - start_date: date (optional)
     * - end_date: date (optional)
     * - per_page: integer (optional, default 15)
     */
    public function index(Request $request)
    {
        try {
            $query = StudentLeave::with([
                'student:id,first_name,last_name,nis,born_in,born_at,address,village,district,hostel_id,parent_id',
                'student.hostel:id,name',
                'student.parents:id,nik,first_name,last_name',
                'student.activeRoom:id,name',
                'leaveType',
                'academicYear',
                'approver:id,first_name,last_name',
                'creator:id,first_name,last_name',
                'approvals.approver:id,first_name,last_name',
                'report',
                'penalties'
            ]);

            // Scope: filter izin berdasarkan program santri
            $programIds = DataScopeService::getProgramIds(Auth::user());
            DataScopeService::applyStudentProgramScope($query, $programIds);

            if ($request->has('leave_number')) {
                $query->where('leave_number', 'LIKE', '%' . $request->leave_number . '%');
            }

            if ($request->has('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->has('leave_type_id')) {
                $query->where('leave_type_id', $request->leave_type_id);
            }

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('academic_year_id')) {
                $query->where('academic_year_id', $request->academic_year_id);
            }

            if ($request->has('start_date')) {
                $query->where('start_date', '>=', $request->start_date);
            }

            if ($request->has('end_date')) {
                $query->where('end_date', '<=', $request->end_date);
            }

            $perPage = $request->input('per_page', 15);
            $leaves = $query->orderByDesc('created_at')->paginate($perPage);

            return StudentLeaveResource::collection($leaves);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create a new leave request
     *
     * Automatically generates a unique leave number in Hijri format: SIZYYYYYMMDDXXX
     * Example: SIZ14470619001 (Hijri date: 19 Jumadal Akhir 1447)
     * Format breakdown:
     * - SIZ: Surat Izin (Leave Letter)
     * - YYYY: Hijri Year (4 digits) - e.g., 1447
     * - MM: Hijri Month (2 digits) - e.g., 06
     * - DD: Hijri Day (2 digits) - e.g., 19
     * - XXX: Sequential number (3 digits, resets monthly) - e.g., 001
     *
     * Body:
     * - student_id: integer (required)
     * - leave_type_id: integer (required)
     * - academic_year_id: integer (optional)
     * - start_date: date (required)
     * - end_date: date (required)
     * - reason: string (required)
     * - destination: string (optional)
     * - contact_person: string (optional)
     * - contact_phone: string (optional)
     * - notes: string (optional)
     */
    public function store(StoreStudentLeaveRequest $request)
    {
        try {
            DB::beginTransaction();

            $startDate = Carbon::parse($request->start_date);
            $endDate = Carbon::parse($request->end_date);
            $durationDays = $startDate->diffInDays($endDate) + 1;

            // Get current academic year if not provided
            $academicYearId = $request->academic_year_id;
            if (!$academicYearId) {
                $currentAcademicYear = AcademicYear::where('is_active', true)->first();
                $academicYearId = $currentAcademicYear?->id;
            }

            // Generate unique leave number
            $leaveNumber = StudentLeave::generateLeaveNumber();

            // Get current user/staff
            $createdBy = Auth::user()->staff->id ?? null;

            $leave = StudentLeave::create([
                'leave_number' => $leaveNumber,
                'created_by' => $createdBy,
                'student_id' => $request->student_id,
                'leave_type_id' => $request->leave_type_id,
                'academic_year_id' => $academicYearId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'duration_days' => $durationDays,
                'reason' => $request->reason,
                'destination' => $request->destination,
                'contact_person' => $request->contact_person,
                'contact_phone' => $request->contact_phone,
                'expected_return_date' => $endDate->copy()->addDay(),
                'status' => 'pending',
                'notes' => $request->notes,
                'requires_multi_approval' => true,
                'required_approvals' => 3,
            ]);

            // Create approval workflows for required roles
            $approvalRoles = [
                ['role' => 'keamanan', 'order' => 1],
                ['role' => 'kepala_asrama', 'order' => 2],
                ['role' => 'wali_kelas', 'order' => 3],
            ];

            foreach ($approvalRoles as $index => $roleData) {
                StudentLeaveApproval::create([
                    'student_leave_id' => $leave->id,
                    'approver_role' => $roleData['role'],
                    'approver_id' => 1, // Will be updated when actual staff approves
                    'status' => 'pending',
                    'approval_order' => $roleData['order'],
                ]);
            }

            // Log activity: dokumen dibuat
            $leave->logActivity(
                'created',
                $createdBy,
                null,
                'Dokumen izin dibuat',
                [
                    'leave_number' => $leaveNumber,
                    'student_id' => $request->student_id,
                    'start_date' => $startDate->format('Y-m-d'),
                    'end_date' => $endDate->format('Y-m-d'),
                ]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan izin berhasil dibuat',
                'data' => new StudentLeaveResource($leave->load([
                    'student.hostel', 'student.parents', 'student.activeRoom', 'leaveType', 'academicYear'
                ]))
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat pengajuan izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show leave detail
     *
     * Path:
     * - id: integer (required)
     */
    public function show(string $id)
    {
        try {
            $leave = StudentLeave::with([
                'student.hostel',
                'student.parents',
                'student.activeRoom',
                'leaveType',
                'academicYear',
                'approver',
                'report.reportedToStaff',
                'report.verifiedByStaff',
                'penalties.sanction',
                'penalties.assignedByStaff'
            ])->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => new StudentLeaveResource($leave)
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data izin tidak ditemukan',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Update leave request (only if still pending)
     *
     * Path:
     * - id: integer (required)
     * Body:
     * - leave_type_id: integer (optional)
     * - start_date: date (optional)
     * - end_date: date (optional)
     * - reason: string (optional)
     * - destination: string (optional)
     * - contact_person: string (optional)
     * - contact_phone: string (optional)
     * - notes: string (optional)
     */
    public function update(UpdateStudentLeaveRequest $request, string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);

            if ($leave->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya izin dengan status pending yang dapat diubah'
                ], 422);
            }

            DB::beginTransaction();

            $updateData = $request->only([
                'leave_type_id', 'reason', 'destination',
                'contact_person', 'contact_phone', 'notes'
            ]);

            if ($request->has('start_date') || $request->has('end_date')) {
                $startDate = Carbon::parse($request->start_date ?? $leave->start_date);
                $endDate = Carbon::parse($request->end_date ?? $leave->end_date);

                $updateData['start_date'] = $startDate;
                $updateData['end_date'] = $endDate;
                $updateData['duration_days'] = $startDate->diffInDays($endDate) + 1;
                $updateData['expected_return_date'] = $endDate->copy()->addDay();
            }

            $leave->update($updateData);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Izin berhasil diperbarui',
                'data' => new StudentLeaveResource($leave->load([
                    'student.hostel', 'student.parents', 'student.activeRoom', 'leaveType', 'academicYear'
                ]))
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete/cancel leave request
     *
     * Path:
     * - id: integer (required)
     */
    public function destroy(string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);

            if (!in_array($leave->status, ['pending', 'approved'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Izin tidak dapat dibatalkan'
                ], 422);
            }

            $wasApproved = $leave->status === 'approved';
            DB::beginTransaction();
            $leave->update(['status' => 'cancelled']);
            DB::commit();

            if ($wasApproved) {
                $this->notifyTarbiyahLeaveUpdated($leave);
            }

            return response()->json([
                'success' => true,
                'message' => 'Izin berhasil dibatalkan'
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal membatalkan izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve leave request
     *
     * Path:
     * - id: integer (required)
     * Body:
     * - approval_notes: string (optional)
     */
    public function approve(Request $request, string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);

            if ($leave->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya izin dengan status pending yang dapat disetujui'
                ], 422);
            }

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            $leave->update([
                'status' => 'approved',
                'approved_by' => $staffId,
                'approved_at' => now(),
                'approval_notes' => $request->approval_notes,
            ]);

            DB::commit();

            $this->notifyTarbiyahLeaveUpdated($leave);

            return response()->json([
                'success' => true,
                'message' => 'Izin berhasil disetujui',
                'data' => new StudentLeaveResource($leave->load([
                    'student', 'leaveType', 'approver'
                ]))
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyetujui izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject leave request
     *
     * Path:
     * - id: integer (required)
     * Body:
     * - approval_notes: string (required)
     */
    public function reject(Request $request, string $id)
    {
        $request->validate([
            'approval_notes' => 'required|string|min:10'
        ], [
            'approval_notes.required' => 'Alasan penolakan harus diisi',
            'approval_notes.min' => 'Alasan penolakan minimal 10 karakter'
        ]);

        try {
            $leave = StudentLeave::findOrFail($id);

            if ($leave->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya izin dengan status pending yang dapat ditolak'
                ], 422);
            }

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            $leave->update([
                'status' => 'rejected',
                'approved_by' => $staffId,
                'approved_at' => now(),
                'approval_notes' => $request->approval_notes,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Izin ditolak',
                'data' => new StudentLeaveResource($leave->load([
                    'student', 'leaveType', 'approver'
                ]))
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menolak izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Submit leave return report
     *
     * Path:
     * - id: integer (required) - student leave ID
     * Body:
     * - report_date: date (required)
     * - report_time: time H:i (optional)
     * - report_notes: string (optional)
     * - condition: enum(sehat,sakit,lainnya) (required)
     * - reported_to: integer (optional) - staff ID
     */
    public function submitReport(StoreLeaveReportRequest $request, string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);

            if (!$leave->canBeReported()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Izin tidak dapat dilaporkan. Status harus approved, active, atau overdue'
                ], 422);
            }

            if ($leave->report) {
                return response()->json([
                    'success' => false,
                    'message' => 'Laporan sudah pernah dibuat untuk izin ini'
                ], 422);
            }

            DB::beginTransaction();

            $reportDate = Carbon::parse($request->report_date);
            $lateViolationService = app(LateLeaveViolationService::class);
            $lateness = $lateViolationService->calculateLateness($leave, $reportDate);
            $isLate = $lateness['is_late'];
            $lateDays = $lateness['late_days'];
            $reportTime = $request->report_time ?? now()->format('H:i');

            $report = StudentLeaveReport::create([
                'student_leave_id' => $leave->id,
                'report_date' => $reportDate,
                'report_time' => $reportTime,
                'report_notes' => $request->report_notes,
                'condition' => $request->condition,
                'is_late' => $isLate,
                'late_days' => $lateDays,
                'reported_to' => $request->reported_to,
                'submitted_at' => now(),
            ]);

            // Update leave status
            $leave->update([
                'status' => $isLate ? 'overdue' : 'completed',
                'actual_return_date' => $reportDate,
                'has_penalty' => $isLate,
            ]);

            // Log activity: report submitted
            $leave->logActivity(
                'report_submitted',
                $request->reported_to,
                null,
                'Laporan kepulangan disubmit',
                [
                    'report_date' => $reportDate->format('Y-m-d'),
                    'is_late' => $isLate,
                    'late_days' => $lateDays,
                    'condition' => $request->condition,
                ]
            );

            // Auto create penalty & violation if late
            $autoViolation = null;
            if ($isLate) {
                $penaltyDescription = "Terlambat lapor kembali setelah izin selama {$lateDays} hari";

                StudentLeavePenalty::create([
                    'student_leave_id' => $leave->id,
                    'student_leave_report_id' => $report->id,
                    'penalty_type' => 'peringatan',
                    'description' => $penaltyDescription,
                    'point_value' => $lateDays * 5, // 5 point per day late
                    'assigned_by' => $request->reported_to,
                    'assigned_at' => now(),
                ]);

                $violationResult = $lateViolationService->recordLateReturnViolation(
                    $leave,
                    $lateDays,
                    $reportDate,
                    $reportTime,
                    $request->reported_to,
                    $request->report_notes,
                    false
                );
                $autoViolation = $violationResult['violation'];
            }

            DB::commit();

            $this->notifyTarbiyahLeaveUpdated($leave);

            return response()->json([
                'success' => true,
                'message' => 'Laporan kembali berhasil dibuat',
                'data' => new StudentLeaveResource($leave->load([
                    'student', 'leaveType', 'report', 'penalties'
                ])),
                'is_late' => $isLate,
                'late_days' => $lateDays,
                'auto_violation' => $autoViolation ? $autoViolation->load(['violation.category']) : null,
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat laporan',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Assign penalty to a leave
     *
     * Path:
     * - id: integer (required) - student leave ID
     * Body:
     * - penalty_type: enum(peringatan,sanksi,poin) (required)
     * - description: string (required)
     * - point_value: integer (optional)
     * - sanction_id: integer (optional)
     */
    public function assignPenalty(Request $request, string $id)
    {
        $request->validate([
            'penalty_type' => 'required|in:peringatan,sanksi,poin',
            'description' => 'required|string',
            'point_value' => 'nullable|integer|min:0',
            'sanction_id' => 'nullable|exists:sanctions,id',
        ]);

        try {
            $leave = StudentLeave::findOrFail($id);

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            $penalty = StudentLeavePenalty::create([
                'student_leave_id' => $leave->id,
                'student_leave_report_id' => $leave->report?->id,
                'penalty_type' => $request->penalty_type,
                'description' => $request->description,
                'point_value' => $request->point_value ?? 0,
                'sanction_id' => $request->sanction_id,
                'assigned_by' => $staffId,
                'assigned_at' => now(),
            ]);

            $leave->update(['has_penalty' => true]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penalti berhasil diberikan',
                'data' => $penalty->load(['sanction', 'assignedByStaff'])
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memberikan penalti',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get leave statistics and summary report
     *
     * Query params:
     * - academic_year_id: integer (optional)
     * - student_id: integer (optional)
     * - start_date: date (optional)
     * - end_date: date (optional)
     */
    public function statistics(Request $request)
    {
        try {
            $query = StudentLeave::query();

            if ($request->has('academic_year_id')) {
                $query->where('academic_year_id', $request->academic_year_id);
            }

            if ($request->has('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->has('start_date')) {
                $query->where('start_date', '>=', $request->start_date);
            }

            if ($request->has('end_date')) {
                $query->where('end_date', '<=', $request->end_date);
            }

            // Status statistics
            $statusStats = (clone $query)
                ->select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->get()
                ->pluck('total', 'status');

            // Leave type statistics
            $leaveTypeStats = (clone $query)
                ->join('leave_types', 'leave_types.id', '=', 'student_leaves.leave_type_id')
                ->select('leave_types.name', DB::raw('count(*) as total'))
                ->groupBy('leave_types.id', 'leave_types.name')
                ->get();

            // Overdue/Late statistics
            $overdueCount = (clone $query)->where('status', 'overdue')->count();
            $withPenaltyCount = (clone $query)->where('has_penalty', true)->count();

            // Monthly trend
            $monthlyTrend = (clone $query)
                ->select(
                    DB::raw('YEAR(start_date) as year'),
                    DB::raw('MONTH(start_date) as month'),
                    DB::raw('count(*) as total')
                )
                ->groupBy('year', 'month')
                ->orderBy('year', 'desc')
                ->orderBy('month', 'desc')
                ->limit(12)
                ->get();

            // Top students with most leaves
            $topStudents = (clone $query)
                ->join('students', 'students.id', '=', 'student_leaves.student_id')
                ->select(
                    'students.id',
                    'students.first_name',
                    'students.last_name',
                    'students.nis',
                    DB::raw('count(*) as total_leaves')
                )
                ->groupBy('students.id', 'students.first_name', 'students.last_name', 'students.nis')
                ->orderByDesc('total_leaves')
                ->limit(10)
                ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'total_leaves' => $query->count(),
                    'status_breakdown' => $statusStats,
                    'leave_type_breakdown' => $leaveTypeStats,
                    'overdue_count' => $overdueCount,
                    'with_penalty_count' => $withPenaltyCount,
                    'monthly_trend' => $monthlyTrend,
                    'top_students' => $topStudents,
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil statistik',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get detailed leave report for a student
     *
     * Path:
     * - studentId: integer (required)
     * Query:
     * - academic_year_id: integer (optional)
     */
    public function reportByStudent(string $studentId, Request $request)
    {
        try {
            $query = StudentLeave::with([
                'leaveType',
                'academicYear',
                'approver',
                'report',
                'penalties'
            ])->where('student_id', $studentId);

            if ($request->has('academic_year_id')) {
                $query->where('academic_year_id', $request->academic_year_id);
            }

            $leaves = $query->orderByDesc('start_date')->get();

            $summary = [
                'total_leaves' => $leaves->count(),
                'approved_leaves' => $leaves->where('status', 'approved')->count(),
                'rejected_leaves' => $leaves->where('status', 'rejected')->count(),
                'completed_leaves' => $leaves->where('status', 'completed')->count(),
                'overdue_leaves' => $leaves->where('status', 'overdue')->count(),
                'total_days_on_leave' => $leaves->sum('duration_days'),
                'total_penalties' => $leaves->where('has_penalty', true)->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => $summary,
                    'leaves' => StudentLeaveResource::collection($leaves)
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil laporan',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check and update overdue leaves (cron job endpoint)
     */
    public function checkOverdueLeaves()
    {
        try {
            $summary = app(LateLeaveViolationService::class)->processOverdueLeaves();

            return response()->json([
                'success' => true,
                'message' => "Berhasil memperbarui {$summary['overdue_updated']} izin menjadi overdue, mencatat {$summary['violations_created']} pelanggaran baru, dan memperbarui {$summary['violations_updated']} pelanggaran.",
                'data' => $summary,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memeriksa izin overdue',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve leave by specific role (Multi-level approval)
     *
     * Path:
     * - id: integer (required) - student leave ID
     * Body:
     * - approver_role: enum(keamanan,kepala_asrama,wali_kelas) (required)
     * - notes: string (optional)
     */
    public function approveByRole(Request $request, string $id)
    {
        $request->validate([
            'approver_role' => 'required|in:keamanan,kepala_asrama,wali_kelas',
            'notes' => 'nullable|string',
        ]);

        try {
            $leave = StudentLeave::with('approvals')->findOrFail($id);

            if (!$leave->canBeApprovedBy($request->approver_role)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Izin tidak dapat disetujui oleh role ini atau sudah disetujui sebelumnya'
                ], 422);
            }

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            // Find or create approval record for this role
            $approval = $leave->approvals()
                ->where('approver_role', $request->approver_role)
                ->first();

            if ($approval) {
                $approval->update([
                    'approver_id' => $staffId,
                    'status' => 'approved',
                    'notes' => $request->notes,
                    'reviewed_at' => now(),
                ]);
            }

            // Update approval count
            $approvedCount = $leave->approvals()->where('status', 'approved')->count();
            $leave->update([
                'approval_count' => $approvedCount,
                'all_approved' => $approvedCount >= $leave->required_approvals,
            ]);

            // Log activity: approval by role
            $leave->logActivity(
                'approved_by_role',
                $staffId,
                $request->approver_role,
                'Disetujui oleh ' . $approval->getRoleDisplayName(),
                [
                    'role' => $request->approver_role,
                    'notes' => $request->notes,
                    'approval_count' => $approvedCount,
                ]
            );

            // If all approved, change status to approved
            if ($leave->all_approved) {
                $leave->update([
                    'status' => 'approved',
                    'approved_by' => $staffId,
                    'approved_at' => now(),
                ]);

                // Log activity: fully approved
                $leave->logActivity(
                    'fully_approved',
                    $staffId,
                    null,
                    'Semua persetujuan terkumpul, izin disetujui',
                    ['approval_count' => $approvedCount]
                );
            }

            $becameApproved = $leave->all_approved;

            DB::commit();

            if ($becameApproved) {
                $this->notifyTarbiyahLeaveUpdated($leave);
            }

            return response()->json([
                'success' => true,
                'message' => 'Approval berhasil diberikan',
                'data' => [
                    'leave' => $leave->fresh(['approvals.approver', 'student', 'leaveType']),
                    'approval_count' => $approvedCount,
                    'all_approved' => $leave->all_approved,
                ]
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memberikan approval',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject leave by specific role
     *
     * Path:
     * - id: integer (required) - student leave ID
     * Body:
     * - approver_role: enum(keamanan,kepala_asrama,wali_kelas) (required)
     * - notes: string (required)
     */
    public function rejectByRole(Request $request, string $id)
    {
        $request->validate([
            'approver_role' => 'required|in:keamanan,kepala_asrama,wali_kelas',
            'notes' => 'required|string|min:10',
        ], [
            'notes.required' => 'Alasan penolakan harus diisi',
            'notes.min' => 'Alasan penolakan minimal 10 karakter',
        ]);

        try {
            $leave = StudentLeave::with('approvals')->findOrFail($id);

            if (!$leave->canBeApprovedBy($request->approver_role)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak dapat menolak izin ini'
                ], 422);
            }

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            // Update approval record
            $approval = $leave->approvals()
                ->where('approver_role', $request->approver_role)
                ->first();

            if ($approval) {
                $approval->update([
                    'approver_id' => $staffId,
                    'status' => 'rejected',
                    'notes' => $request->notes,
                    'reviewed_at' => now(),
                ]);
            }

            // Update leave status to rejected
            $leave->update([
                'status' => 'rejected',
                'approved_by' => $staffId,
                'approved_at' => now(),
                'approval_notes' => $request->notes,
            ]);

            // Log activity: rejected by role
            $leave->logActivity(
                'rejected_by_role',
                $staffId,
                $request->approver_role,
                'Ditolak oleh ' . $approval->getRoleDisplayName(),
                [
                    'role' => $request->approver_role,
                    'notes' => $request->notes,
                ]
            );

            // Log activity: fully rejected
            $leave->logActivity(
                'fully_rejected',
                $staffId,
                null,
                'Izin ditolak',
                ['rejected_by_role' => $request->approver_role]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Izin ditolak',
                'data' => $leave->fresh(['approvals.approver', 'student', 'leaveType'])
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menolak izin',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get approval history/timeline for a leave
     *
     * Path:
     * - id: integer (required) - student leave ID
     */
    public function approvalHistory(string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);
            $timeline = $leave->getApprovalTimeline();

            return response()->json([
                'success' => true,
                'data' => [
                    'leave_number' => $leave->leave_number,
                    'status' => $leave->status,
                    'created_at' => $leave->created_at,
                    'created_by' => $leave->creator,
                    'approval_timeline' => $timeline,
                    'approval_count' => $leave->approval_count,
                    'required_approvals' => $leave->required_approvals,
                    'all_approved' => $leave->all_approved,
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil riwayat approval',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Verify leave report
     *
     * Path:
     * - id: integer (required) - student leave ID
     * Body:
     * - verification_notes: string (optional)
     */
    public function verifyReport(Request $request, string $id)
    {
        $request->validate([
            'verification_notes' => 'nullable|string',
        ]);

        try {
            $leave = StudentLeave::with('report')->findOrFail($id);

            if (!$leave->report) {
                return response()->json([
                    'success' => false,
                    'message' => 'Laporan belum disubmit'
                ], 422);
            }

            if ($leave->report->is_verified) {
                return response()->json([
                    'success' => false,
                    'message' => 'Laporan sudah diverifikasi sebelumnya'
                ], 422);
            }

            DB::beginTransaction();

            $staffId = Auth::user()->staff->id ?? null;

            // Update report verification
            $leave->report->update([
                'is_verified' => true,
                'verified_by' => $staffId,
                'verified_at' => now(),
                'verification_notes' => $request->verification_notes,
            ]);

            // Log activity: report verified
            $leave->logActivity(
                'report_verified',
                $staffId,
                null,
                'Laporan kepulangan diverifikasi',
                [
                    'verification_notes' => $request->verification_notes,
                    'verified_at' => now()->format('Y-m-d H:i:s'),
                ]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Laporan berhasil diverifikasi',
                'data' => $leave->fresh(['report.reportedToStaff', 'report.verifiedByStaff'])
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memverifikasi laporan',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get complete activity history for a leave
     *
     * Path:
     * - id: integer (required) - student leave ID
     */
    public function activityHistory(string $id)
    {
        try {
            $leave = StudentLeave::findOrFail($id);
            $activities = $leave->getActivityHistory();

            return response()->json([
                'success' => true,
                'data' => [
                    'leave_number' => $leave->leave_number,
                    'status' => $leave->status,
                    'activities' => $activities->map(function ($activity) {
                        return [
                            'id' => $activity->id,
                            'activity_type' => $activity->activity_type,
                            'description' => $activity->getActivityDescription(),
                            'actor' => $activity->actor ? [
                                'id' => $activity->actor->id,
                                'name' => $activity->actor->first_name . ' ' . $activity->actor->last_name,
                            ] : null,
                            'actor_role' => $activity->actor_role,
                            'role_display' => $activity->actor_role ? $activity->getRoleDisplayName() : null,
                            'metadata' => $activity->metadata,
                            'timestamp' => $activity->created_at->format('Y-m-d H:i:s'),
                            'ip_address' => $activity->ip_address,
                        ];
                    }),
                    'total_activities' => $activities->count(),
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil riwayat aktivitas',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Download leave report as Excel
     *
     * Downloads a comprehensive Excel report of all leave data with filters.
     * Supports monthly, quarterly, and yearly reporting periods.
     *
     * Query params:
     * - period: enum(monthly,quarterly,yearly) (required) - Report period filter
     * - year: integer (optional, default: current year) - Year for the report (e.g., 2024)
     * - month: integer (optional, 1-12) - Month for monthly report (e.g., 1 for January)
     * - quarter: integer (optional, 1-4) - Quarter for quarterly report (e.g., 1 for Q1: Jan-Mar)
     * - student_id: integer (optional) - Filter by specific student
     * - leave_type_id: integer (optional) - Filter by leave type
     * - status: enum(pending,approved,rejected,active,completed,overdue,cancelled) (optional)
     * - academic_year_id: integer (optional) - Filter by academic year
     *
     * Examples:
     * - Monthly: GET /api/main/student-leave/download-report?period=monthly&year=2024&month=12
     * - Quarterly: GET /api/main/student-leave/download-report?period=quarterly&year=2024&quarter=4
     * - Yearly: GET /api/main/student-leave/download-report?period=yearly&year=2024
     *
     * Excel columns include:
     * - Leave Number, Student Name, NIS, Leave Type, Academic Year
     * - Start/End Dates, Duration, Reason, Destination
     * - Contact Person/Phone, Status, Approver
     * - Expected/Actual Return Date, Late Status
     * - Penalties, Creator, Created Date
     *
     * @response 200 Binary file download (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet)
     *
     * @response 422 {
     *   "success": false,
     *   "message": "Validasi gagal",
     *   "errors": {
     *     "period": ["Period filter is required"]
     *   }
     * }
     *
     * @response 500 {
     *   "success": false,
     *   "message": "Gagal mengunduh laporan",
     *   "error": "Export error details"
     * }
     */
    public function downloadReport(Request $request)
    {
        // Validate request
        $validated = $request->validate([
            'period' => 'required|in:monthly,quarterly,yearly',
            'year' => 'nullable|integer|min:2020|max:2100',
            'month' => 'nullable|integer|min:1|max:12',
            'quarter' => 'nullable|integer|min:1|max:4',
            'student_id' => 'nullable|exists:students,id',
            'leave_type_id' => 'nullable|exists:leave_types,id',
            'status' => 'nullable|in:pending,approved,rejected,active,completed,overdue,cancelled',
            'academic_year_id' => 'nullable|exists:academic_years,id',
        ], [
            'period.required' => 'Period filter is required',
            'period.in' => 'Period must be: monthly, quarterly, or yearly',
            'month.min' => 'Month must be between 1-12',
            'month.max' => 'Month must be between 1-12',
            'quarter.min' => 'Quarter must be between 1-4',
            'quarter.max' => 'Quarter must be between 1-4',
        ]);

        try {
            // Prepare filters
            $filters = [
                'student_id' => $request->student_id,
                'leave_type_id' => $request->leave_type_id,
                'status' => $request->status,
                'academic_year_id' => $request->academic_year_id,
            ];

            // Generate filename based on period
            $year = $request->year ?? now()->year;
            $filename = $this->generateReportFilename($validated['period'], $year, $request->month, $request->quarter);

            // Create export instance
            $export = new StudentLeavesReportExport(
                $filters,
                $validated['period'],
                $year,
                $request->month,
                $request->quarter
            );

            // Download Excel file
            return Excel::download($export, $filename);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengunduh laporan',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate report filename based on period
     *
     * @param string $period
     * @param int $year
     * @param int|null $month
     * @param int|null $quarter
     * @return string
     */
    protected function generateReportFilename(string $period, int $year, ?int $month, ?int $quarter): string
    {
        $timestamp = now()->format('Ymd_His');

        switch ($period) {
            case 'monthly':
                $month = $month ?? now()->month;
                $monthName = Carbon::create($year, $month, 1)->format('F');
                return "laporan_izin_bulanan_{$monthName}_{$year}_{$timestamp}.xlsx";

            case 'quarterly':
                $quarter = $quarter ?? ceil(now()->month / 3);
                return "laporan_izin_triwulan_Q{$quarter}_{$year}_{$timestamp}.xlsx";

            case 'yearly':
                return "laporan_izin_tahunan_{$year}_{$timestamp}.xlsx";

            default:
                return "laporan_izin_{$timestamp}.xlsx";
        }
    }

    /**
     * Beri tahu layanan Tarbiyah (non-blocking) agar menghapus cache perizinan aktif
     * saat izin disetujui, dibatalkan, atau santri melapor kembali.
     */
    private function notifyTarbiyahLeaveUpdated(StudentLeave $leave): void
    {
        $tarbiyahUrl = rtrim((string) config('services.tarbiyah.url'), '/');
        if (empty($tarbiyahUrl)) {
            return;
        }

        $internalKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');

        try {
            Http::timeout(3)
                ->withHeaders([
                    'X-Internal-Key' => $internalKey,
                    'Accept'         => 'application/json',
                ])
                ->post("{$tarbiyahUrl}/api/internal/leaves/sync", [
                    'leave_id' => $leave->id,
                    'status'   => $leave->status,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim ping sinkronisasi izin ke Tarbiyah: ' . $e->getMessage(), [
                'leave_id' => $leave->id,
                'status'   => $leave->status,
            ]);
        }
    }
}
