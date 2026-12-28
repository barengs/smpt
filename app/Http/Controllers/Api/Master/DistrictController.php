<?php

namespace App\Http\Controllers\Api\Master;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Laravolt\Indonesia\Models\District;

class DistrictController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $districts = District::all();
            return response()->json([
                'status' => true,
                'message' => 'Districts retrieved successfully',
                'data' => $districts
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error retrieving districts',
                'error' => $e->getMessage()
            ]);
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
        //
    }

    /**
     * Find district (with city & province) by NIK prefix (first 6 digits = district code).
     */
    public function showByNik(string $nik)
    {
        try {
            $cleanNik = preg_replace('/\D+/', '', $nik) ?? '';
            $code = substr($cleanNik, 0, 6);
            $district = strlen($code) === 6
                ? District::with(['city.province'])->where('code', $code)->first()
                : null;

            return response()->json([
                'status' => 'success',
                'data' => $district
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
