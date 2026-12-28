<?php

namespace App\Http\Controllers\Api\Main;

use App\Models\User;
use App\Models\Student;
use Illuminate\Http\Request;
use App\Models\ParentProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use App\Http\Resources\ParentResource;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\ParentsImport;
use App\Exports\ParentTemplateExport;
use Exception;
use App\Exports\ParentReadableExport;
use App\Exports\ParentBackupExport;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

/**
 * @tags Parent Management
 *
 * APIs for managing parent/guardian profiles including CRUD operations,
 * batch Excel/CSV imports with automatic user account creation.
 */
class ParentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $search = $request->query('search');
            $perPage = $request->query('per_page', 25);
            $sortBy = $request->query('sort_by', 'created_at');
            $sortOrder = $request->query('sort_order', 'desc');

            $query = User::whereHas('parent')->with(['parent', 'roles']);

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhereHas('parent', function ($pq) use ($search) {
                          $pq->where('first_name', 'like', "%{$search}%")
                             ->orWhere('last_name', 'like', "%{$search}%")
                             ->orWhere('nik', 'like', "%{$search}%")
                             ->orWhere('kk', 'like', "%{$search}%");
                      });
                });
            }

            // Handle sort_by if it's a parent field
            if (in_array($sortBy, ['first_name', 'last_name', 'nik', 'kk'])) {
                $query->join('parent_profiles', 'users.id', '=', 'parent_profiles.user_id')
                      ->select('users.*')
                      ->orderBy('parent_profiles.' . $sortBy, $sortOrder);
            } else {
                $query->orderBy($sortBy, $sortOrder);
            }

            $parents = $query->paginate($perPage);

            return new ParentResource('data ditemukan', $parents, 200);
        } catch (ModelNotFoundException $e) {
            return response()->json('data tidak ada', 404);
        } catch (\Throwable $th) {
            return response()->json('An error occurred: ' . $th->getMessage(), 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'nik' => 'required|string|unique:parent_profiles,nik|max:16',
            'kk' => 'required|string|max:16',
            'gender' => 'required|in:L,P',
            'parent_as' => 'required|in:ayah,ibu',
            'card_address' => 'nullable|string|max:255',
            'domicile_address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:15',
            'email' => 'nullable|email|max:255',
            'occupation' => 'nullable|string|max:255',
            'education' => 'nullable|string|max:255',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        // run transaction
        DB::beginTransaction();

        try {
            // cek if nik dan kk sudah ada
            $ifKKExist = ParentProfile::where('kk', $request->kk)->first();
            if ($ifKKExist) {
                return new ParentResource('kk sudah ada', $ifKKExist->kk, 409);
            }

            $ifExist = ParentProfile::where('nik', $request->nik)->first();
            if ($ifExist) {
                return new ParentResource('nik sudah ada', $ifExist, 409);
            }

            $user = User::create([
                'name' => $request->first_name,
                'email' => $request->email,
                'password' => bcrypt($request->nik),
            ]);

            // Handle photo upload
            $photoPath = null;
            if ($request->hasFile('photo')) {
                $photo = $request->file('photo');
                $filename = time() . '_' . $photo->getClientOriginalName();
                $photoPath = $photo->storeAs('parents/photos', $filename, 'public');
            }

            $user->parentProfile()->create([
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'nik' => $request->nik,
                'kk' => $request->kk,
                'gender' => $request->gender,
                'parent_as' => $request->parent_as,
                'card_address' => $request->card_address,
                'domicile_address' => $request->domicile_address,
                'phone' => $request->phone,
                'email' => $request->email,
                'occupation_id' => $request->occupation,
                'education_id' => $request->education,
                'user_id' => $user->id,
                'photo' => $photoPath,
            ]);

            $user->syncRoles('user');

            DB::commit();

            return new ParentResource('data berhasil ditambahkan', $user, 201);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $e->errors(),
            ], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json('data tidak ditemukan', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json('terjadi kesalahan: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $parent = User::whereHas('parent')
                ->where('id', $id)
                ->with(['parent.education', 'parent.occupation', 'roles'])
                ->firstOrFail();

            $this->attachRegionNames(collect([$parent->parent]));
            $students = $this->fetchEnrichedStudentsForParent($parent->parent);

            $parent->students = $students;

            return new ParentResource('data ditemukan', $parent, 200);
        } catch (ModelNotFoundException $e) {
            return response()->json('data tidak ditemukan', 404);
        } catch (\Throwable $th) {
            return response()->json('An error occurred: ' . $th->getMessage(), 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        // Validate the request
        $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'nik' => 'required|string|max:16',
            'kk' => 'required|string|max:16',
            'gender' => 'required|in:L,P',
            'parent_as' => 'required|in:ayah,ibu',
            'card_address' => 'nullable|string|max:255',
            'domicile_address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:15',
            'email' => 'nullable|max:255',
            'occupation_id' => 'nullable',
            'education_id' => 'nullable',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        // Start transaction
        DB::beginTransaction();

        try {
            // Find the user and parent profile
            $user = User::whereHas('parent')->with('parent')->where('id', $id)->firstOrFail();
            $parentProfile = $user->parent;
            $oldNik = $parentProfile->nik;
            $newNik = $this->cleanNumericString($request->nik);
            $newKk = $this->cleanNumericString($request->kk);

            // Check if KK already exists for another parent
            $ifKKExist = ParentProfile::where('kk', $newKk)->where('id', '!=', $parentProfile->id)->first();
            if ($ifKKExist) {
                return new ParentResource('KK sudah digunakan oleh orang tua lain', null, 409);
            }

            // Check if NIK already exists for another parent
            $ifNikExist = ParentProfile::where('nik', $newNik)->where('id', '!=', $parentProfile->id)->first();
            if ($ifNikExist) {
                return new ParentResource('NIK sudah digunakan oleh orang tua lain', null, 409);
            }

            // Determine Email Logic
            // If the current User email matches the OLD NIK, it means they are using NIK as username.
            // We should update it to the NEW NIK.
            $isNikSynced = false;
            if ($user->email === $oldNik) {
                 // Check if new NIK is already used as email by another user
                 if (User::where('email', $newNik)->where('id', '!=', $user->id)->exists()) {
                     return response()->json(['message' => 'NIK (Username) sudah digunakan oleh pengguna lain'], 409);
                 }
                 $user->email = $newNik;
                 $isNikSynced = true;
            }

            // If request has explicit email, it overrides (or updates if they switched from NIK to email)
            // BUT: If we just synced NIK, and the request email is the OLD NIK (form value), ignore it.
            if ($request->filled('email') && $request->email !== $user->email) {
                 // If we synced NIK, and the request tries to set it back to Old NIK, skip this block
                 if (!($isNikSynced && $request->email === $oldNik)) {
                     // Check uniqueness
                     if (User::where('email', $request->email)->where('id', '!=', $user->id)->exists()) {
                         return response()->json(['message' => 'Email sudah digunakan oleh pengguna lain'], 409);
                     }
                     $user->email = $request->email;
                 }
            }

            $user->name = $request->first_name;
            $user->save();

            // Handle photo upload
            $photoPath = $parentProfile->photo; // Keep existing photo by default
            if ($request->hasFile('photo')) {
                // Delete old photo if it exists
                if ($parentProfile->photo && Storage::disk('public')->exists($parentProfile->photo)) {
                    Storage::disk('public')->delete($parentProfile->photo);
                }

                // Upload new photo
                $photo = $request->file('photo');
                $filename = time() . '_' . $photo->getClientOriginalName();
                $photoPath = $photo->storeAs('parents/photos', $filename, 'public');
            }

            // Update parent profile
            $parentProfile->update([
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'nik' => $newNik,
                'kk' => $newKk,
                'gender' => $request->gender,
                'parent_as' => $request->parent_as,
                'card_address' => $request->card_address,
                'domicile_address' => $request->domicile_address,
                'phone' => $request->phone,
                'email' => $request->email, // This is contact email in profile, separate from User login
                'occupation_id' => $request->occupation_id,
                'education_id' => $request->education_id,
                'photo' => $photoPath,
            ]);

            DB::commit();

            // Load updated data with relationships
            $updatedUser = User::whereHas('parent')
                ->where('id', $id)
                ->with(['parent.education', 'parent.occupation', 'roles'])
                ->first();

            return new ParentResource('Data orang tua berhasil diperbarui', $updatedUser, 200);

        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json('Data orang tua tidak ditemukan', 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation error',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json('Terjadi kesalahan: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update photo only for a parent profile.
     *
     * Converts uploaded image to WebP (quality 80) and resizes to 800×800px
     * using Intervention Image (GD driver), same as StudentController::updatePhoto.
     *
     * @param Request $request
     * @param string $id User ID
     */
    public function updatePhoto(Request $request, string $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'photo' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $user = User::whereHas('parent')->with('parent')->where('id', $id)->firstOrFail();
            $parentProfile = $user->parent;

            if ($request->hasFile('photo')) {
                // Delete old photo
                if ($parentProfile->photo && Storage::disk('public')->exists($parentProfile->photo)) {
                    Storage::disk('public')->delete($parentProfile->photo);
                }

                // Process with Intervention Image (GD driver)
                $manager = new ImageManager(new Driver());
                $photo   = $request->file('photo');
                $safeBaseName = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($photo->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'photo';

                // Read, resize to 800×800 (cover), encode to WebP quality 80 (with JPEG fallback)
                $image = $manager->read($photo->getRealPath());
                $image->cover(800, 800, 'center');

                if (function_exists('imagewebp')) {
                    $filename = time() . '_' . $safeBaseName . '.webp';
                    $encoded = (string) $image->toWebp(80);
                } else {
                    $filename = time() . '_' . $safeBaseName . '.jpg';
                    $encoded = (string) $image->toJpeg(85);
                }

                $path = 'parents/photos/' . $filename;
                Storage::disk('public')->put($path, $encoded);

                $parentProfile->update(['photo' => $path]);

                return response()->json([
                    'success' => true,
                    'message' => 'Foto wali santri berhasil diperbarui.',
                    'photo'   => $path,
                ], 200);
            }

            return response()->json([
                'success' => false,
                'message' => 'Tidak ada file foto yang diunggah.',
            ], 400);

        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Data wali santri tidak ditemukan.'], 404);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function getByNik($nik)
    {
        try {
            $parent = ParentProfile::where('nik', $nik)->first();

            if ($parent) {
                $this->attachRegionNames(collect([$parent]));
                $students = $this->fetchEnrichedStudentsForParent($parent);

                if ($students->isNotEmpty()) {
                    // Batch query kelas aktif santri dari Tarbiyah berdasarkan NIS
                    $nisList = $students->pluck('nis')->filter()->values()->toArray();
                    $currentClassesMap = \App\Services\TarbiyahSyncService::fetchCurrentClasses($nisList);

                    $students->each(function ($student) use ($currentClassesMap) {
                        $student->current_class = $student->nis ? ($currentClassesMap[$student->nis] ?? null) : null;
                    });
                }

                $parent->setRelation('student', $students);
            }

            return response()->json([
                'status' => 'success',
                'data' => $parent,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json('An error occurred: ' . $th->getMessage(), 500);
        }
    }

    /**
     * Fetch all students linked to a parent (by parent_id/NIK or valid 16-digit KK)
     * enriched with hostel, active room assignment, and region names.
     */
    protected function fetchEnrichedStudentsForParent(ParentProfile $parentProfile)
    {
        $nik = trim((string) $parentProfile->nik);
        $kk = trim((string) $parentProfile->kk);
        $hasValidKk = (bool) preg_match('/^[1-9]\d{15}$/', $kk);

        if ($nik === '' && ! $hasValidKk) {
            return collect();
        }

        $query = Student::with(['program', 'hostel', 'activeStudentCard']);

        $query->where(function ($q) use ($nik, $kk, $hasValidKk) {
            if ($nik !== '') {
                $q->where('parent_id', $nik);
                if ($hasValidKk) {
                    $q->orWhere('kk', $kk);
                }
            } else {
                $q->where('kk', $kk);
            }
        });

        $students = $query
            ->orderBy('first_name', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($students->isEmpty()) {
            return $students;
        }

        $studentIds = $students->pluck('id')->filter()->values()->all();

        // Batch query kamar aktif per santri
        $currentRoomsMap = collect();
        if (! empty($studentIds) && Schema::hasTable('student_room_assignments') && Schema::hasTable('rooms') && Schema::hasTable('hostels')) {
            $currentRoomsMap = DB::table('student_room_assignments as sra')
                ->join('rooms as r', 'r.id', '=', 'sra.room_id')
                ->join('hostels as h', 'h.id', '=', 'r.hostel_id')
                ->whereIn('sra.student_id', $studentIds)
                ->where('sra.is_active', true)
                ->select([
                    'sra.student_id',
                    'sra.id as assignment_id',
                    'r.id as room_id',
                    'r.name as room_name',
                    'h.id as hostel_id',
                    'h.name as hostel_name',
                ])
                ->get()
                ->keyBy('student_id');
        }

        $students->each(function ($student) use ($currentRoomsMap) {
            $student->current_room = $currentRoomsMap->get($student->id);
        });

        $this->attachRegionNames($students);

        return $students;
    }

    /**
     * Batch-attach village, district, and regency names from indonesia_* tables.
     */
    protected function attachRegionNames($items): void
    {
        if (! Schema::hasTable('indonesia_villages') || ! Schema::hasTable('indonesia_districts') || ! Schema::hasTable('indonesia_cities')) {
            return;
        }

        $villageIds = collect($items)
            ->filter()
            ->pluck('village_id')
            ->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
            ->map(fn ($v) => trim((string) $v))
            ->unique()
            ->values()
            ->all();

        if (empty($villageIds)) {
            return;
        }

        $regions = DB::table('indonesia_villages as v')
            ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
            ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
            ->where(function ($q) use ($villageIds) {
                $q->whereIn('v.id', $villageIds)
                  ->orWhereIn('v.code', $villageIds);
            })
            ->select([
                'v.id as village_id',
                'v.code as village_code',
                'v.name as village_name',
                'd.name as district_name',
                'c.name as regency_name',
            ])
            ->get();

        $regionMap = [];
        foreach ($regions as $region) {
            if ($region->village_id !== null) {
                $regionMap[(string) $region->village_id] = $region;
            }
            if ($region->village_code !== null) {
                $regionMap[(string) $region->village_code] = $region;
            }
        }

        foreach ($items as $item) {
            if (! $item || empty($item->village_id)) {
                continue;
            }
            $region = $regionMap[trim((string) $item->village_id)] ?? null;
            if (! $region) {
                continue;
            }

            $item->village = ($item->village ?? null) ?: $region->village_name;
            $item->district = ($item->district ?? null) ?: $region->district_name;
            $item->regency = ($item->regency ?? null) ?: $region->regency_name;
        }
    }

    /**
     * Import parents from Excel or CSV file
     *
     * This endpoint allows batch importing of parent data with automatic user account creation.
     * For each parent imported, the system automatically:
     * - Creates a user account with NIK as email/username
     * - Sets default password to "password"
     * - Assigns "user" role
     * - Validates NIK and KK uniqueness
     * - Handles numeric string fields correctly
     * - Uses database transactions for data integrity
     *
     * @param Request $request
     * @bodyParam file file required The Excel or CSV file containing parent data. Max size: 10MB. Allowed formats: .xlsx, .xls, .csv. Example: parent_data.xlsx
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Import completed",
     *   "data": {
     *     "success_count": 45,
     *     "failure_count": 5,
     *     "total": 50,
     *     "info": "User accounts created with NIK as email and default password: \"password\"",
     *     "errors": ["Row 3: NIK 12345 already exists - skipped"],
     *     "total_errors": 5
     *   }
     * }
     *
     * @response 422 {
     *   "success": false,
     *   "message": "Validasi gagal",
     *   "errors": {"file": ["The file field is required."]}
     * }
     *
     * @response 500 {
     *   "success": false,
     *   "message": "Gagal mengimpor data",
     *   "error": "Database transaction failed"
     * }
     */
    public function import(Request $request)
    {
        set_time_limit(1800); // Increase timeout to 30 minutes
        ini_set('memory_limit', '512M'); // Increase memory limit
        try {
            $validator = Validator::make($request->all(), [
                'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240', // Max 10MB
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors()
                ], 422);
            }

            $file = $request->file('file');
            $import = new ParentsImport();

            // Import the file
            Excel::import($import, $file);

            $errors = $import->getErrors();
            $warnings = $import->getWarnings();
            $successCount = $import->getSuccessCount();
            $failureCount = $import->getFailureCount();
            $skippedCount = $import->getSkippedCount();

            // Prepare response
            $response = [
                'success' => true,
                'message' => 'Import completed',
                'data' => [
                    'success_count' => $successCount,
                    'skipped_count' => $skippedCount,
                    'failure_count' => $failureCount,
                    'total' => $successCount + $failureCount + $skippedCount,
                    'info' => 'User accounts created with NIK as email and default password: "password"'
                ]
            ];

            if (count($warnings) > 0) {
                $response['data']['warnings'] = $warnings;
            }

            if (count($errors) > 0) {
                $response['data']['errors'] = $errors;
                $response['data']['total_errors'] = count($errors);
                $response['message'] = 'Import completed with some errors';
            }

            return response()->json($response, 200);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors()
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimpor data',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString() // Optional: for debugging
            ], 500);
        }
    }

    /**
     * Download Excel template for parent import
     *
     * Downloads a pre-formatted Excel template file (.xlsx) with:
     * - All required and optional column headers
     * - One sample row with example data
     * - Bold headers and properly sized columns
     * - Ready to fill and upload for batch import
     *
     * The template includes columns: nik, kk, first_name, last_name, gender, parent_as,
     * card_address, domicile_address, phone, email, occupation_id, education_id.
     *
     * Important Notes:
     * - NIK will be used as the email/username for the auto-created user account
     * - Default password "password" will be set for all imported parents
     * - "user" role will be automatically assigned
     * - Recommend implementing forced password change on first login
     *
     * @response 200 Binary file download (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet)
     *
     * @response 500 {
     *   "success": false,
     *   "message": "Gagal mengunduh template",
     *   "error": "File generation error"
     * }
     */
    public function downloadTemplate()
    {
        try {
            return Excel::download(
                new ParentTemplateExport(),
                'parent_import_template.xlsx'
            );
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengunduh template',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Export data parents to Excel (Human Readable)
     *
     * @response 200 Binary file download
     */
    public function export()
    {
        try {
            return Excel::download(new ParentReadableExport, 'parents_export_' . date('Y-m-d_H-i-s') . '.xlsx');
        } catch (\Throwable $th) {
            return response()->json(['message' => 'Gagal mengexport data: ' . $th->getMessage()], 500);
        }
    }

    /**
     * Backup data parents to CSV/Excel (Raw Data)
     *
     * @response 200 Binary file download
     */
    public function backup()
    {
        try {
            return Excel::download(new ParentBackupExport, 'parents_backup_' . date('Y-m-d_H-i-s') . '.csv');
        } catch (\Throwable $th) {
            return response()->json(['message' => 'Gagal membackup data: ' . $th->getMessage()], 500);
        }
    }

    /**
     * Clean numeric string field (removes whitespace, apostrophes, handles scientific notation)
     */
    private function cleanNumericString($value): ?string
    {
        if (empty($value) && $value !== '0' && $value !== 0) {
            return null;
        }

        $cleaned = (string) $value;
        $cleaned = ltrim($cleaned, "'");
        $cleaned = trim($cleaned);

        if (preg_match('/^[\d.]+E\+?\d+$/i', $cleaned)) {
            $cleaned = number_format((float) $cleaned, 0, '', '');
        }

        return $cleaned !== '' ? $cleaned : null;
    }
}
