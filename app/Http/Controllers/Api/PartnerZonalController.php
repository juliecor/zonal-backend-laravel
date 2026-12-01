<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ZonalValue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Partner API (behind the partner.key middleware): full zonal read access for
 * the company's other sites WITHOUT user login or token charging — the metered
 * /zonal-values endpoint stays untouched for app/website users.
 *
 *   GET /api/partner/zonal-values   street-level rows (paginated)
 *   GET /api/partner/zonal-summary  per-barangay min/median/max for a city
 *
 * Place name lists need no key — the public facets endpoints already serve
 * them (/api/facets/cities, /api/facets/barangays, /api/facets/city-province-index).
 */
class PartnerZonalController extends Controller
{
    private const SUMMARY_CACHE_TTL = 60 * 60 * 12; // 12h — BIR values rarely change
    private const SUMMARY_MAX_ROWS = 30000;         // same safety cap as PublicZonalStats

    /** Street-level rows. Mirrors ZonalValueController@index filters exactly. */
    public function values(Request $request)
    {
        $p = trim($request->string('province')->toString());
        if ($p === '') {
            return response()->json(['message' => 'province is required'], 400);
        }

        $q = ZonalValue::query()->where('province', $p);
        if ($c = trim($request->string('city')->toString())) {
            $q->where('city_municipality', $c);
        }
        if ($b = trim($request->string('barangay')->toString())) {
            $q->where('barangay', $b);
        }
        if ($cls = trim($request->string('classification_code')->toString())) {
            $q->where('classification_code', $cls);
        }
        if ($search = trim($request->string('q')->toString())) {
            $q->where(function ($w) use ($search) {
                $w->where('street_location', 'LIKE', "%{$search}%")
                  ->orWhere('vicinity', 'LIKE', "%{$search}%")
                  ->orWhere('barangay', 'LIKE', "%{$search}%");
            });
        }

        $sort = trim($request->string('sort')->toString());
        if ($sort === 'value_desc') {
            $q->orderByDesc('value_per_sqm');
        } elseif ($sort === 'value_asc') {
            $q->orderBy('value_per_sqm');
        } else {
            $q->orderBy('city_municipality')->orderBy('barangay')->orderBy('street_location');
        }

        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);
        $rows = $q->select([
            'id', 'province', 'city_municipality', 'barangay',
            'street_location', 'vicinity', 'classification_code', 'value_per_sqm',
        ])->paginate($perPage);

        return response()->json($rows)
            ->header('Cache-Control', 'public, max-age=3600, stale-while-revalidate=86400');
    }

    /**
     * Per-barangay value stats for one city — the one-call answer for a listing
     * page ("BIR zonal values in this barangay range from X to Y").
     */
    public function summary(Request $request)
    {
        $province = trim($request->string('province')->toString());
        $city = trim($request->string('city')->toString());
        $barangay = trim($request->string('barangay')->toString());
        if ($province === '' || $city === '') {
            return response()->json(['message' => 'province and city are required'], 400);
        }

        $key = 'partner:summary:' . md5(mb_strtolower("$province|$city"));
        $payload = Cache::remember($key, self::SUMMARY_CACHE_TTL, function () use ($province, $city) {
            return $this->buildSummary($province, $city);
        });

        if ($barangay !== '') {
            $needle = $this->norm($barangay);
            $payload['barangays'] = array_values(array_filter(
                $payload['barangays'],
                fn ($b) => $this->norm($b['barangay']) === $needle
            ));
        }

        return response()->json($payload)->header('Cache-Control', 'public, max-age=3600');
    }

    private function buildSummary(string $province, string $city): array
    {
        $rows = ZonalValue::where('province', $province)
            ->where('city_municipality', $city)
            ->where('value_per_sqm', '>', 0)
            ->limit(self::SUMMARY_MAX_ROWS)
            ->get(['barangay', 'classification_code', 'value_per_sqm']);

        $byBrgy = [];
        $all = [];
        foreach ($rows as $r) {
            $v = (float) $r->value_per_sqm;
            $b = trim((string) ($r->barangay ?? ''));
            $all[] = $v;
            if ($b === '') continue;
            $byBrgy[$b]['values'][] = $v;
            $cls = strtoupper(trim((string) ($r->classification_code ?? '')));
            if ($cls !== '') {
                $byBrgy[$b]['classes'][$cls] = ($byBrgy[$b]['classes'][$cls] ?? 0) + 1;
            }
        }

        $barangays = [];
        foreach ($byBrgy as $name => $g) {
            $vals = $g['values'];
            sort($vals);
            $classes = $g['classes'] ?? [];
            arsort($classes);
            $barangays[] = [
                'barangay' => $name,
                'count' => count($vals),
                'min' => $vals[0],
                'max' => $vals[count($vals) - 1],
                'median' => $this->median($vals),
                'classifications' => array_slice(array_keys($classes), 0, 6),
            ];
        }
        usort($barangays, fn ($a, $b) => strcmp($a['barangay'], $b['barangay']));

        sort($all);
        return [
            'ok' => true,
            'province' => $province,
            'city' => $city,
            'count' => count($all),
            'city_stats' => count($all) ? [
                'min' => $all[0],
                'max' => $all[count($all) - 1],
                'median' => $this->median($all),
            ] : null,
            'barangays' => $barangays,
        ];
    }

    /** @param float[] $sorted ascending-sorted values */
    private function median(array $sorted): float
    {
        $n = count($sorted);
        return $n % 2 ? $sorted[intdiv($n - 1, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;
    }

    private function norm(string $s): string
    {
        $s = mb_strtoupper($s);
        $s = preg_replace('/\(.*?\)/', '', $s);
        $s = str_replace('Ñ', 'N', $s);
        $s = preg_replace('/\bBRGY\.?\b|\bBARANGAY\b/', '', $s);
        $s = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
