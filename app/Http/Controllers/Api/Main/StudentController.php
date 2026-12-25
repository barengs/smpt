<?php

namespace App\Http\Controllers\Api\Main;

use App\Exports\StudentTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Resources\StudentResource;
use App\Imports\StudentsImport;
use App\Models\Room;
use App\Models\Student;
use App\Services\DataScopeService;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Maatwebsite\Excel\Facades\Excel;

/**
 * @tags Student Management
 *
 * APIs for managing student records including CRUD operations, photo uploads,
 * room assignments, and batch Excel/CSV imports.
 */
class StudentController extends Controller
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

            $query = Student::with(['program', 'hostel', 'parents', 'activeStudentCard']);

            // Scope berdasarkan program yang dapat diakses user
            $expectedInternalKey = config('services.bank_santri.internal_key')
                ?? env('BANK_SANTRI_INTERNAL_KEY')
                ?? env('INTERNAL_API_KEY', 'smpt-banksantri-internal-secret-2026');
            $providedInternalKey = $request->header('X-Internal-Key');
            $isInternal = ! empty($expectedInternalKey) && $providedInternalKey === $expectedInternalKey;

            $user = Auth::user();
            $programIds = $isInternal ? null : DataScopeService::getProgramIds($user);
            DataScopeService::applyProgramScope($query, $programIds);

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('nis', 'like', "%{$search}%")
                        ->orWhere('nik', 'like', "%{$search}%");
                });
            }

            $query->orderBy($sortBy, $sortOrder);

            // Use paginate to provide metadata and consistent data.data structure
            $students = $query->paginate($perPage);

            // OPTIMASI: Batch query untuk hindari N+1 (sebelumnya 2 query x N student = 30.000 query).
            // Sekarang hanya 2 query total untuk seluruh halaman data.
            $studentIds = $students->getCollection()->pluck('id')->filter()->values()->all();

            $currentRoomsMap = collect();
            $currentClassesMap = collect();

            if (! empty($studentIds)) {
                // Batch query current rooms (1 query untuk semua student di halaman ini)
                $currentRoomsMap = DB::table('student_room_assignments as sra')
                    ->join('rooms as r', 'r.id', '=', 'sra.room_id')
                    ->join('hostels as h', 'h.id', '=', 'r.hostel_id')
                    ->leftJoin('academic_years as ay', 'ay.id', '=', 'sra.academic_year_id')
                    ->whereIn('sra.student_id', $studentIds)
                    ->where('sra.is_active', true)
                    ->select([
                        'sra.student_id',
                        'sra.id', 'sra.start_date', 'sra.end_date', 'sra.notes',
                        'r.id as room_id', 'r.name as room_name', 'r.capacity as room_capacity',
                        'h.id as hostel_id', 'h.name as hostel_name',
                        'ay.id as academic_year_id', 'ay.year as academic_year',
                    ])
                    ->get()
                    ->keyBy('student_id');

                // Batch query current class dari Tarbiyah berdasarkan NIS
                $nisList = $students->getCollection()->pluck('nis')->filter()->values()->toArray();
                $currentClassesMap = \App\Services\TarbiyahSyncService::fetchCurrentClasses($nisList);
            }

            $students->getCollection()->each(function ($student) use ($currentRoomsMap, $currentClassesMap) {
                $student->current_room = $currentRoomsMap->get($student->id);
                $student->current_class = $student->nis ? ($currentClassesMap[$student->nis] ?? null) : null;
            });

            return new StudentResource('data ditemukan', $students, 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'No students found',
            ], 404);
        } catch (\Throwable $e) {
            Log::error('Student index error: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch students: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $student = Student::with(['program', 'hostel', 'parents', 'agreement'])->findOrFail($id);

            // Attach current room
            $currentRoom = DB::table('student_room_assignments as sra')
                ->join('rooms as r', 'r.id', '=', 'sra.room_id')
                ->join('hostels as h', 'h.id', '=', 'r.hostel_id')
                ->leftJoin('academic_years as ay', 'ay.id', '=', 'sra.academic_year_id')
                ->where('sra.student_id', $student->id)
                ->where('sra.is_active', true)
                ->select([
                    'sra.id', 'sra.start_date', 'sra.end_date', 'sra.notes',
                    'r.id as room_id', 'r.name as room_name', 'r.capacity as room_capacity',
                    'h.id as hostel_id', 'h.name as hostel_name',
                    'ay.id as academic_year_id', 'ay.year as academic_year',
                ])
                ->first();
            $student->current_room = $currentRoom;

            // Attach village, district, and regency/city names from indonesia_* tables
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
                    $student->village = $student->village ?: $region->village_name;
                    $student->district = $student->district ?: $region->district_name;
                    $student->regency = $region->regency_name;
                }
            }

            // Attach current class
            $currentClass = null;
            if (Schema::hasTable('student_classes') && Schema::hasTable('classrooms')) {
                $currentClass = DB::table('student_classes as sc')
                    ->join('classrooms as c', 'c.id', '=', 'sc.classroom_id')
                    ->leftJoin('educational_institutions as ei', 'ei.id', '=', 'sc.educational_institution_id')
                    ->leftJoin('class_groups as cg', 'cg.id', '=', 'sc.class_group_id')
                    ->leftJoin('academic_years as ay', 'ay.id', '=', 'sc.academic_year_id')
                    ->where('sc.student_id', $student->id)
                    ->where('sc.approval_status', 'disetujui')
                    ->orderBy('sc.created_at', 'desc')
                    ->select([
                        'sc.id',
                        'c.id as classroom_id',
                        'c.name as class_name',
                        'ei.id as institution_id',
                        'ei.institution_name as institution_name',
                        'cg.id as class_group_id',
                        'cg.name as class_group_name',
                        'ay.id as academic_year_id',
                        'ay.year as academic_year',
                    ])
                    ->first();
            }
            if (! $currentClass && ! empty($student->nis)) {
                $tarbiyahMap = \App\Services\TarbiyahSyncService::fetchCurrentClasses([$student->nis]);
                $currentClass = $tarbiyahMap[$student->nis] ?? null;
            }
            $student->current_class = $currentClass;

            return new StudentResource('data ditemukan', $student, 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch student: '.$th->getMessage(),
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            // Find the student
            $student = Student::findOrFail($id);

            // Validate the request
            $validator = Validator::make($request->all(), [
                'parent_id' => 'nullable|string',
                'nis' => 'required|string|max:20|unique:students,nis,'.$id,
                'period' => 'nullable|string|max:10',
                'nik' => 'nullable|string|max:16|unique:students,nik,'.$id,
                'kk' => 'nullable|string|max:16',
                'first_name' => 'required|string|max:255',
                'last_name' => 'nullable|string|max:255',
                'gender' => 'required|in:L,P',
                'address' => 'nullable|string',
                'born_in' => 'nullable|string|max:255',
                'born_at' => 'nullable|date',
                'last_education' => 'nullable|string|max:255',
                'village_id' => 'nullable|string', // Relaxed to handle code or ID
                'village' => 'nullable|string|max:255',
                'district' => 'nullable|string|max:255',
                'postal_code' => 'nullable|string|max:10',
                'phone' => 'nullable|string|max:15',
                'hostel_id' => 'nullable|exists:hostels,id',
                'program_id' => 'required|exists:programs,id',
                'status' => 'required|in:Tidak Aktif,Aktif,Tugas,Lulus,Dikeluarkan',
                'photo' => $request->hasFile('photo') ? 'image|mimes:jpeg,png,jpg,gif|max:2048' : 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Handle village_id resolution from code
            $data = $request->except('photo');
            if ($request->filled('village_id')) {
                $village = DB::table('indonesia_villages')
                    ->where('id', $request->village_id)
                    ->orWhere('code', $request->village_id)
                    ->first();
                if ($village) {
                    // Resolve to proper ID if found in the reference table
                    $data['village_id'] = $village->id;
                }
                // If not found, keep the raw value so existing data can still be saved
            }

            // Handle photo upload with Intervention Image
            $photoPath = $student->photo; // Keep existing photo by default
            if ($request->hasFile('photo')) {
                // Delete old photo if it exists
                if ($student->photo && Storage::disk('public')->exists($student->photo)) {
                    Storage::disk('public')->delete($student->photo);
                }

                // Upload and resize new photo using Intervention Image
                $image = new ImageManager(new Driver);
                $photo = $request->file('photo');
                $filename = time().'_'.$photo->getClientOriginalName();

                $resizedImage = $image->read($photo->getRealPath());
                // Resize image to a maximum of 800x800 while preserving aspect ratio
                $resizedImage->cover(800, 800, 'center');
                Storage::disk('public')->put('students/photos/'.$filename, (string) $resizedImage->encode());

                $photoPath = 'students/photos/'.$filename;
            }

            // Clean parent_id if present
            if (isset($data['parent_id'])) {
                $data['parent_id'] = $this->cleanNumericString($data['parent_id']);
            }

            // Update student data
            $updateData = $data;
            if ($photoPath) {
                $updateData['photo'] = $photoPath;
            }
            $student->update($updateData);

            // Load updated data with relationships
            $updatedStudent = Student::with(['program', 'hostel', 'parents'])->findOrFail($id);

            return new StudentResource('Data siswa berhasil diperbarui', $updatedStudent, 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], 422);
        } catch (QueryException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Database error: '.$e->getMessage(),
            ], 500);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update student: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    /**
     * Assign or move student to a room (tracks history)
     */
    public function assignRoom(Request $request, string $id)
    {
        try {
            $student = Student::findOrFail($id);

            $validator = Validator::make($request->all(), [
                'room_id' => 'required|exists:rooms,id',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'start_date' => 'required|date',
                'notes' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $room = Room::findOrFail($request->room_id);

            DB::beginTransaction();

            // Deactivate previous active assignment
            DB::table('student_room_assignments')
                ->where('student_id', $student->id)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'end_date' => $request->start_date,
                ]);

            // Create new assignment
            $assignmentId = DB::table('student_room_assignments')->insertGetId([
                'student_id' => $student->id,
                'room_id' => $room->id,
                'academic_year_id' => $request->academic_year_id,
                'start_date' => $request->start_date,
                'end_date' => null,
                'is_active' => true,
                'notes' => $request->notes,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Update student's hostel based on room
            $student->update([
                'hostel_id' => $room->hostel_id,
            ]);

            DB::commit();

            \App\Services\TarbiyahSyncService::syncStudent($student->fresh());

            $assignment = DB::table('student_room_assignments')->where('id', $assignmentId)->first();

            return response()->json([
                'success' => true,
                'message' => 'Penempatan kamar berhasil',
                'data' => $assignment,
            ], 201);
        } catch (ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Siswa atau kamar tidak ditemukan',
            ], 404);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], 422);
        } catch (QueryException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan penempatan kamar',
                'error' => $e->getMessage(),
            ], 500);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Riwayat penempatan kamar siswa
     */
    public function roomHistory(string $id)
    {
        try {
            $student = Student::findOrFail($id);

            $history = DB::table('student_room_assignments as sra')
                ->join('rooms as r', 'r.id', '=', 'sra.room_id')
                ->join('hostels as h', 'h.id', '=', 'r.hostel_id')
                ->leftJoin('academic_years as ay', 'ay.id', '=', 'sra.academic_year_id')
                ->where('sra.student_id', $student->id)
                ->orderByDesc('sra.start_date')
                ->select([
                    'sra.id', 'sra.start_date', 'sra.end_date', 'sra.is_active', 'sra.notes',
                    'r.id as room_id', 'r.name as room_name',
                    'h.id as hostel_id', 'h.name as hostel_name',
                    'ay.id as academic_year_id', 'ay.year as academic_year',
                ])
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Riwayat kamar siswa berhasil diambil',
                'data' => $history,
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Siswa tidak ditemukan',
            ], 404);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update Student Photo
     *
     * Upload or replace the profile photo for a specific student.
     * The system automatically converts any uploaded image (JPEG, PNG, GIF) to **WebP** format
     * and resizes it to 800x800px.
     *
     * @param  string  $id  Student ID
     *
     * @bodyParam photo file required The image file to upload. Max size: 2MB. Allowed formats: jpeg, png, jpg, gif.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Foto berhasil diperbarui",
     *   "data": {
     *     "id": 1,
     *     "first_name": "Ahmad",
     *     "photo": "students/photos/1700000000_profile.webp"
     *   }
     * }
     * @response 422 {
     *   "success": false,
     *   "message": "Validasi gagal",
     *   "errors": {
     *     "photo": ["The photo field must be an image."]
     *   }
     * }
     */
    public function updatePhoto(Request $request, string $id)
    {
        try {
            $student = Student::findOrFail($id);

            $validator = Validator::make($request->all(), [
                'photo' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors(),
                ], 422);
            }

            if ($request->hasFile('photo')) {
                // Delete old photo if it exists
                if ($student->photo && Storage::disk('public')->exists($student->photo)) {
                    Storage::disk('public')->delete($student->photo);
                }

                // Upload and resize new photo using Intervention Image
                $image = new ImageManager(new Driver);
                $photo = $request->file('photo');
                $safeBaseName = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($photo->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'photo';

                $resizedImage = $image->read($photo->getRealPath());
                // Resize image to a maximum of 800x800 while preserving aspect ratio
                $resizedImage->cover(800, 800, 'center');

                // Encode as WebP if supported by GD, otherwise fallback gracefully to JPEG
                if (function_exists('imagewebp')) {
                    $filename = time().'_'.$safeBaseName.'.webp';
                    $encoded = (string) $resizedImage->toWebp(80);
                } else {
                    $filename = time().'_'.$safeBaseName.'.jpg';
                    $encoded = (string) $resizedImage->toJpeg(85);
                }

                $path = 'students/photos/'.$filename;
                Storage::disk('public')->put($path, $encoded);

                // Update database
                $student->update(['photo' => $path]);

                return response()->json([
                    'success' => true,
                    'message' => 'Foto berhasil diperbarui',
                    'data' => $student,
                ], 200);
            }

            return response()->json([
                'success' => false,
                'message' => 'Tidak ada file foto yang diunggah',
            ], 400);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Siswa tidak ditemukan',
            ], 404);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui foto',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Import students from Excel or CSV file
     *
     * This endpoint allows batch importing of student data from Excel (.xlsx, .xls) or CSV files.
     * The import automatically validates data, checks for duplicate NIS, handles numeric string fields,
     * and records the authenticated staff member who performed the import.
     *
     * @bodyParam file file required The Excel or CSV file containing student data. Max size: 10MB. Allowed formats: .xlsx, .xls, .csv. Example: student_data.xlsx
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Import completed",
     *   "data": {
     *     "success_count": 95,
     *     "failure_count": 5,
     *     "total": 100,
     *     "errors": ["Row 5: NIS 12345 already exists - skipped"],
     *     "total_errors": 5
     *   }
     * }
     * @response 422 {
     *   "success": false,
     *   "message": "Validasi gagal",
     *   "errors": {"file": ["The file field is required."]}
     * }
     * @response 500 {
     *   "success": false,
     *   "message": "Gagal mengimpor data",
     *   "error": "Database connection error"
     * }
     */
    public function import(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240', // Max 10MB
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $file = $request->file('file');
            $import = new StudentsImport;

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
                ],
            ];

            if (count($warnings) > 0) {
                $response['data']['warnings'] = array_slice($warnings, 0, 50);
                $response['data']['total_warnings'] = count($warnings);
            }

            if (count($errors) > 0) {
                $response['data']['errors'] = array_slice($errors, 0, 50); // Limit to first 50 errors
                $response['data']['total_errors'] = count($errors);
                $response['message'] = 'Import completed with some errors';
            }

            return response()->json($response, 200);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimpor data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download Excel template for student import
     *
     * Downloads a pre-formatted Excel template file (.xlsx) with:
     * - All required and optional column headers
     * - One sample row with example data
     * - Bold headers and properly sized columns
     * - Ready to fill and upload for batch import
     *
     * The template includes columns: nis, first_name, last_name, gender, program_id, parent_id,
     * period, nik, kk, address, born_in, born_at, last_education, village_id, village, district,
     * postal_code, phone, hostel_id, status.
     *
     * Note: The user_id field is NOT included in the template as it is automatically assigned
     * from the authenticated staff member during import.
     *
     * @response 200 Binary file download (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet)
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
                new StudentTemplateExport,
                'student_import_template.xlsx'
            );
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengunduh template',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Export students data to Excel (Readable)
     *
     * @response 200 Binary file download
     */
    public function export()
    {
        return Excel::download(new \App\Exports\StudentReadableExport, 'laporan_siswa_'.date('Y-m-d_H-i-s').'.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Backup students data to CSV (Raw)
     *
     * @response 200 Binary file download
     */
    public function backup()
    {
        return Excel::download(new \App\Exports\StudentBackupExport, 'backup_siswa_'.date('Y-m-d_H-i-s').'.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Bulk move students to a room (tracks history)
     */
    public function bulkAssignRoom(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'student_ids' => 'required|array',
                'student_ids.*' => 'exists:students,id',
                'room_id' => 'required|exists:rooms,id',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'start_date' => 'required|date',
                'notes' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $room = Room::findOrFail($request->room_id);
            $studentIds = $request->student_ids;
            $startDate = $request->start_date;
            $academicYearId = $request->academic_year_id;
            $notes = $request->notes;

            DB::beginTransaction();

            foreach ($studentIds as $studentId) {
                // Deactivate previous active assignment
                DB::table('student_room_assignments')
                    ->where('student_id', $studentId)
                    ->where('is_active', true)
                    ->update([
                        'is_active' => false,
                        'end_date' => $startDate,
                    ]);

                // Create new assignment
                DB::table('student_room_assignments')->insert([
                    'student_id' => $studentId,
                    'room_id' => $room->id,
                    'academic_year_id' => $academicYearId,
                    'start_date' => $startDate,
                    'end_date' => null,
                    'is_active' => true,
                    'notes' => $notes,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Update student's hostel based on room
                DB::table('students')->where('id', $studentId)->update([
                    'hostel_id' => $room->hostel_id,
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Mutasi massal berhasil diproses untuk '.count($studentIds).' santri.',
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mutasi massal',
                'error' => $e->getMessage(),
            ], 500);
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

    /**
     * Get student finance account and transaction history.
     */
    public function getFinanceInfo(string $id)
    {
        try {
            $student = Student::findOrFail($id);
            $nis = $student->nis;

            if (! $nis) {
                return response()->json([
                    'success' => false,
                    'message' => 'NIS santri tidak ditemukan.',
                ], 404);
            }

            $bankUrl = config('services.bank_santri.url');
            $bankInternalKey = config('services.bank_santri.internal_key');

            // 1. Ambil info rekening
            $accountRes = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/account/{$nis}");

            $accountData = null;
            if ($accountRes->successful()) {
                $accountData = $accountRes->json('data');
            }

            // 2. Ambil riwayat transaksi (7 hari terakhir)
            $transactionsRes = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/account/{$nis}/transactions", [
                'per_page' => 100,
                'start_date' => now()->subDays(6)->toDateString(),
                'end_date' => now()->toDateString(),
            ]);

            $transactionsData = [];
            if ($transactionsRes->successful()) {
                $transactionsData = $transactionsRes->json('data.data') ?? [];
            }

            // 3. Ambil ringkasan tagihan & tunggakan
            $arrearsRes = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/account/{$nis}/arrears");

            $arrearsData = null;
            if ($arrearsRes->successful()) {
                $arrearsData = $arrearsRes->json('data');
            }

            return response()->json([
                'success' => true,
                'message' => 'Informasi keuangan berhasil diambil.',
                'data' => [
                    'account' => $accountData,
                    'transactions' => $transactionsData,
                    'arrears' => $arrearsData,
                ],
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data keuangan dari Bank Santri: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get payment packages available in bank-santri via proxy.
     */
    public function getPaymentPackages(Request $request, string $id)
    {
        try {
            $student = Student::findOrFail($id);
            $bankUrl = config('services.bank_santri.url');
            $bankInternalKey = config('services.bank_santri.internal_key');

            $res = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/payment-packages", [
                'is_active' => true,
                'per_page' => $request->query('per_page', 50),
            ]);

            if ($res->successful()) {
                return response()->json($res->json(), $res->status());
            }

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil paket pembayaran: '.($res->json('message') ?? 'Terjadi kesalahan pada Bank Santri'),
            ], $res->status());
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal terhubung ke Bank Santri: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get transaction item addons available in bank-santri via proxy.
     */
    public function getAddonItems(Request $request, string $id)
    {
        try {
            $student = Student::findOrFail($id);
            $bankUrl = config('services.bank_santri.url');
            $bankInternalKey = config('services.bank_santri.internal_key');

            $res = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/transaction-items/addons", [
                'is_active' => true,
                'all' => true,
            ]);

            if ($res->successful()) {
                return response()->json($res->json(), $res->status());
            }

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil item fasilitas: '.($res->json('message') ?? 'Terjadi kesalahan pada Bank Santri'),
            ], $res->status());
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal terhubung ke Bank Santri: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get top up history for a student via proxy.
     */
    public function getTopUpHistory(Request $request, string $id)
    {
        try {
            $student = Student::findOrFail($id);
            $nis = $student->nis;

            if (! $nis) {
                return response()->json([
                    'success' => false,
                    'message' => 'NIS santri tidak ditemukan.',
                ], 404);
            }

            $bankUrl = config('services.bank_santri.url');
            $bankInternalKey = config('services.bank_santri.internal_key');

            $res = Http::withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])->get("{$bankUrl}/api/internal/account/{$nis}/top-ups", [
                'per_page' => $request->query('per_page', 20),
            ]);

            if ($res->successful()) {
                return response()->json($res->json(), $res->status());
            }

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil riwayat top-up: '.($res->json('message') ?? 'Terjadi kesalahan pada Bank Santri'),
            ], $res->status());
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal terhubung ke Bank Santri: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Submit top up / payment proof via proxy to bank-santri.
     */
    public function submitTopUp(Request $request, string $id)
    {
        $validator = Validator::make($request->all(), [
            'payment_package_id' => 'nullable|integer',
            'addon_item_ids' => 'nullable',
            'amount' => 'required|numeric|min:10000',
            'payment_proof' => 'required|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $student = Student::findOrFail($id);
            $nis = $student->nis;

            if (! $nis) {
                return response()->json([
                    'success' => false,
                    'message' => 'NIS santri tidak ditemukan.',
                ], 404);
            }

            // Otorisasi: jika login sebagai wali, pastikan santri adalah miliknya
            $user = Auth::user();
            if ($user && $user->parent) {
                if ($student->parent_id !== $user->parent->nik) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda tidak memiliki hak akses untuk santri ini.',
                    ], 403);
                }
            }

            $bankUrl = rtrim((string) config('services.bank_santri.url'), '/');
            $bankInternalKey = config('services.bank_santri.internal_key');

            $file = $request->file('payment_proof');
            $extension = $file->guessExtension() ?: 'jpg';
            $originalName = $file->getClientOriginalName() ?: "proof.{$extension}";
            if (! pathinfo($originalName, PATHINFO_EXTENSION)) {
                $originalName .= ".{$extension}";
            }
            $mimeType = $file->getMimeType() ?: 'application/octet-stream';

            $postData = [
                'account_number' => $nis,
                'student_id' => (string) $student->id,
                'amount' => (string) $request->input('amount'),
                'notes' => (string) ($request->input('notes') ?? ''),
                'requested_by_type' => 'wali',
            ];

            if ($request->filled('payment_package_id')) {
                $postData['payment_package_id'] = (string) $request->input('payment_package_id');
            }

            if ($request->filled('addon_item_ids')) {
                $addons = $request->input('addon_item_ids');
                $postData['addon_item_ids'] = is_array($addons) ? json_encode($addons) : (string) $addons;
            }

            $response = Http::timeout(30)->withHeaders([
                'X-Internal-Key' => $bankInternalKey,
                'Accept' => 'application/json',
            ])
                ->attach(
                    'payment_proof',
                    file_get_contents($file->getRealPath()),
                    $originalName,
                    ['Content-Type' => $mimeType]
                )
                ->post("{$bankUrl}/api/internal/top-up/bank-transfer", $postData);

            if ($response->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => $response->json('message') ?? 'Bukti transfer berhasil dikirim. Menunggu verifikasi pihak bank.',
                    'data' => $response->json('data'),
                ], 201);
            }

            return response()->json([
                'success' => false,
                'message' => $response->json('message') ?? 'Gagal mengajukan top-up ke Bank Santri.',
                'errors' => $response->json('errors'),
            ], $response->status());

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan sistem: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Ambil riwayat pendidikan & kelas santri dari sistem Tarbiyah via internal Service-to-Service.
     * GET /api/main/student/{id}/education-history
     */
    public function getEducationHistory($id)
    {
        $student = Student::findOrFail($id);

        if (empty($student->nis)) {
            return response()->json([
                'status' => 'success',
                'message' => 'Santri belum memiliki NIS untuk riwayat akademik.',
                'data' => [
                    'nis' => null,
                    'current_class' => null,
                    'history' => [],
                    'reports' => [],
                ],
            ]);
        }

        $tarbiyahUrl = config('services.tarbiyah.url', 'http://127.0.0.1:8002');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');
        $freshCacheKey = "tarbiyah:education_history:fresh:{$student->nis}";
        $staleCacheKey = "tarbiyah:education_history:stale:{$student->nis}";

        if ($cachedData = Cache::get($freshCacheKey)) {
            return response()->json([
                'status' => 'success',
                'data' => $cachedData,
            ]);
        }

        try {
            $response = Http::timeout(6)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept' => 'application/json',
            ])->get("{$tarbiyahUrl}/api/internal/students/{$student->nis}/education-history");

            if ($response->successful()) {
                $data = $response->json('data');
                Cache::put($freshCacheKey, $data, now()->addMinutes(10));
                Cache::put($staleCacheKey, $data, now()->addHours(24));

                return response()->json([
                    'status' => 'success',
                    'data' => $data,
                ]);
            }

            if ($response->status() === 404) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Data santri belum tercatat di sistem Tarbiyah.',
                    'data' => [
                        'nis' => $student->nis,
                        'current_class' => null,
                        'history' => [],
                        'reports' => [],
                    ],
                ]);
            }

            Log::warning("Tarbiyah Education History: respon gagal status {$response->status()}", [
                'nis' => $student->nis,
                'body' => $response->body(),
            ]);

            if ($staleData = Cache::get($staleCacheKey)) {
                $staleData['is_offline'] = true;

                return response()->json([
                    'status' => 'warning',
                    'message' => 'Layanan Tarbiyah bermasalah. Menampilkan data cache terakhir.',
                    'data' => $staleData,
                ], 200);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengambil riwayat pendidikan dari Tarbiyah.',
                'data' => null,
            ], 502);

        } catch (\Exception $e) {
            Log::error('Tarbiyah Education History: error koneksi ke Tarbiyah', [
                'nis' => $student->nis,
                'error' => $e->getMessage(),
            ]);

            if ($staleData = Cache::get($staleCacheKey)) {
                $staleData['is_offline'] = true;

                return response()->json([
                    'status' => 'warning',
                    'message' => 'Layanan Tarbiyah (akademik) sedang tidak dapat dihubungi. Menampilkan data cache terakhir.',
                    'data' => $staleData,
                ], 200);
            }

            // Fail-safe: jika Tarbiyah down dan belum ada cache, kembalikan respon ramah tanpa mematikan UI
            return response()->json([
                'status' => 'warning',
                'message' => 'Layanan Tarbiyah (akademik) sedang tidak dapat dihubungi.',
                'data' => [
                    'nis' => $student->nis,
                    'current_class' => null,
                    'history' => [],
                    'reports' => [],
                    'is_offline' => true,
                ],
            ], 200);
        }
    }

    /**
     * Ambil riwayat presensi KBM santri dari sistem Tarbiyah via internal Service-to-Service.
     * GET /api/main/student/{id}/presences
     */
    public function getPresences(Request $request, $id)
    {
        $student = Student::findOrFail($id);
        $emptySummary = [
            'total' => 0,
            'hadir' => 0,
            'izin' => 0,
            'sakit' => 0,
            'alpa' => 0,
        ];

        if (empty($student->nis)) {
            return response()->json([
                'status' => 'success',
                'message' => 'Santri belum memiliki NIS untuk data presensi.',
                'data' => [
                    'nis' => null,
                    'summary' => $emptySummary,
                    'presences' => [],
                ],
            ]);
        }

        $perPage = min(max((int) $request->query('per_page', 50), 1), 200);
        $force = $request->boolean('force');

        $tarbiyahUrl = rtrim((string) config('services.tarbiyah.url', 'http://127.0.0.1:8002'), '/');
        $tarbiyahKey = config('services.tarbiyah.internal_key', 'smpt-tarbiyah-internal-secret-2026');
        $freshCacheKey = "tarbiyah:presences:fresh:{$student->nis}:{$perPage}";
        $staleCacheKey = "tarbiyah:presences:stale:{$student->nis}:{$perPage}";

        if (! $force && ($cachedData = Cache::get($freshCacheKey))) {
            return response()->json([
                'status' => 'success',
                'data' => $cachedData,
            ]);
        }

        try {
            $response = Http::timeout(6)->withHeaders([
                'X-Internal-Key' => $tarbiyahKey,
                'Accept' => 'application/json',
            ])->get("{$tarbiyahUrl}/api/internal/students/{$student->nis}/presences", [
                'per_page' => $perPage,
            ]);

            if ($response->successful()) {
                $data = $response->json('data');
                Cache::put($freshCacheKey, $data, now()->addMinutes(3));
                Cache::put($staleCacheKey, $data, now()->addHours(24));

                return response()->json([
                    'status' => 'success',
                    'data' => $data,
                ]);
            }

            if ($response->status() === 404) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Data presensi santri belum tercatat di sistem Tarbiyah.',
                    'data' => [
                        'nis' => $student->nis,
                        'summary' => $emptySummary,
                        'presences' => [],
                    ],
                ]);
            }

            Log::warning("Tarbiyah Presences: respon gagal status {$response->status()}", [
                'nis' => $student->nis,
                'body' => $response->body(),
            ]);

            if ($staleData = Cache::get($staleCacheKey)) {
                $staleData['is_offline'] = true;

                return response()->json([
                    'status' => 'warning',
                    'message' => 'Layanan Tarbiyah bermasalah. Menampilkan data presensi cache terakhir.',
                    'data' => $staleData,
                ], 200);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengambil data presensi dari Tarbiyah.',
                'data' => null,
            ], 502);
        } catch (\Exception $e) {
            Log::error('Tarbiyah Presences: error koneksi ke Tarbiyah', [
                'nis' => $student->nis,
                'error' => $e->getMessage(),
            ]);

            if ($staleData = Cache::get($staleCacheKey)) {
                $staleData['is_offline'] = true;

                return response()->json([
                    'status' => 'warning',
                    'message' => 'Layanan Tarbiyah (presensi) sedang tidak dapat dihubungi. Menampilkan data cache terakhir.',
                    'data' => $staleData,
                ], 200);
            }

            return response()->json([
                'status' => 'warning',
                'message' => 'Layanan Tarbiyah (presensi) sedang tidak dapat dihubungi.',
                'data' => [
                    'nis' => $student->nis,
                    'summary' => $emptySummary,
                    'presences' => [],
                    'is_offline' => true,
                ],
            ], 200);
        }
    }

    /**
     * Endpoint kompatibilitas: GET /api/main/presence?student_id={id}&per_page=50
     */
    public function getPresencesByQuery(Request $request)
    {
        $studentId = $request->query('student_id');
        if (empty($studentId)) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'nis' => null,
                    'summary' => [
                        'total' => 0,
                        'hadir' => 0,
                        'izin' => 0,
                        'sakit' => 0,
                        'alpa' => 0,
                    ],
                    'presences' => [],
                ],
            ]);
        }

        return $this->getPresences($request, $studentId);
    }
}
