<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\LeaveType;
use App\Models\Program;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\StudentLeavePenalty;
use App\Models\StudentViolation;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationCategory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LateLeaveViolationTest extends TestCase
{
    protected User $user;
    protected Staff $staff;
    protected Student $student;
    protected LeaveType $leaveType;
    protected AcademicYear $academicYear;

    protected function setUp(): void
    {
        parent::setUp();

        $migrations = [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2025_09_05_025405_create_permission_tables.php',
            'database/migrations/2025_09_05_081349_create_staff_table.php',
            'database/migrations/2025_09_06_215321_create_programs_table.php',
            'database/migrations/2025_09_06_220232_create_hostels_table.php',
            'database/migrations/2025_09_06_220233_create_rooms_table.php',
            'database/migrations/2025_09_09_033361_create_academic_years_table.php',
            'database/migrations/2025_09_09_033370_create_students_table.php',
            'database/migrations/2025_09_09_033601_create_parent_profiles_table.php',
            'database/migrations/2025_11_18_000002_create_student_room_assignments_table.php',
            'database/migrations/2025_11_18_000004_create_discipline_system_tables.php',
            'database/migrations/2025_12_08_000001_create_student_leave_system_tables.php',
            'database/migrations/2025_12_10_123811_add_leave_number_to_student_leaves_table.php',
            'database/migrations/2025_12_10_144540_create_student_leave_approvals_table.php',
            'database/migrations/2025_12_10_144552_add_multi_approval_fields_to_student_leaves_table.php',
            'database/migrations/2025_12_10_145546_create_student_leave_activities_table.php',
            'database/migrations/2025_12_10_145553_add_verification_fields_to_student_leave_reports_table.php',
            'database/migrations/2026_12_08_000001_add_student_leave_id_to_student_violations_table.php',
        ];

        foreach ($migrations as $migrationPath) {
            Artisan::call('migrate', ['--path' => $migrationPath]);
        }

        Http::fake();

        $this->user = User::factory()->create();
        $this->staff = Staff::factory()->create([
            'user_id' => $this->user->id,
        ]);

        $program = Program::factory()->create();

        $this->student = Student::factory()->create([
            'program_id' => $program->id,
            'status' => 'Aktif',
        ]);

        $this->leaveType = LeaveType::factory()->create([
            'name' => 'Izin Pulang',
            'is_active' => true,
        ]);

        $this->academicYear = AcademicYear::factory()->create([
            'active' => true,
        ]);
    }

    protected function createLeave(array $overrides = []): StudentLeave
    {
        $startDate = Carbon::today()->subDays(5);
        $endDate = Carbon::today()->subDays(3);
        $expectedReturnDate = Carbon::today()->subDays(2);

        return StudentLeave::create(array_merge([
            'leave_number' => 'SIZ14480601' . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT),
            'created_by' => $this->staff->id,
            'student_id' => $this->student->id,
            'leave_type_id' => $this->leaveType->id,
            'academic_year_id' => $this->academicYear->id,
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'duration_days' => 3,
            'reason' => 'Keperluan keluarga',
            'expected_return_date' => $expectedReturnDate->toDateString(),
            'status' => 'approved',
            'approved_by' => $this->staff->id,
            'approved_at' => now(),
            'has_penalty' => false,
        ], $overrides));
    }

    public function test_on_time_return_completes_leave_without_creating_violation(): void
    {
        $expectedReturn = Carbon::today();
        $leave = $this->createLeave([
            'start_date' => Carbon::today()->subDays(2)->toDateString(),
            'end_date' => Carbon::today()->subDay()->toDateString(),
            'expected_return_date' => $expectedReturn->toDateString(),
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/main/student-leave/{$leave->id}/submit-report", [
                'report_date' => $expectedReturn->toDateString(),
                'report_time' => '08:00',
                'condition' => 'sehat',
                'reported_to' => $this->staff->id,
                'report_notes' => 'Kembali tepat waktu',
            ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'is_late' => false,
                'late_days' => 0,
                'auto_violation' => null,
            ]);

        $leave->refresh();
        $this->assertEquals('completed', $leave->status);
        $this->assertFalse($leave->has_penalty);
        $this->assertEquals(0, StudentViolation::count());
        $this->assertEquals(0, StudentLeavePenalty::count());
    }

    public function test_late_return_submit_report_auto_creates_violation_and_penalty(): void
    {
        $expectedReturn = Carbon::today()->subDays(3);
        $reportDate = Carbon::today();

        $leave = $this->createLeave([
            'leave_number' => 'SIZ14480601001',
            'expected_return_date' => $expectedReturn->toDateString(),
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/main/student-leave/{$leave->id}/submit-report", [
                'report_date' => $reportDate->toDateString(),
                'report_time' => '09:30',
                'condition' => 'sehat',
                'reported_to' => $this->staff->id,
                'report_notes' => 'Terlambat karena kendala transportasi',
            ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'is_late' => true,
                'late_days' => 3,
            ])
            ->assertJsonPath('auto_violation.student_id', $this->student->id)
            ->assertJsonPath('auto_violation.student_leave_id', $leave->id)
            ->assertJsonPath('auto_violation.status', 'pending')
            ->assertJsonPath('auto_violation.violation.name', 'Terlambat kembali dari izin');

        $leave->refresh();
        $this->assertEquals('overdue', $leave->status);
        $this->assertTrue($leave->has_penalty);
        $this->assertEquals(3, $leave->report->late_days);

        $this->assertDatabaseHas('student_leave_penalties', [
            'student_leave_id' => $leave->id,
            'point_value' => 15,
        ]);

        $this->assertDatabaseHas('student_violations', [
            'student_id' => $this->student->id,
            'student_leave_id' => $leave->id,
            'status' => 'pending',
            'reported_by' => $this->staff->id,
            'violation_time' => '09:30',
        ]);

        $recordedViolation = StudentViolation::where('student_leave_id', $leave->id)->first();
        $this->assertNotNull($recordedViolation);
        $this->assertEquals($reportDate->toDateString(), $recordedViolation->violation_date->toDateString());
    }

    public function test_check_overdue_command_marks_unreported_late_leave_and_records_violation(): void
    {
        $leave = $this->createLeave([
            'leave_number' => 'SIZ14480601002',
            'expected_return_date' => Carbon::today()->subDays(2)->toDateString(),
            'status' => 'approved',
        ]);

        $this->artisan('leaves:check-overdue')
            ->assertExitCode(0);

        $leave->refresh();
        $this->assertEquals('overdue', $leave->status);
        $this->assertTrue($leave->has_penalty);

        $this->assertEquals(1, StudentViolation::where('student_leave_id', $leave->id)->count());
        $violation = StudentViolation::where('student_leave_id', $leave->id)->first();
        $this->assertStringContainsString('belum kembali dari izin (SIZ14480601002)', $violation->description);
        $this->assertStringContainsString('2 hari', $violation->description);
    }

    public function test_overdue_check_and_late_report_are_idempotent_without_duplicate_violations(): void
    {
        $leave = $this->createLeave([
            'leave_number' => 'SIZ14480601003',
            'expected_return_date' => Carbon::today()->subDays(2)->toDateString(),
            'status' => 'approved',
        ]);

        // Run command twice
        $this->artisan('leaves:check-overdue')->assertExitCode(0);
        $this->artisan('leaves:check-overdue')->assertExitCode(0);

        $this->assertEquals(1, StudentViolation::where('student_leave_id', $leave->id)->count());

        // Student finally returns and submits report today
        $reportDate = Carbon::today();
        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/main/student-leave/{$leave->id}/submit-report", [
                'report_date' => $reportDate->toDateString(),
                'report_time' => '10:15',
                'condition' => 'sehat',
                'reported_to' => $this->staff->id,
                'report_notes' => 'Baru tiba di pesantren',
            ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'is_late' => true,
                'late_days' => 2,
            ]);

        $this->assertEquals(1, StudentViolation::where('student_leave_id', $leave->id)->count());

        $violation = StudentViolation::where('student_leave_id', $leave->id)->first();
        $this->assertStringContainsString('terlambat kembali dari izin (SIZ14480601003) selama 2 hari', $violation->description);
        $this->assertEquals('10:15', $violation->violation_time);
    }

    public function test_service_reuses_existing_active_late_return_violation_master(): void
    {
        $category = ViolationCategory::create([
            'name' => 'Pelanggaran Ketertiban',
            'severity_level' => 2,
            'is_active' => true,
        ]);

        $existingMaster = Violation::create([
            'category_id' => $category->id,
            'name' => 'Terlambat Kembali Izin Pulang',
            'description' => 'Master pelanggaran terlambat izin yang sudah ada',
            'point' => 25,
            'is_active' => true,
        ]);

        $leave = $this->createLeave([
            'leave_number' => 'SIZ14480601004',
            'expected_return_date' => Carbon::today()->subDay()->toDateString(),
            'status' => 'approved',
        ]);

        $this->artisan('leaves:check-overdue')->assertExitCode(0);

        $this->assertEquals(1, Violation::count());
        $this->assertDatabaseHas('student_violations', [
            'student_leave_id' => $leave->id,
            'violation_id' => $existingMaster->id,
        ]);
    }
}
