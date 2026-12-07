<?php

namespace App\Exports;

use App\Models\HolidayPeriod;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class HolidayReportExport implements FromArray, WithHeadings, WithStyles
{
    protected HolidayPeriod $period;

    public function __construct(HolidayPeriod $period)
    {
        $this->period = $period;
    }

    public function array(): array
    {
        $rows = DB::table('student_holiday_checks as shc')
            ->join('students as s', 's.id', '=', 'shc.student_id')
            ->leftJoin('hostels as h', 'h.id', '=', 's.hostel_id')
            ->leftJoin('student_room_assignments as sra', function ($join) {
                $join->on('sra.student_id', '=', 's.id')
                    ->where('sra.is_active', '=', true);
            })
            ->leftJoin('rooms as r', 'r.id', '=', 'sra.room_id')
            ->leftJoin('hostels as rh', 'rh.id', '=', 'r.hostel_id')
            ->where('shc.holiday_period_id', $this->period->id)
            ->selectRaw('
                COALESCE(rh.name, h.name, "Tanpa Asrama") as hostel_name,
                COALESCE(r.name, "-") as room_name,
                COUNT(DISTINCT shc.student_id) as total_santri,
                SUM(CASE WHEN shc.checkout_at IS NOT NULL THEN 1 ELSE 0 END) as checkout_count,
                SUM(CASE WHEN shc.checkin_at IS NOT NULL THEN 1 ELSE 0 END) as checkin_count
            ')
            ->groupBy(DB::raw('COALESCE(rh.name, h.name, "Tanpa Asrama")'), DB::raw('COALESCE(r.name, "-")'))
            ->orderBy('hostel_name')
            ->orderBy('room_name')
            ->get();

        $data = [];
        $no = 1;
        $sumTotal = 0;
        $sumCheckout = 0;
        $sumCheckin = 0;

        foreach ($rows as $row) {
            $total = (int) $row->total_santri;
            $checkout = (int) $row->checkout_count;
            $checkin = (int) $row->checkin_count;
            $notReturned = max(0, $checkout - $checkin);

            $sumTotal += $total;
            $sumCheckout += $checkout;
            $sumCheckin += $checkin;

            $data[] = [
                $no++,
                $row->hostel_name,
                $row->room_name,
                $total,
                $checkout,
                $checkin,
                $notReturned,
            ];
        }

        $data[] = [
            '',
            'TOTAL',
            '',
            $sumTotal,
            $sumCheckout,
            $sumCheckin,
            max(0, $sumCheckout - $sumCheckin),
        ];

        return $data;
    }

    public function headings(): array
    {
        return [
            'No',
            'Asrama',
            'Kamar',
            'Total Santri',
            'Sudah Pulang',
            'Sudah Kembali',
            'Belum Kembali',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $lastRow = $sheet->getHighestRow();
        return [
            1 => ['font' => ['bold' => true]],
            $lastRow => ['font' => ['bold' => true]],
        ];
    }
}
