<?php

namespace App\Http\Controllers;

use App\Models\Titik;
use App\Models\Tiang;
use App\Services\ProviderImportService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Inertia\Inertia;

class ProviderController extends Controller
{
    private const PREVIEW_LIMIT = 500;

    public function __construct(private ProviderImportService $import)
    {
    }

    /**
     * Build filtered provider query shared by index and export.
     */
    private function buildFilteredQuery(Request $request, array $relations = ['user', 'tiang'])
    {
        $query = Titik::with($relations);

        if ($request->filled('kecamatan')) {
            $query->where('kecamatan', $request->kecamatan);
        }
        if ($request->filled('kelurahan')) {
            $query->where('kelurahan', $request->kelurahan);
        }
        if ($request->filled('sijali')) {
            $query->where('sijali', $request->sijali);
        }
        if ($request->filled('n_provider')) {
            $query->whereHas('tiang', fn($q) => $q->where('n_provider', $request->n_provider));
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('provinsi', 'like', '%' . $search . '%')
                    ->orWhere('kota', 'like', '%' . $search . '%')
                    ->orWhere('kecamatan', 'like', '%' . $search . '%')
                    ->orWhere('kelurahan', 'like', '%' . $search . '%')
                    ->orWhere('sijali', 'like', '%' . $search . '%')
                    ->orWhereHas('tiang', fn($t) => $t->where('n_provider', 'like', '%' . $search . '%'));
            });
        }

        return $query;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = $this->buildFilteredQuery($request);

        // Statistik & id hasil filter dihitung di DB; hanya satu halaman yang dimuat ke memori
        $stats = [
            'total' => (clone $query)->count(),
            'totalKecamatan' => (clone $query)->whereNotNull('kecamatan')->distinct()->count('kecamatan'),
            'totalKelurahan' => (clone $query)->whereNotNull('kelurahan')->distinct()->count('kelurahan'),
            'totalProvider' => Tiang::whereIn('titik_id', (clone $query)->select('titik.id'))
                ->distinct()->count('n_provider'),
        ];
        $allIds = (clone $query)->pluck('titik.id');

        $perPage = in_array((int) $request->per_page, [5, 10, 25, 50]) ? (int) $request->per_page : 10;
        $paginator = $query->orderBy('created_at', 'desc')->paginate($perPage)->withQueryString();

        $providers = $paginator->getCollection()->map(function ($item) {
            return [
                'id' => $item->id,
                'provinsi' => $item->provinsi,
                'kota' => $item->kota,
                'kecamatan' => $item->kecamatan,
                'kelurahan' => $item->kelurahan,
                'k_ref_wil' => $item->k_ref_wil,
                'utilitas' => $item->utilitas,
                'n_provider' => $item->n_provider_label,
                'odp' => $item->odp_label,
                'tiang' => $item->tiangList(),
                'jml_tiang' => $item->tiang->count(),
                'sijali' => $item->sijali,
                'sijali_link' => $item->sijali_link,
                'x' => $item->x,
                'y' => $item->y,
                'foto' => $item->foto,
                'tgl_survey' => $item->tgl_survey?->format('Y-m-d'),
                'id_user' => $item->id_user,
                'user' => $item->user,
                'created_at' => $item->created_at,
                'updated_at' => $item->updated_at,
            ];
        });

        $users = User::select('id', 'name')->get();

        // Get unique values for filter dropdowns
        $filterOptions = [
            'kecamatan' => Titik::distinct()->whereNotNull('kecamatan')->orderBy('kecamatan')->pluck('kecamatan')->filter()->values(),
            'kelurahan' => Titik::distinct()->whereNotNull('kelurahan')->orderBy('kelurahan')->pluck('kelurahan')->filter()->values(),
            'wilayah' => Titik::query()
                ->whereNotNull('kecamatan')
                ->whereNotNull('kelurahan')
                ->distinct()
                ->orderBy('kecamatan')
                ->orderBy('kelurahan')
                ->get(['kecamatan', 'kelurahan']),
            'sijali' => Titik::distinct()->whereNotNull('sijali')->orderBy('sijali')->pluck('sijali')->filter()->values(),
            'n_provider' => Tiang::distinct()->orderBy('n_provider')->pluck('n_provider')->values(),
        ];

        return Inertia::render('Admin/ProviderView', [
            'providers' => $providers,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
            'stats' => $stats,
            'allIds' => $allIds,
            'users' => $users,
            'filterOptions' => $filterOptions,
            'filters' => $request->only(['kelurahan', 'kecamatan', 'sijali', 'n_provider', 'search']),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'kecamatan' => 'required|string|max:255',
            'kelurahan' => 'required|string|max:255',
            'utilitas' => 'nullable|string|max:255',
            'tiang' => 'required|array|min:1',
            'tiang.*.n_provider' => 'required|string|max:255',
            'tiang.*.odp' => 'nullable|boolean',
            'tiang.*.status_izin' => 'nullable|in:' . implode(',', Tiang::STATUS_IZIN),
            'sijali' => 'nullable|string|max:255',
            'x' => 'nullable|numeric',
            'y' => 'nullable|numeric',
            'foto' => 'nullable|string|max:255',
            'tgl_survey' => 'nullable|date',
        ]);

        $data = $request->only([
            'kecamatan',
            'kelurahan',
            'utilitas',
            'sijali',
            'x',
            'y',
            'foto',
            'tgl_survey',
        ]);

        // Wilayah tetap (hanya Surakarta); pemilik data = user yang login
        $data += ['provinsi' => 'Jawa Tengah', 'kota' => 'Surakarta', 'id_user' => $request->user()?->id];

        DB::transaction(function () use ($data, $request) {
            $provider = Titik::create($data);
            $this->syncTiang($provider, $request->input('tiang', []));
        });

        return redirect()->route('admin.provider.index')
            ->with('success', 'Data Provider berhasil ditambahkan');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $provider = Titik::findOrFail($id);

        $request->validate([
            'kecamatan' => 'required|string|max:255',
            'kelurahan' => 'required|string|max:255',
            'utilitas' => 'nullable|string|max:255',
            'tiang' => 'required|array|min:1',
            'tiang.*.n_provider' => 'required|string|max:255',
            'tiang.*.odp' => 'nullable|boolean',
            'tiang.*.status_izin' => 'nullable|in:' . implode(',', Tiang::STATUS_IZIN),
            'sijali' => 'nullable|string|max:255',
            'x' => 'nullable|numeric',
            'y' => 'nullable|numeric',
            'foto' => 'nullable|string|max:255',
            'tgl_survey' => 'nullable|date',
        ]);

        $data = $request->only([
            'kecamatan',
            'kelurahan',
            'utilitas',
            'sijali',
            'x',
            'y',
            'foto',
            'tgl_survey',
        ]);

        DB::transaction(function () use ($provider, $data, $request) {
            $provider->update($data);
            $this->syncTiang($provider, $request->input('tiang', []));
        });

        return redirect()->route('admin.provider.index')
            ->with('success', 'Data Provider berhasil diupdate');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $provider = Titik::findOrFail($id);

        // Delete photo if exists
        if ($provider->foto) {
            Storage::disk('public')->delete($provider->foto);
        }

        $provider->delete();

        return redirect()->route('admin.provider.index')
            ->with('success', 'Data Provider berhasil dihapus');
    }

    /**
     * Hapus banyak titik sekaligus. Tiang ikut terhapus lewat cascade FK.
     */
    public function bulkDestroy(Request $request)
    {
        $ids = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ])['ids'];

        $photos = Titik::whereIn('id', $ids)->whereNotNull('foto')->pluck('foto')->all();
        $deleted = Titik::whereIn('id', $ids)->delete();
        // foto dihapus setelah baris terhapus, agar tidak hilang kalau query gagal
        Storage::disk('public')->delete($photos);

        return redirect()->back()
            ->with('success', "{$deleted} data provider berhasil dihapus");
    }

    /**
     * Export data to Excel/CSV (supports kecamatan, kelurahan, n_provider, sijali, search filters)
     */
    public function export(Request $request)
    {
        // PhpSpreadsheet menyimpan semua sel di memory: 5.343 titik = ~120MB
        ini_set('memory_limit', '512M');

        $providers = $this->buildFilteredQuery($request, ['tiang'])
            ->orderBy('id')
            ->get();

        $book = $this->import->export($providers);

        $parts = array_filter([
            $request->filled('kecamatan') ? Str::slug($request->kecamatan) : null,
            $request->filled('kelurahan') ? Str::slug($request->kelurahan) : null,
            $request->filled('n_provider') ? Str::slug($request->n_provider) : null,
        ]);
        $suffix = $parts ? '_' . implode('_', $parts) : '';
        $filename = 'data_provider' . $suffix . '_' . now()->format('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $filename);
    }

    /**
     * Download template import (sheet Data + Petunjuk).
     */
    public function importTemplate()
    {
        $book = $this->import->template();

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 'template_import_provider.xlsx');
    }

    /**
     * Langkah 1: baca + periksa file, belum menyimpan data. File ditahan di storage sampai commit.
     */
    public function importPreview(Request $request)
    {
        $this->raiseImportLimits();
        $request->validate(['file' => 'required|file|mimes:xlsx,xls|max:20480']);

        $token = (string) Str::uuid();
        $path = $request->file('file')->storeAs('provider_imports', $token . '.xlsx', 'local');

        try {
            $analysis = $this->import->analyze(Storage::disk('local')->path($path));
        } catch (\Throwable $e) {
            Storage::disk('local')->delete([$path, $path . '.json']);
            return response()->json(['message' => $e instanceof \InvalidArgumentException ? $e->getMessage() : 'File tidak bisa dibaca: ' . $e->getMessage()], 422);
        }

        // Kirim baris bermasalah lebih dulu; batasi agar respons tetap ringan
        $order = ['error' => 0, 'duplikat' => 1, 'timpa' => 2, 'baru' => 3];
        $rows = collect($analysis['rows'])
            ->sortBy(fn($r) => $order[$r['status']])
            ->take(self::PREVIEW_LIMIT)
            ->map(fn($r) => Arr::only($r, ['row', 'status', 'label', 'messages']))
            ->values();

        return response()->json([
            'token' => $token,
            'summary' => $analysis['summary'],
            'rows' => $rows,
            'truncated' => $analysis['summary']['total'] > $rows->count(),
        ]);
    }

    /**
     * Langkah 2: simpan baris valid. Baris yang akan menimpa hanya disimpan jika allow_overwrite.
     */
    public function importCommit(Request $request)
    {
        $this->raiseImportLimits();
        $data = $request->validate([
            'token' => 'required|uuid',
            'allow_overwrite' => 'boolean',
        ]);

        $path = Storage::disk('local')->path('provider_imports/' . $data['token'] . '.xlsx');
        if (!file_exists($path)) {
            return response()->json(['message' => 'Sesi import kedaluwarsa. Upload ulang file.'], 422);
        }

        $result = $this->import->commit($path, (bool) ($data['allow_overwrite'] ?? false), $request->user()?->id);
        Storage::disk('local')->delete(['provider_imports/' . $data['token'] . '.xlsx', 'provider_imports/' . $data['token'] . '.xlsx.json']);

        return response()->json($result);
    }

    /**
     * Unduh baris error/duplikat dari file yang sudah dipreview.
     */
    public function importErrors(string $token)
    {
        $this->raiseImportLimits();
        abort_unless(Str::isUuid($token), 404);
        $path = Storage::disk('local')->path('provider_imports/' . $token . '.xlsx');
        abort_unless(file_exists($path), 404);

        $book = $this->import->errorReport($this->import->analyze($path));

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 'import_provider_perlu_diperbaiki.xlsx');
    }

    /** PhpSpreadsheet boros memory dan lambat: 7.772 titik = ~144MB, ~40 detik. */
    private function raiseImportLimits(): void
    {
        ini_set('memory_limit', '512M');
        set_time_limit(300);
    }

    /**
     * Ganti daftar tiang titik dengan input form. Form selalu mengirim semua tiang lengkap dengan status_izin,
     * jadi cukup hapus lalu buat ulang (provider yang sama boleh lebih dari satu tiang).
     */
    private function syncTiang(Titik $provider, array $rows): void
    {
        $provider->tiang()->delete();

        foreach ($rows as $row) {
            $provider->tiang()->create([
                'n_provider' => trim($row['n_provider']),
                'odp' => filter_var($row['odp'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'status_izin' => $row['status_izin'] ?: null,
            ]);
        }
    }
}
