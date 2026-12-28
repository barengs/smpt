<?php

namespace Tests\Feature;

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

class RegionResolutionTest extends TestCase
{
    protected User $user;
    protected string $token;
    protected int $programId;
    protected int $acehVillageId;
    protected int $duriPuloVillageId;
    protected int $potoanVillageId;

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
            'database/migrations/2025_09_06_215321_create_programs_table.php',
            'database/migrations/2025_09_06_220232_create_hostels_table.php',
            'database/migrations/2025_09_06_220233_create_rooms_table.php',
            'database/migrations/2025_09_09_033361_create_academic_years_table.php',
            'database/migrations/2025_09_09_033370_create_students_table.php',
            'database/migrations/2025_09_09_033601_create_parent_profiles_table.php',
            'database/migrations/2025_11_18_000002_create_student_room_assignments_table.php',
            'database/migrations/2026_01_21_082804_create_student_cards_table.php',
            'database/migrations/2026_04_05_133027_create_student_agreements_table.php',
        ];

        foreach ($migrations as $migrationPath) {
            Artisan::call('migrate', ['--path' => $migrationPath]);
        }

        if (! Schema::hasTable('indonesia_provinces')) {
            Schema::create('indonesia_provinces', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
            });
        }
        if (! Schema::hasTable('indonesia_cities')) {
            Schema::create('indonesia_cities', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('province_code')->nullable();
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
        config()->set('jwt.secret', 'test-jwt-secret-key-for-region-resolution-1234567890');

        DB::table('indonesia_provinces')->insert([
            ['code' => '11', 'name' => 'ACEH'],
            ['code' => '31', 'name' => 'DKI JAKARTA'],
            ['code' => '35', 'name' => 'JAWA TIMUR'],
        ]);

        DB::table('indonesia_cities')->insert([
            ['code' => '1101', 'province_code' => '11', 'name' => 'KABUPATEN ACEH SELATAN'],
            ['code' => '3171', 'province_code' => '31', 'name' => 'KOTA ADMINISTRASI JAKARTA PUSAT'],
            ['code' => '3528', 'province_code' => '35', 'name' => 'KABUPATEN PAMEKASAN'],
        ]);

        DB::table('indonesia_districts')->insert([
            ['code' => '110101', 'city_code' => '1101', 'name' => 'BAKONGAN'],
            ['code' => '317101', 'city_code' => '3171', 'name' => 'GAMBIR'],
            ['code' => '352809', 'city_code' => '3528', 'name' => 'PALENGAAN'],
        ]);

        $this->acehVillageId = DB::table('indonesia_villages')->insertGetId([
            'code' => '1101012001',
            'district_code' => '110101',
            'name' => 'KEUDE BAKONGAN',
        ]);
        $this->duriPuloVillageId = DB::table('indonesia_villages')->insertGetId([
            'code' => '3171011006',
            'district_code' => '317101',
            'name' => 'DURI PULO',
        ]);
        $this->potoanVillageId = DB::table('indonesia_villages')->insertGetId([
            'code' => '3528092004',
            'district_code' => '352809',
            'name' => 'POTOAN LAOK',
        ]);

        $this->programId = DB::table('programs')->insertGetId([
            'name' => 'Tibyan',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->user = User::factory()->create([
            'email' => 'admin.region@tamjid.or.id',
        ]);
        $this->token = JWTAuth::fromUser($this->user);
    }

    private function makeStudent(array $overrides = []): Student
    {
        return Student::create(array_merge([
            'parent_id' => '3171010101800001',
            'nis' => '14440197' . rand(10, 99),
            'period' => '1444-1445',
            'nik' => '317101180516' . rand(1000, 9999),
            'first_name' => 'Test',
            'gender' => 'L',
            'address' => 'JL PETOJO BARAT VIII',
            'program_id' => $this->programId,
            'status' => 'Aktif',
            'user_id' => $this->user->id,
        ], $overrides));
    }

    public function test_bayu_case_corrupt_village_id_resolves_to_jakarta_pusat_and_gambir(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197121',
            'nik' => '3171011805160004',
            'first_name' => 'BAYU AFRIYANTO PUTRA',
            'village_id' => $this->acehVillageId, // corrupt default village_id=1
            'village' => 'Duri Pulo',
            'district' => 'Kota Jakarta Pusat',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->getJson("/api/main/student/{$student->id}");

        $res->assertStatus(200)
            ->assertJsonPath('data.village', 'Duri Pulo')
            ->assertJsonPath('data.district', 'GAMBIR')
            ->assertJsonPath('data.regency', 'KOTA ADMINISTRASI JAKARTA PUSAT');
    }

    public function test_valid_village_id_resolves_accurately_when_text_empty_or_matching(): void
    {
        $emptyText = $this->makeStudent([
            'nis' => '14440197122',
            'nik' => '3528090101100001',
            'village_id' => $this->potoanVillageId,
            'village' => null,
            'district' => null,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$emptyText->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.village', 'POTOAN LAOK')
            ->assertJsonPath('data.district', 'PALENGAAN')
            ->assertJsonPath('data.regency', 'KABUPATEN PAMEKASAN');

        $matchingText = $this->makeStudent([
            'nis' => '14440197123',
            'nik' => '3528090101100002',
            'village_id' => $this->potoanVillageId,
            'village' => 'Potoan Laok',
            'district' => 'Palengaan',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$matchingText->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.regency', 'KABUPATEN PAMEKASAN');
    }

    public function test_corrupt_village_id_with_pamekasan_text_and_jakarta_nik_prefers_text(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197124',
            'nik' => '3171011805160009', // Jakarta NIK does not match domicile
            'village_id' => $this->acehVillageId,
            'village' => 'Potoan Laok',
            'district' => 'Palengaan',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$student->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.district', 'Palengaan')
            ->assertJsonPath('data.regency', 'KABUPATEN PAMEKASAN');
    }

    public function test_corrupt_village_id_with_unknown_text_returns_null_regency(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197125',
            'nik' => '3171011805160010',
            'village_id' => $this->acehVillageId,
            'village' => 'Desa Tidak Terdaftar',
            'district' => 'Kecamatan Entah',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$student->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.regency', null);
    }

    public function test_student_update_repairs_corrupt_village_id_in_database(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197126',
            'nik' => '3171011805160004',
            'first_name' => 'BAYU',
            'village_id' => $this->acehVillageId,
            'village' => 'Duri Pulo',
            'district' => 'Kota Jakarta Pusat',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->putJson("/api/main/student/{$student->id}", [
            'nis' => '14440197126',
            'nik' => '3171011805160004',
            'first_name' => 'BAYU',
            'gender' => 'L',
            'program_id' => $this->programId,
            'status' => 'Aktif',
            'village_id' => (string) $this->acehVillageId,
            'village' => 'Duri Pulo',
            'district' => 'Kota Jakarta Pusat',
        ]);

        $res->assertStatus(200);
        $this->assertSame($this->duriPuloVillageId, (int) $student->fresh()->village_id);
    }

    public function test_district_by_nik_includes_city_relation(): void
    {
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
        ])->getJson('/api/master/district/3171011805160004/nik');

        $res->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'GAMBIR')
            ->assertJsonPath('data.city.name', 'KOTA ADMINISTRASI JAKARTA PUSAT');
    }

    public function test_corrupt_default_aceh_village_id_with_empty_text_uses_nik_region(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197127',
            'nik' => '3171011805160004',
            'address' => 'JL PETOJO BARAT VIII',
            'village_id' => $this->acehVillageId,
            'village' => null,
            'district' => null,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$student->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.village', null)
            ->assertJsonPath('data.district', 'GAMBIR')
            ->assertJsonPath('data.regency', 'KOTA ADMINISTRASI JAKARTA PUSAT');
    }

    public function test_polluted_keude_bakongan_text_with_jakarta_nik_falls_back_to_nik_region(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197128',
            'nik' => '3171011805160004',
            'address' => 'JL PETOJO BARAT VIII',
            'village_id' => $this->acehVillageId,
            'village' => 'KEUDE BAKONGAN',
            'district' => 'BAKONGAN',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$student->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.village', null)
            ->assertJsonPath('data.district', 'GAMBIR')
            ->assertJsonPath('data.regency', 'KOTA ADMINISTRASI JAKARTA PUSAT');
    }

    public function test_legitimate_aceh_student_keeps_aceh_selatan(): void
    {
        $student = $this->makeStudent([
            'nis' => '14440197129',
            'nik' => '1101011805160004',
            'address' => 'JL BAKONGAN RAYA',
            'village_id' => $this->acehVillageId,
            'village' => 'KEUDE BAKONGAN',
            'district' => 'BAKONGAN',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->getJson("/api/main/student/{$student->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.village', 'KEUDE BAKONGAN')
            ->assertJsonPath('data.district', 'BAKONGAN')
            ->assertJsonPath('data.regency', 'KABUPATEN ACEH SELATAN');
    }

    public function test_repair_student_regions_command_dry_run_and_apply(): void
    {
        $corruptBayu = $this->makeStudent([
            'nis' => '14440197130',
            'nik' => '3171011805160004',
            'address' => 'JL PETOJO BARAT VIII',
            'village_id' => $this->acehVillageId,
            'village' => 'Duri Pulo',
            'district' => 'Kota Jakarta Pusat',
        ]);
        $pollutedBakongan = $this->makeStudent([
            'nis' => '14440197131',
            'nik' => '3171011805160005',
            'address' => 'JL KEMAYORAN',
            'village_id' => $this->acehVillageId,
            'village' => 'KEUDE BAKONGAN',
            'district' => 'BAKONGAN',
        ]);
        $legitAceh = $this->makeStudent([
            'nis' => '14440197132',
            'nik' => '1101011805160006',
            'address' => 'DESA KEUDE BAKONGAN',
            'village_id' => $this->acehVillageId,
            'village' => 'KEUDE BAKONGAN',
            'district' => 'BAKONGAN',
        ]);

        // Dry run must not mutate DB
        $this->artisan('students:repair-regions', ['--dry-run' => true])
            ->expectsOutputToContain('Akan diperbaiki: 2 santri.')
            ->assertExitCode(0);
        $this->assertSame($this->acehVillageId, (int) $corruptBayu->fresh()->village_id);

        // Actual run repairs corrupt rows and leaves legitimate Aceh row untouched
        $this->artisan('students:repair-regions')
            ->expectsOutputToContain('Diperbaiki: 2 santri.')
            ->assertExitCode(0);

        $corruptBayu->refresh();
        $this->assertSame($this->duriPuloVillageId, (int) $corruptBayu->village_id);
        $this->assertSame('GAMBIR', $corruptBayu->district);

        $pollutedBakongan->refresh();
        $this->assertNull($pollutedBakongan->village_id);
        $this->assertNull($pollutedBakongan->village);
        $this->assertSame('GAMBIR', $pollutedBakongan->district);

        $legitAceh->refresh();
        $this->assertSame($this->acehVillageId, (int) $legitAceh->village_id);
        $this->assertSame('KEUDE BAKONGAN', $legitAceh->village);
        $this->assertSame('BAKONGAN', $legitAceh->district);
    }
}
