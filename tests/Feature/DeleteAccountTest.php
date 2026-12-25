<?php

namespace Tests\Feature;

use App\Models\ParentProfile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class DeleteAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migrations = [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2025_09_05_025405_create_permission_tables.php',
            'database/migrations/2025_09_05_081349_create_staff_table.php',
            'database/migrations/2026_01_14_151849_add_category_to_roles_table.php',
            'database/migrations/2025_09_09_033601_create_parent_profiles_table.php',
            'database/migrations/2026_10_11_183000_create_user_device_tokens_table.php',
            'database/migrations/2026_12_25_000001_add_soft_deletes_to_users_table.php',
        ];

        foreach ($migrations as $migrationPath) {
            Artisan::call('migrate', ['--path' => $migrationPath]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config()->set('jwt.secret', 'test-jwt-secret-key-for-delete-account-tests-1234567890');
    }

    public function test_delete_account_fails_with_wrong_password(): void
    {
        $user = User::factory()->create([
            'email' => 'wali.wrong@tamjid.or.id',
            'password' => Hash::make('password123'),
        ]);
        $token = JWTAuth::fromUser($user);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->deleteJson('/api/auth/account', [
            'password' => 'wrong-password',
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Password tidak sesuai.');

        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_delete_account_soft_deletes_user_anonymizes_email_clears_tokens_and_keeps_parent_profile(): void
    {
        $user = User::factory()->create([
            'email' => 'wali.delete@tamjid.or.id',
            'password' => Hash::make('password123'),
        ]);

        $parentProfile = ParentProfile::create([
            'kk' => '3528010101010001',
            'nik' => '3528010101010002',
            'user_id' => $user->id,
            'parent_as' => 'ayah',
            'first_name' => 'Ahmad',
            'last_name' => 'Wali',
            'gender' => 'L',
            'phone' => '081234567890',
            'email' => 'wali.delete@tamjid.or.id',
        ]);

        DB::table('user_device_tokens')->insert([
            'user_id' => $user->id,
            'token' => 'fcm-token-abc-123',
            'device_type' => 'android',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = JWTAuth::fromUser($user);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->deleteJson('/api/auth/account', [
            'password' => 'password123',
            'reason' => 'Sudah lulus',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Akun Anda berhasil dihapus.');

        $this->assertSoftDeleted('users', ['id' => $user->id]);

        $deletedUser = User::withTrashed()->find($user->id);
        $this->assertNotSame('wali.delete@tamjid.or.id', $deletedUser->email);
        $this->assertStringEndsWith('@deleted.local', $deletedUser->email);

        $this->assertDatabaseMissing('user_device_tokens', ['user_id' => $user->id]);
        $this->assertDatabaseHas('parent_profiles', ['id' => $parentProfile->id, 'deleted_at' => null]);

        // Login ulang dengan email asli harus ditolak
        $loginRes = $this->postJson('/api/auth/login', [
            'login' => 'wali.delete@tamjid.or.id',
            'password' => 'password123',
        ]);
        $loginRes->assertStatus(401);
    }

    public function test_superadmin_account_cannot_be_deleted_via_app(): void
    {
        $role = Role::create(['name' => 'superadmin', 'guard_name' => 'api']);
        $admin = User::factory()->create([
            'email' => 'superadmin@tamjid.or.id',
            'password' => Hash::make('password123'),
        ]);
        $admin->assignRole($role);

        $token = JWTAuth::fromUser($admin);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->deleteJson('/api/auth/account', [
            'password' => 'password123',
        ]);

        $res->assertStatus(403)
            ->assertJsonPath('status', 'error');

        $this->assertNotSoftDeleted('users', ['id' => $admin->id]);
    }
}
