<?php

namespace App\Http\Controllers;

use App\Models\Titik;
use App\Models\Tiang;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

class LandingController extends Controller
{
    private function normalizeProviderKey(string $value): string
    {
        $normalized = strtolower(trim($value));
        return preg_replace('/[^a-z0-9]/', '', $normalized) ?? '';
    }

    private function normalizeProviderName(?string $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, '/')) {
            $parts = array_filter(array_map('trim', explode('/', $raw)), fn($part) => $part !== '');
            $normalizedParts = array_values(array_filter(array_map(fn($part) => $this->normalizeProviderKey($part), $parts)));
            if ($normalizedParts && count(array_unique($normalizedParts)) === 1) {
                return $normalizedParts[0];
            }
        }

        return $this->normalizeProviderKey($raw);
    }

    /**
     * Show the public landing page with provider highlights.
     */
    public function index()
    {
        $latestSurvey = Titik::whereNotNull('tgl_survey')
            ->orderByDesc('tgl_survey')
            ->first();

        $stats = [
            'totalRecords' => Titik::count(),
            'uniqueProviders' => Tiang::distinct()->pluck('n_provider')
                ->map(fn($name) => $this->normalizeProviderName($name))
                ->filter(fn($name) => $name !== '')
                ->unique()
                ->count(),
            'coverageDistricts' => Titik::whereNotNull('kecamatan')
                ->distinct('kecamatan')
                ->count('kecamatan'),
            'coverageVillages' => Titik::whereNotNull('kelurahan')
                ->distinct('kelurahan')
                ->count('kelurahan'),
            // legacy values kept for backward compatibility
            'coverageCities' => Titik::whereNotNull('kota')
                ->distinct('kota')
                ->count('kota'),
            'coverageProvinces' => Titik::whereNotNull('provinsi')
                ->distinct('provinsi')
                ->count('provinsi'),
            'latestSurvey' => optional($latestSurvey?->tgl_survey)->format('Y-m-d'),
        ];

        $areas = Titik::query()
            ->select('kecamatan', 'kelurahan', DB::raw('COUNT(*) as total'))
            ->groupBy('kecamatan', 'kelurahan')
            ->get();

        return Inertia::render('Landing/Home', [
            'stats' => $stats,
            'permits' => $this->permitData([]),
            'areas' => $areas,
            'providerGroups' => $this->providerGroupData([]),
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
            'appName' => config('app.name'),
        ]);
    }

    /** Data perizinan per tiang: filter + halaman, untuk bagian bawah beranda. */
    public function permits(Request $request)
    {
        return response()->json($this->permitData($request->validate([
            'kecamatan' => 'nullable|string', 'kelurahan' => 'nullable|string', 'q' => 'nullable|string|max:100',
            'status' => 'nullable|in:berizin,tidak_berizin,kosong',
            'page' => 'nullable|integer|min:1',
        ])));
    }

    /** Ringkasan per provider, untuk bagian Data Provider di beranda. */
    public function providerGroups(Request $request)
    {
        return response()->json($this->providerGroupData($request->validate([
            'kecamatan' => 'nullable|string', 'kelurahan' => 'nullable|string', 'q' => 'nullable|string|max:100',
        ])));
    }

    private function filterTiang($q, array $v): void
    {
        if (!empty($v['kecamatan']) || !empty($v['kelurahan'])) {
            $q->whereIn('tiang.titik_id', Titik::query()->select('id')
                ->when($v['kecamatan'] ?? null, fn($t, $kec) => $t->where('kecamatan', $kec))
                ->when($v['kelurahan'] ?? null, fn($t, $kel) => $t->where('kelurahan', $kel)));
        }
        if (!empty($v['q'])) {
            $like = '%' . addcslashes($v['q'], '%_\\') . '%';
            $q->where(fn($w) => $w->where('tiang.n_provider', 'like', $like)
                ->orWhereIn('tiang.titik_id', Titik::query()->select('id')->where(fn($t) => $t->where('sijali', 'like', $like)
                    ->orWhere('kecamatan', 'like', $like)->orWhere('kelurahan', 'like', $like))));
        }
    }

    /** 3 query: agregat per provider, titik contoh, provider di jalan contoh. Contoh diutamakan yang punya nama jalan. */
    private function providerGroupData(array $v)
    {
        $base = Tiang::query()->join('titik', 'titik.id', '=', 'tiang.titik_id');
        $this->filterTiang($base, $v);

        $rows = (clone $base)->groupBy('tiang.n_provider')->toBase()->get([
            'tiang.n_provider',
            DB::raw('COUNT(*) as total'),
            DB::raw('MAX(CASE WHEN titik.sijali IS NOT NULL AND titik.x IS NOT NULL AND titik.y IS NOT NULL THEN titik.id END) as best_id'),
            DB::raw('MAX(CASE WHEN titik.sijali IS NOT NULL THEN titik.id END) as street_id'),
            DB::raw('MAX(titik.id) as any_id'),
        ]);

        // Variasi ejaan ("Link Net" / "LinkNet") dihitung sebagai satu provider
        $groups = $rows->groupBy(fn($r) => $this->normalizeProviderName($r->n_provider))->forget('')
            ->map(fn($g, $key) => [
                'key' => (string) $key,
                'label' => trim(explode('/', trim($g[0]->n_provider))[0]) ?: trim($g[0]->n_provider),
                'total' => (int) $g->sum('total'),
                'sample_id' => $g->max('best_id') ?? $g->max('street_id') ?? $g->max('any_id'),
            ]);

        $samples = Titik::findMany($groups->pluck('sample_id'), ['id', 'kecamatan', 'kelurahan', 'sijali', 'x', 'y'])->keyBy('id');
        $streetKey = fn($name) => strtolower(trim((string) $name));
        $streetTotals = (clone $base)->whereIn('titik.sijali', $samples->pluck('sijali')->filter()->unique()->values())
            ->distinct()->toBase()->get(['titik.sijali', 'tiang.n_provider'])
            ->groupBy(fn($r) => $streetKey($r->sijali))
            ->map(fn($g) => $g->map(fn($r) => $this->normalizeProviderName($r->n_provider))->filter()->unique()->count());

        return $groups->map(function ($g) use ($samples, $streetTotals, $streetKey) {
            $t = $samples[$g['sample_id']] ?? null;
            return [
                'key' => $g['key'],
                'label' => $g['label'],
                'total' => $g['total'],
                'sample' => [
                    'sijali' => $t?->sijali,
                    'street_total' => $streetTotals[$streetKey($t?->sijali)] ?? 0,
                    'kecamatan' => $t?->kecamatan,
                    'kelurahan' => $t?->kelurahan,
                    'maps_url' => $t?->x && $t?->y ? sprintf('https://www.google.com/maps?q=%s,%s', $t->y, $t->x) : null,
                ],
            ];
        })->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** 3 query: hitung per status, 12 baris tiang, titiknya. Total halaman diambil dari hitungan status. */
    private function permitData(array $v): array
    {
        $perPage = 12;
        $q = Tiang::query();
        $this->filterTiang($q, $v);

        $byStatus = (clone $q)->select('status_izin', DB::raw('COUNT(*) as total'))
            ->groupBy('status_izin')->pluck('total', 'status_izin');
        $counts = [
            'all' => (int) $byStatus->sum(),
            'berizin' => (int) ($byStatus['berizin'] ?? 0),
            'tidak_berizin' => (int) ($byStatus['tidak_berizin'] ?? 0),
        ];
        $counts['kosong'] = $counts['all'] - $counts['berizin'] - $counts['tidak_berizin'];

        $status = $v['status'] ?? null;
        $total = $counts[$status ?? 'all'];
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($v['page'] ?? 1), $lastPage);
        if ($status) {
            $q->where('status_izin', $status === 'kosong' ? null : $status);
        }

        return [
            'counts' => $counts,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'lastPage' => $lastPage,
            'list' => $q->with('titik:id,kecamatan,kelurahan,sijali,tgl_survey')
                ->latest('id')->forPage($page, $perPage)->get()
                ->map(fn(Tiang $t) => [
                    'id' => $t->id,
                    'provider' => $t->n_provider,
                    'kecamatan' => $t->titik?->kecamatan,
                    'kelurahan' => $t->titik?->kelurahan,
                    'jalan' => $t->titik?->sijali,
                    'status' => $t->status_izin,
                    'surveyed_at' => $t->titik?->tgl_survey?->format('Y-m-d'),
                ]),
        ];
    }

    /**
     * Full map view page.
     */
    /** Halaman peta: hanya opsi filter (query ringan); titik diambil lewat mapPoints() sesuai area yang tampil. */
    public function map()
    {
        return Inertia::render('Landing/Map', [
            'wilayah' => Titik::query()->whereNotNull('kelurahan')
                ->distinct()->orderBy('kecamatan')->orderBy('kelurahan')->get(['kecamatan', 'kelurahan']),
            'providerOptions' => Tiang::query()->distinct()->orderBy('n_provider')->pluck('n_provider'),
            'jalanOptions' => Titik::query()->whereNotNull('sijali')->distinct()->orderBy('sijali')->pluck('sijali'),
            'appName' => config('app.name'),
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
        ]);
    }

    /** Titik peta di dalam bbox + filter. Maksimal LIMIT titik; 'truncated' true jika ada yang terpotong. */
    public function mapPoints(Request $request)
    {
        $limit = 3000;
        $v = $request->validate([
            'west' => 'nullable|numeric', 'east' => 'nullable|numeric',
            'south' => 'nullable|numeric', 'north' => 'nullable|numeric',
            'kecamatan' => 'nullable|string', 'kelurahan' => 'nullable|string',
            'jalan' => 'nullable|string', 'provider' => 'nullable|string', 'q' => 'nullable|string|max:100',
            'status' => 'nullable|in:berizin,tidak_berizin,kosong',
        ]);

        $q = Titik::query()->whereNotNull('x')->whereNotNull('y');
        if (isset($v['west'], $v['east'], $v['south'], $v['north'])) {
            $q->whereBetween('x', [$v['west'], $v['east']])->whereBetween('y', [$v['south'], $v['north']]);
        }
        foreach (['kecamatan', 'kelurahan'] as $f) {
            if (!empty($v[$f])) $q->where($f, $v[$f]);
        }
        if (!empty($v['jalan'])) $q->where('sijali', $v['jalan']);
        // provider dan status harus cocok pada tiang yang sama
        if (!empty($v['provider']) || !empty($v['status'])) {
            $q->whereHas('tiang', function ($t) use ($v) {
                if (!empty($v['provider'])) $t->where('n_provider', $v['provider']);
                if (!empty($v['status'])) $t->where('status_izin', $v['status'] === 'kosong' ? null : $v['status']);
            });
        }
        if (!empty($v['q'])) {
            $like = '%' . addcslashes($v['q'], '%_\\') . '%';
            $q->where(fn($w) => $w->where('kecamatan', 'like', $like)->orWhere('kelurahan', 'like', $like)
                ->orWhere('sijali', 'like', $like)
                ->orWhereHas('tiang', fn($t) => $t->where('n_provider', 'like', $like)));
        }

        // 2 query total: providers + tiang (eager load)
        $rows = $q->with('tiang:id,titik_id,n_provider,odp,status_izin')
            ->select('id', 'kecamatan', 'kelurahan', 'kota', 'provinsi', 'utilitas', 'sijali', 'sijali_link', 'x', 'y', 'foto', 'tgl_survey')
            ->orderBy('id')->limit($limit + 1)->get();

        $points = $rows->take($limit)->map(fn(Titik $p) => [
            'id' => $p->id,
            'name' => $p->n_provider_label,
            'location' => collect([$p->kelurahan, $p->kecamatan, $p->kota, $p->provinsi])->filter()->implode(', '),
            'kecamatan' => $p->kecamatan,
            'kelurahan' => $p->kelurahan,
            'utilitas' => $p->utilitas,
            'odp' => $p->odp_label,
            'tiang' => $p->tiangList(),
            'sijali' => $p->sijali,
            'sijali_link' => $p->sijali_link,
            'surveyed_at' => $p->tgl_survey?->format('Y-m-d'),
            'coordinates' => ['lat' => (float) $p->y, 'lng' => (float) $p->x],
            'maps_url' => sprintf('https://www.google.com/maps?q=%s,%s', $p->y, $p->x),
            'foto' => $p->foto,
        ])->values();

        return response()->json(['points' => $points, 'truncated' => $rows->count() > $limit]);
    }
}
