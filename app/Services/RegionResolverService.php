<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RegionResolverService
{
    public static function hasRegionTables(): bool
    {
        return Schema::hasTable('indonesia_villages')
            && Schema::hasTable('indonesia_districts')
            && Schema::hasTable('indonesia_cities');
    }

    public static function normalizeVillageName(?string $value): string
    {
        $text = strtoupper(trim((string) $value));
        if ($text === '' || $text === '-') {
            return '';
        }

        $text = preg_replace('/^(DESA|DS\.?|KELURAHAN|KEL\.?)\s+/i', '', $text) ?? $text;
        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    public static function normalizeDistrictName(?string $value): string
    {
        $text = strtoupper(trim((string) $value));
        if ($text === '' || $text === '-') {
            return '';
        }

        $text = preg_replace('/^(KECAMATAN|KEC\.?)\s+/i', '', $text) ?? $text;
        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    public static function normalizeCityName(?string $value): string
    {
        $text = strtoupper(trim((string) $value));
        if ($text === '' || $text === '-') {
            return '';
        }

        $text = preg_replace(
            '/^(KABUPATEN|KAB\.?|KOTA\s+ADMINISTRASI|KOTA\s+ADM\.?|KOTA)\s+/i',
            '',
            $text
        ) ?? $text;

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    public static function isCityLikeText(?string $value): bool
    {
        $text = trim((string) $value);
        if ($text === '') {
            return false;
        }

        return (bool) preg_match('/^(KOTA|KABUPATEN|KAB\.?)\s+/i', $text);
    }

    /**
     * Resolve village_id, village, district, and regency accurately.
     *
     * @param  array<string, object>|null  $preloadedVillageMap
     * @return array{village_id: ?int, village: ?string, district: ?string, regency: ?string, is_village_id_valid: bool}
     */
    public static function resolve(
        $rawVillageId,
        ?string $rawVillage,
        ?string $rawDistrict,
        ?string $rawNik = null,
        ?array $preloadedVillageMap = null,
        ?string $rawAddress = null
    ): array {
        $villageText = self::cleanDisplayText($rawVillage);
        $districtText = self::cleanDisplayText($rawDistrict);
        $villageIdKey = ($rawVillageId !== null && trim((string) $rawVillageId) !== '')
            ? trim((string) $rawVillageId)
            : '';

        if (! self::hasRegionTables()) {
            return [
                'village_id' => is_numeric($villageIdKey) ? (int) $villageIdKey : null,
                'village' => $villageText,
                'district' => $districtText,
                'regency' => null,
                'is_village_id_valid' => false,
            ];
        }

        $normVillage = self::normalizeVillageName($villageText);
        $normDistrict = self::normalizeDistrictName($districtText);
        $districtIsCity = self::isCityLikeText($districtText);
        $cleanNik = preg_replace('/\D+/', '', trim((string) $rawNik)) ?? '';
        $nikDistrictCode = strlen($cleanNik) >= 6 ? substr($cleanNik, 0, 6) : '';
        $nikCityCode = strlen($cleanNik) >= 4 ? substr($cleanNik, 0, 4) : '';

        // 1. Validate village_id against textual village/district AND NIK before trusting it
        if ($villageIdKey !== '') {
            $row = $preloadedVillageMap !== null
                ? ($preloadedVillageMap[$villageIdKey] ?? null)
                : self::findVillageRowByIdOrCode($villageIdKey);

            if ($row) {
                $isCorruptAcehDefault = self::isCorruptDefaultAcehRow(
                    $row,
                    $villageIdKey,
                    $cleanNik,
                    $rawAddress
                );

                if ($isCorruptAcehDefault) {
                    // Clear polluted auto-filled template values so NIK fallback can resolve cleanly
                    if ($normVillage === 'KEUDE BAKONGAN' && $normDistrict === 'BAKONGAN') {
                        $villageText = null;
                        $districtText = null;
                        $normVillage = '';
                        $normDistrict = '';
                        $districtIsCity = false;
                    } elseif ($normVillage === '' && $normDistrict === '') {
                        // Reject village_id=1 even when village & district are blank
                        $row = null;
                    }
                }

                if ($row && ! ($isCorruptAcehDefault && $normVillage === '' && $normDistrict === '')) {
                    if (self::isVillageRowConsistent($row, $villageText, $districtText, $normVillage, $normDistrict, $districtIsCity)) {
                        return [
                            'village_id' => isset($row->village_id) ? (int) $row->village_id : null,
                            'village' => $villageText ?: ($row->village_name ?? null),
                            'district' => $districtIsCity
                                ? ($row->district_name ?? null)
                                : ($districtText ?: ($row->district_name ?? null)),
                            'regency' => $row->regency_name ?? null,
                            'is_village_id_valid' => true,
                        ];
                    }
                }
            }
        }

        // 2a. Resolve by textual village name (+ district/city/NIK disambiguation)
        if ($normVillage !== '') {
            $candidates = DB::table('indonesia_villages as v')
                ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
                ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                ->whereRaw('LOWER(v.name) = ?', [strtolower($normVillage)])
                ->select([
                    'v.id as village_id',
                    'v.code as village_code',
                    'v.name as village_name',
                    'd.code as district_code',
                    'd.name as district_name',
                    'c.code as city_code',
                    'c.name as regency_name',
                ])
                ->get();

            if ($candidates->isNotEmpty()) {
                $best = self::pickBestVillageCandidate(
                    $candidates,
                    $districtText,
                    $normDistrict,
                    $districtIsCity,
                    $nikDistrictCode,
                    $nikCityCode
                );

                if ($best) {
                    return [
                        'village_id' => isset($best->village_id) ? (int) $best->village_id : null,
                        'village' => $villageText ?: ($best->village_name ?? null),
                        'district' => ($districtText === null || $districtIsCity)
                            ? ($best->district_name ?? null)
                            : $districtText,
                        'regency' => $best->regency_name ?? null,
                        'is_village_id_valid' => false,
                    ];
                }
            }
        }

        // 2b. Resolve by textual district (or city-like text mistakenly stored in district)
        if ($districtText !== null) {
            if ($districtIsCity) {
                $city = self::findCityByNormalizedName(self::normalizeCityName($districtText));
                if ($city) {
                    $resolvedDistrict = null;
                    if ($nikCityCode !== '' && (string) $city->code === $nikCityCode && $nikDistrictCode !== '') {
                        $districtRow = DB::table('indonesia_districts')
                            ->where('code', $nikDistrictCode)
                            ->select(['name'])
                            ->first();
                        $resolvedDistrict = $districtRow->name ?? null;
                    }

                    return [
                        'village_id' => null,
                        'village' => $villageText,
                        'district' => $resolvedDistrict,
                        'regency' => $city->name ?? null,
                        'is_village_id_valid' => false,
                    ];
                }
            } elseif ($normDistrict !== '') {
                $districtCandidates = DB::table('indonesia_districts as d')
                    ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                    ->whereRaw('LOWER(d.name) = ?', [strtolower($normDistrict)])
                    ->select([
                        'd.code as district_code',
                        'd.name as district_name',
                        'c.code as city_code',
                        'c.name as regency_name',
                    ])
                    ->get();

                if ($districtCandidates->isNotEmpty()) {
                    $bestDistrict = null;
                    if ($districtCandidates->count() === 1) {
                        $bestDistrict = $districtCandidates->first();
                    } else {
                        $bestDistrict = $districtCandidates->first(
                            fn ($r) => $nikDistrictCode !== '' && (string) $r->district_code === $nikDistrictCode
                        ) ?? $districtCandidates->first(
                            fn ($r) => $nikCityCode !== '' && (string) $r->city_code === $nikCityCode
                        );
                    }

                    if ($bestDistrict) {
                        return [
                            'village_id' => null,
                            'village' => $villageText,
                            'district' => $districtText,
                            'regency' => $bestDistrict->regency_name ?? null,
                            'is_village_id_valid' => false,
                        ];
                    }
                }
            }
        }

        // 2c. Strict NIK fallback ONLY when both village and district are empty and NIK is 16 digits
        if ($normVillage === '' && $normDistrict === '' && strlen($cleanNik) === 16) {
            $districtRow = DB::table('indonesia_districts as d')
                ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
                ->where('d.code', $nikDistrictCode)
                ->select([
                    'd.name as district_name',
                    'c.name as regency_name',
                ])
                ->first();

            if ($districtRow) {
                return [
                    'village_id' => null,
                    'village' => null,
                    'district' => $districtRow->district_name ?? null,
                    'regency' => $districtRow->regency_name ?? null,
                    'is_village_id_valid' => false,
                ];
            }

            $cityRow = DB::table('indonesia_cities')
                ->where('code', $nikCityCode)
                ->select(['name'])
                ->first();

            if ($cityRow) {
                return [
                    'village_id' => null,
                    'village' => null,
                    'district' => null,
                    'regency' => $cityRow->name ?? null,
                    'is_village_id_valid' => false,
                ];
            }
        }

        return [
            'village_id' => null,
            'village' => $villageText,
            'district' => $districtIsCity ? null : $districtText,
            'regency' => null,
            'is_village_id_valid' => false,
        ];
    }

    /**
     * @param  array<string, object>|null  $preloadedVillageMap
     * @return array{village_id: ?int, village: ?string, district: ?string, regency: ?string, is_village_id_valid: bool}
     */
    public static function resolveForModel(object $model, ?array $preloadedVillageMap = null): array
    {
        return self::resolve(
            $model->village_id ?? null,
            $model->village ?? null,
            $model->district ?? null,
            $model->nik ?? null,
            $preloadedVillageMap,
            $model->address ?? null
        );
    }

    public static function attachToModel(object $model, ?array $preloadedVillageMap = null): void
    {
        $resolved = self::resolveForModel($model, $preloadedVillageMap);

        $model->village = $resolved['village'];
        $model->district = $resolved['district'];
        $model->regency = $resolved['regency'];
    }

    public static function attachToMany(iterable $models): void
    {
        $items = collect($models)->filter()->values();
        if ($items->isEmpty()) {
            return;
        }

        $villageMap = [];
        if (self::hasRegionTables()) {
            $villageIds = $items
                ->pluck('village_id')
                ->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
                ->map(fn ($v) => trim((string) $v))
                ->unique()
                ->values()
                ->all();

            if (! empty($villageIds)) {
                $rows = DB::table('indonesia_villages as v')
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
                        'd.code as district_code',
                        'd.name as district_name',
                        'c.code as city_code',
                        'c.name as regency_name',
                    ])
                    ->get();

                foreach ($rows as $row) {
                    if ($row->village_id !== null) {
                        $villageMap[(string) $row->village_id] = $row;
                    }
                    if ($row->village_code !== null) {
                        $villageMap[(string) $row->village_code] = $row;
                    }
                }
            }
        }

        foreach ($items as $item) {
            self::attachToModel($item, $villageMap);
        }
    }

    /**
     * Validate/repair village_id before saving to DB (update / Excel import).
     */
    public static function resolveVillageIdForSave(
        ?string $rawVillageId,
        ?string $villageText,
        ?string $districtText,
        ?string $nik = null,
        ?string $rawAddress = null
    ): ?int {
        $resolved = self::resolve($rawVillageId, $villageText, $districtText, $nik, null, $rawAddress);
        return $resolved['village_id'];
    }

    /**
     * Detect template-default village_id=1 (Keude Bakongan, Kab. Aceh Selatan)
     * mistakenly attached to non-Aceh students.
     */
    protected static function isCorruptDefaultAcehRow(
        object $row,
        string $villageIdKey,
        string $cleanNik,
        ?string $rawAddress
    ): bool {
        $isAcehFirstVillage = (string) ($row->city_code ?? '') === '1101'
            && ($villageIdKey === '1' || (int) ($row->village_id ?? 0) === 1);

        if (! $isAcehFirstVillage) {
            return false;
        }

        if (strlen($cleanNik) !== 16 || substr($cleanNik, 0, 2) === '11') {
            return false;
        }

        if ($rawAddress !== null && preg_match('/\b(aceh|bakongan)\b/i', $rawAddress)) {
            return false;
        }

        return true;
    }

    protected static function cleanDisplayText(?string $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '' || $text === '-') {
            return null;
        }
        return $text;
    }

    protected static function findVillageRowByIdOrCode(string $idOrCode): ?object
    {
        return DB::table('indonesia_villages as v')
            ->leftJoin('indonesia_districts as d', 'd.code', '=', 'v.district_code')
            ->leftJoin('indonesia_cities as c', 'c.code', '=', 'd.city_code')
            ->where('v.id', $idOrCode)
            ->orWhere('v.code', $idOrCode)
            ->select([
                'v.id as village_id',
                'v.code as village_code',
                'v.name as village_name',
                'd.code as district_code',
                'd.name as district_name',
                'c.code as city_code',
                'c.name as regency_name',
            ])
            ->first();
    }

    protected static function isVillageRowConsistent(
        object $row,
        ?string $villageText,
        ?string $districtText,
        string $normVillage,
        string $normDistrict,
        bool $districtIsCity
    ): bool {
        // (a) No textual village or district to contradict village_id
        if ($normVillage === '' && $normDistrict === '') {
            return true;
        }

        // (b) Village name matches
        if ($normVillage !== '' && $normVillage === self::normalizeVillageName($row->village_name ?? null)) {
            return true;
        }

        // (c) District name matches
        if ($normDistrict !== '' && ! $districtIsCity && $normDistrict === self::normalizeDistrictName($row->district_name ?? null)) {
            return true;
        }

        // (d) City-like text stored in district matches regency_name
        if ($districtIsCity) {
            $normInputCity = self::normalizeCityName($districtText);
            if ($normInputCity !== '' && $normInputCity === self::normalizeCityName($row->regency_name ?? null)) {
                return true;
            }
        }

        return false;
    }

    protected static function pickBestVillageCandidate(
        $candidates,
        ?string $districtText,
        string $normDistrict,
        bool $districtIsCity,
        string $nikDistrictCode,
        string $nikCityCode
    ): ?object {
        $normInputCity = $districtIsCity ? self::normalizeCityName($districtText) : '';

        $scored = $candidates->map(function ($row) use ($normDistrict, $districtIsCity, $normInputCity, $nikDistrictCode, $nikCityCode) {
            $score = 0;

            if (! $districtIsCity && $normDistrict !== '' && self::normalizeDistrictName($row->district_name ?? null) === $normDistrict) {
                $score += 100;
            }
            if ($districtIsCity && $normInputCity !== '' && self::normalizeCityName($row->regency_name ?? null) === $normInputCity) {
                $score += 80;
            }
            if ($nikDistrictCode !== '' && (string) ($row->district_code ?? '') === $nikDistrictCode) {
                $score += 60;
            }
            if ($nikCityCode !== '' && (string) ($row->city_code ?? '') === $nikCityCode) {
                $score += 40;
            }

            return ['row' => $row, 'score' => $score];
        })->sortByDesc('score')->values();

        $top = $scored->first();
        if (! $top) {
            return null;
        }

        if ($top['score'] > 0) {
            return $top['row'];
        }

        if ($normDistrict === '' && $candidates->count() === 1) {
            return $candidates->first();
        }

        return null;
    }

    protected static function findCityByNormalizedName(string $normCity): ?object
    {
        if ($normCity === '') {
            return null;
        }

        $rows = DB::table('indonesia_cities')
            ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($normCity) . '%'])
            ->select(['code', 'name'])
            ->get();

        return $rows->first(fn ($row) => self::normalizeCityName($row->name ?? null) === $normCity);
    }
}
