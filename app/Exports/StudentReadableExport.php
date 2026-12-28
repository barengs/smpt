<?php

namespace App\Exports;

use App\Models\Student;
use App\Services\RegionResolverService;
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
        RegionResolverService::attachToMany($students);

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

        $villageName = $student->village ?: '-';
        $districtName = $student->district ?: '-';
        $regencyName = $student->regency ?: '-';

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
