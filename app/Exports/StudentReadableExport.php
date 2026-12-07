<?php

namespace App\Exports;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StudentReadableExport implements FromCollection, WithHeadings, WithMapping, WithStyles
{
    /** @var array<string|int, object> */
    protected array $regionMap = [];

    /**
    * @return \Illuminate\Support\Collection
    */
    public function collection()
    {
        $students = Student::with(['program', 'hostel', 'parents', 'activeRoom'])->get();

        $villageIds = $students->pluck('village_id')->filter()->unique()->values();
        if ($villageIds->isNotEmpty() && Schema::hasTable('indonesia_villages')) {
            $regions = DB::table('indonesia_villages as v')
                ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
                ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                ->whereIn('v.id', $villageIds)
                ->orWhereIn('v.code', $villageIds)
                ->select([
                    'v.id as village_id',
                    'v.code as village_code',
                    'v.name as village_name',
                    'd.name as district_name',
                    'c.name as regency_name',
                ])
                ->get();

            foreach ($regions as $r) {
                $this->regionMap[(string) $r->village_id] = $r;
                $this->regionMap[(string) $r->village_code] = $r;
            }
        }

        return $students;
    }

    /**
     * @var Student $student
     */
    public function map($student): array
    {
        // Get active room name if exists
        $roomName = '-';
        if ($student->activeRoom->isNotEmpty()) {
            $roomName = $student->activeRoom->first()->name;
        }

        $region = $student->village_id ? ($this->regionMap[(string) $student->village_id] ?? null) : null;
        $villageName = $student->village ?: ($region->village_name ?? '-');
        $districtName = $student->district ?: ($region->district_name ?? '-');
        $regencyName = $region->regency_name ?? '-';

        $parentName = $student->parents
            ? (trim($student->parents->first_name . ' ' . ($student->parents->last_name ?? '')) ?: '-')
            : '-';

        return [
            $student->nis,
            trim($student->first_name . ' ' . ($student->last_name ?? '')),
            $student->gender == 'L' ? 'Laki-laki' : 'Perempuan',
            $student->born_in . ', ' . ($student->born_at ? $student->born_at->format('d-m-Y') : '-'),
            $student->program ? $student->program->name : '-',
            $student->hostel ? $student->hostel->name : '-',
            $roomName,
            $student->status,
            $student->address ?: '-',
            $villageName,
            $districtName,
            $regencyName,
            $parentName,
            $student->phone,
        ];
    }

    public function headings(): array
    {
        return [
            'NIS',
            'Nama Lengkap',
            'Jenis Kelamin',
            'TTL',
            'Program Pendidikan',
            'Asrama',
            'Kamar',
            'Status',
            'Alamat',
            'Desa',
            'Kecamatan',
            'Kabupaten/Kota',
            'Nama Wali Santri',
            'No. Telepon',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
