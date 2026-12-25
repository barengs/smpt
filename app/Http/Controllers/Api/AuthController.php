<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteAccountRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class AuthController extends Controller
{
    /**
     * Create a new AuthController instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth:api', ['except' => ['login', 'register', 'refresh']]);
    }

    /**
     * Login user and create token
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(Request $request)
    {
        // Get the login input (either email or name)
        $login = $request->input('login');
        $password = $request->input('password');

        $user = null;
        if (is_numeric($login)) {
            // 1. Try to find user by email (in case email column stores NIK)
            $user = User::where('email', $login)->first();

            // 2. Try to find user by parent NIK
            if (!$user) {
                $user = User::whereHas('parent', function ($query) use ($login) {
                    $query->where('nik', $login);
                })->first();
            }

            // 3. Try to find user by parent PHONE NUMBER (Nomor HP Wali Santri)
            if (!$user) {
                $user = User::whereHas('parent', function ($query) use ($login) {
                    $query->where('phone', $login);
                })->first();
            }

            // 4. Try to find user by staff NIK
            if (!$user) {
                $user = User::whereHas('staff', function ($query) use ($login) {
                    $query->where('nik', $login);
                })->first();
            }

            // 5. Try to find user by staff PHONE NUMBER
            if (!$user) {
                $user = User::whereHas('staff', function ($query) use ($login) {
                    $query->where('phone', $login);
                })->first();
            }
        }

        // If a user is resolved, attempt login with their email
        if ($user) {
            $token = auth()->attempt(['email' => $user->email, 'password' => $password]);
        } else {
            // Fallback to original logic if no user found
            $field = (filter_var($login, FILTER_VALIDATE_EMAIL) || is_numeric($login)) ? 'email' : 'name';
            $token = auth()->attempt([$field => $login, 'password' => $password]);
        }

        if (! $token) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $user = auth()->user();
        if ($user->hasRole('orangtua'))
        {
            $user->profile = $user->parent;
        } else {
            $user->profile = $user->staff;
        }

        return $this->respondWithToken($token, $user);
    }

    /**
     * Get the authenticated User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    /**
     * Get the authenticated User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me()
    {
        $user = auth()->user();
        if ($user->hasRole('orangtua')) {
            $user->profile = $user->parent; // Attach parent profile if user is a parent
        } else {
            $user->profile = $user->staff; // Attach employee profile if user is a teacher
        }
        
        // Transform user to array and add permissions
        $userData = $user->toArray();
        $userData['permissions'] = $user->getAllPermissions()->pluck('name');
        
        return response()->json(['data' => $userData]);
    }

    /**
     * Log the user out (Invalidate the token).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout()
    {
        auth()->logout();

        return response()->json(['message' => 'Successfully logged out']);
    }

    /**
     * Refresh a token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function refresh()
    {
        return $this->respondWithToken(auth()->refresh(), auth()->user());
    }

    /**
     * SSO Handover to Bank Santri.
     * Generates a token and redirects to Bank Santri.
     *
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function ssoHandover()
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        // Get the primary role - optimized retrieval
        $role = $user->getRoleNames()->first() ?? 'staff';

        // Generate token with custom claims
        $token = auth()->claims([
            'role' => $role,
            'name' => $user->name,
            'email' => $user->email,
        ])->fromUser($user);

        $bankUrl = config('app.bank_santri_url', env('BANK_SANTRI_URL', 'http://localhost:8001'));
        
        return redirect()->away($bankUrl . '/auth/sso?token=' . $token);
    }

    /**
     * Change user password.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|min:6|confirmed',
        ]);

        $user = auth()->user();

        if (!\Illuminate\Support\Facades\Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'Password saat ini tidak sesuai.'
            ], 400);
        }

        $user->password = \Illuminate\Support\Facades\Hash::make($request->new_password);
        $user->save();

        return response()->json([
            'message' => 'Password berhasil diubah.'
        ]);
    }

    /**
     * Update authenticated user profile.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateProfile(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'phone' => 'nullable|string|max:20',
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
        ]);

        $user->name = trim($request->name);
        $user->email = trim($request->email);
        $user->save();

        // Update relasi parent_profile jika ada
        if ($user->parent) {
            $nameParts = explode(' ', trim($request->name), 2);
            $firstName = $nameParts[0];
            $lastName = isset($nameParts[1]) ? $nameParts[1] : null;

            $parentUpdateData = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => trim($request->email),
            ];
            if ($request->has('phone')) {
                $parentUpdateData['phone'] = $request->phone ? trim($request->phone) : null;
            }
            $user->parent->update($parentUpdateData);
        } elseif ($request->filled('phone')) {
            $nameParts = explode(' ', trim($request->name), 2);
            $user->parent()->create([
                'first_name' => $nameParts[0],
                'last_name' => $nameParts[1] ?? null,
                'email' => trim($request->email),
                'phone' => trim($request->phone),
                'nik' => $user->email,
                'kk' => $user->email,
            ]);
        }

        // Muat relasi terbaru
        $user->load('parent');
        if ($user->hasRole('orangtua')) {
            $user->profile = $user->parent;
        } else {
            $user->profile = $user->staff;
        }

        $userData = $user->toArray();
        $userData['permissions'] = $user->getAllPermissions()->pluck('name');

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
            'data' => $userData,
        ]);
    }

    /**
     * Delete (soft-delete & anonymize email) the authenticated user account.
     */
    public function deleteAccount(DeleteAccountRequest $request)
    {
        $user = auth()->user();
        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! Hash::check($request->input('password'), $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Password tidak sesuai.',
            ], 422);
        }

        if ($user->isSuperAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun Super Admin tidak dapat dihapus melalui aplikasi.',
            ], 403);
        }

        DB::transaction(function () use ($user) {
            if (Schema::hasTable('user_device_tokens')) {
                DB::table('user_device_tokens')
                    ->where('user_id', $user->id)
                    ->delete();
            }

            $user->email = 'deleted_' . $user->id . '_' . now()->timestamp . '@deleted.local';
            $user->save();

            $user->delete();
        });

        try {
            auth('api')->logout();
        } catch (\Throwable $e) {
            // Abaikan jika token sudah tidak dapat di-invalidate
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Akun Anda berhasil dihapus.',
        ]);
    }

    /**
     * Get the token array structure.
     *
     * @param  string $token
     * @param  \App\Models\User $user
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function respondWithToken($token, $user)
    {
        // Transform user to array and add permissions
        $userData = $user->toArray();
        $userData['permissions'] = $user->getAllPermissions()->pluck('name');

        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'user' => $userData
        ]);
    }
}
