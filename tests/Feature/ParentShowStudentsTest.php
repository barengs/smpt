<?php

namespace Tests\Feature;

use App\Models\ParentProfile;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ParentShowStudentsTest extends TestCase
{
    protected User $waliUser;
    protected ParentProfile $waliProfile;
    protected string $token;
    protected int $programId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*' => Http::response(['data' => []], 200),
        ]);

        $migrations = [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_12_25_000001_add_soft_deletes_to_users_table.php',
            'database/migrations/2025_09_05_025405_create_permission_tables.php',
            'database/migrations/2025_09_05_081349_create_staff_table.php',
            'database/migrations/2026_01_14_151849_add_category_to_roles_table.php',
            'database/migrations/2025_09_06_215250_create_education_table.php',
            'database/migrations/2025_09_06_215321_create_programs_table.php',
            'database/migrations/2025_09_06_220232_create_hostels_table.php',
            'database/migrations/2025_09_06_220233_create_rooms_table.php',
            'database/migrations/2025_09_06_220310_create_occupations_table.php',
            'database/migrations/2025_09_09_033361_create_academic_years_table.php',
            'database/migrations/2025_09_09_033370_create_students_table.php',
            'database/migrations/2025_09_09_033601_create_parent_profiles_table.php',
            'database/migrations/2025_11_18_000002_create_student_room_assignments_table.php',
            'database/migrations/2026_01_21_082804_create_student_cards_table.php',
        ];

        foreach ($migrations as $migrationPath) {
            Artisan::call('migrate', ['--path' => $migrationPath]);
        }

        if (! Schema::hasTable('indonesia_cities')) {
            Schema::create('indonesia_cities', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
            });
        }
        if (! Schema::hasTable('indonesia_districts')) {
            Schema::create('indonesia_districts', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('city_code');
                $table->string('name');
            });
        }
        if (! Schema::hasTable('indonesia_villages')) {
            Schema::create('indonesia_villages', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('district_code');
                $table->string('name');
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config()->set('jwt.secret', 'test-jwt-secret-key-for-parent-show-students-1234567890');

        DB::table('indonesia_cities')->insert([
            'code' => '3528',
            'name' => 'KABUPATEN PAMEKASAN',
        ]);
        DB::table('indonesia_districts')->insert([
            'code' => '352809',
            'city_code' => '3528',
            'name' => 'PALENGAAN',
        ]);
        $villageId = DB::table('indonesia_villages')->insertGetId([
            'code' => '3528092004',
            'district_code' => '352809',
            'name' => 'POTOAN LAOK',
        ]);

        $this->programId = DB::table('programs')->insertGetId([
            'name' => 'Kubar',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $hostelId = DB::table('hostels')->insertGetId([
            'name' => 'Sunan Muria',
            'program_id' => $this->programId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $roomId = DB::table('rooms')->insertGetId([
            'hostel_id' => $hostelId,
            'name' => 'E 7',
            'capacity' => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $academicYearId = DB::table('academic_years')->insertGetId([
            'year' => '1447-1448',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->waliUser = User::factory()->create([
            'name' => 'H. Abdul Karim',
            'email' => '3528090101800001',
        ]);
        $this->waliProfile = ParentProfile::create([
            'kk' => '3528090101800009',
            'nik' => '3528090101800001',
            'user_id' => $this->waliUser->id,
            'parent_as' => 'ayah',
            'first_name' => 'H. Abdul',
            'last_name' => 'Karim',
            'gender' => 'L',
            'domicile_address' => 'Dsn. Potoan',
            'village_id' => $villageId,
            'phone' => '081234567899',
            'email' => '3528090101800001',
        ]);

        $studentUser1 = User::factory()->create(['email' => '1447000101@student.local']);
        $studentUser2 = User::factory()->create(['email' => '1447000102@student.local']);

        // Santri 1: terhubung lewat parent_id
        $student1 = Student::create([
            'parent_id' => '3528090101800001',
            'nis' => '1447000101',
            'period' => '1447',
            'nik' => '3528090101100001',
            'kk' => '3528090101800009',
            'first_name' => 'Ahmad',
            'last_name' => 'Zaki',
            'gender' => 'L',
            'address' => 'Dsn. Potoan',
            'village_id' => $villageId,
            'hostel_id' => $hostelId,
            'program_id' => $this->programId,
            'status' => 'Aktif',
            'user_id' => $studentUser1->id,
        ]);

        // Santri 2 (saudara): parent_id berbeda tapi KK 16-digit valid sama
        $student2 = Student::create([
            'parent_id' => '3528090101800002',
            'nis' => '1447000102',
            'period' => '1447',
            'nik' => '3528090101120002',
            'kk' => '3528090101800009',
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'gender' => 'L',
            'address' => 'Dsn. Potoan',
            'village_id' => $villageId,
            'hostel_id' => $hostelId,
            'program_id' => $this->programId,
            'status' => 'Aktif',
            'user_id' => $studentUser2->id,
        ]);

        DB::table('student_room_assignments')->insert([
            'student_id' => $student1->id,
            'room_id' => $roomId,
            'academic_year_id' => $academicYearId,
            'start_date' => '2026-07-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->token = JWTAuth::fromUser($this->waliUser);
    }

    public function test_parent_show_returns_all_siblings_with_hostel_room_and_regions(): void
    {
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->getJson("/api/main/parent/{$this->waliUser->id}");

        $res->assertStatus(200);

        $parent = $res->json('data.parent');
        $this->assertSame('POTOAN LAOK', $parent['village']);
        $this->assertSame('PALENGAAN', $parent['district']);
        $this->assertSame('KABUPATEN PAMEKASAN', $parent['regency']);

        $students = $res->json('data.students');
        $this->assertCount(2, $students);
        $this->assertSame('Ahmad', $students[0]['first_name']);
        $this->assertSame('Sunan Muria', $students[0]['hostel']['name']);
        $this->assertSame('Sunan Muria', $students[0]['current_room']['hostel_name']);
        $this->assertSame('E 7', $students[0]['current_room']['room_name']);
        $this->assertSame('POTOAN LAOK', $students[0]['village']);
        $this->assertSame('PALENGAAN', $students[0]['district']);
        $this->assertSame('KABUPATEN PAMEKASAN', $students[0]['regency']);

        $this->assertSame('Budi', $students[1]['first_name']);
        $this->assertNull($students[1]['current_room']);
    }

    public function test_parent_get_by_nik_returns_all_siblings_and_does_not_match_invalid_dummy_kk(): void
    {
        // Create parent with dummy KK '0000000000000000' and unrelated student sharing dummy KK
        $dummyUser = User::factory()->create(['email' => '3528090101809999']);
        ParentProfile::create([
            'kk' => '0000000000000000',
            'nik' => '3528090101809999',
            'user_id' => $dummyUser->id,
            'parent_as' => 'ayah',
            'first_name' => 'Dummy',
            'gender' => 'L',
        ]);
        $otherStudentUser = User::factory()->create(['email' => '1447009999@student.local']);
        Student::create([
            'parent_id' => '9999999999999999',
            'nis' => '1447009999',
            'period' => '1447',
            'nik' => '3528090101109999',
            'kk' => '0000000000000000',
            'first_name' => 'OrangLain',
            'gender' => 'L',
            'program_id' => $this->programId,
            'status' => 'Aktif',
            'user_id' => $otherStudentUser->id,
        ]);

        // Valid parent by NIK gets both siblings
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->getJson("/api/main/parent/nik/{$this->waliProfile->nik}");

        $res->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.village', 'POTOAN LAOK')
            ->assertJsonPath('data.district', 'PALENGAAN')
            ->assertJsonPath('data.regency', 'KABUPATEN PAMEKASAN');

        $this->assertCount(2, $res->json('data.student'));
        $this->assertSame('E 7', $res->json('data.student.0.current_room.room_name'));

        // Dummy KK parent must NOT match unrelated student with '0000000000000000'
        $dummyRes = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->getJson('/api/main/parent/nik/3528090101809999');

        $dummyRes->assertStatus(200);
        $this->assertCount(0, $dummyRes->json('data.student'));
    }
}
