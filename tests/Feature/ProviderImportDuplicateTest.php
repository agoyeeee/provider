<?php

namespace Tests\Feature;

use App\Models\Titik;
use App\Services\ProviderImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProviderImportDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $providers, string $odp, string $izin, $jml): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ProviderImportService::HEADERS,
            ['Jawa Tengah', 'Surakarta', 'Jebres', 'Jebres', '3372041004', 'Tiang Provider',
                $providers, $odp, $izin, 'JB1', '', '110.8411500', '-7.5555400', 'JB453', '2026-10-05', $jml],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.xlsx';
        (new Xlsx($book))->save($path);
        return $path;
    }

    public function test_same_provider_twice_in_one_cell_creates_two_tiang(): void
    {
        $service = app(ProviderImportService::class);
        $path = $this->file(
            'Telkom, Link Net, Telkom',
            'Telkom Ada, Link Net Tidak Ada, Telkom Tidak Ada',
            'Telkom Berizin, Link Net Tidak Berizin, Telkom Tidak Berizin',
            3
        );

        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $service->commit($path, false, null));
        $tiang = Titik::first()->tiang()->orderBy('id')->get(['n_provider', 'odp', 'status_izin'])->toArray();
        $this->assertSame([
            ['n_provider' => 'Telkom', 'odp' => true, 'status_izin' => 'berizin'],
            ['n_provider' => 'Link Net', 'odp' => false, 'status_izin' => 'tidak_berizin'],
            ['n_provider' => 'Telkom', 'odp' => false, 'status_izin' => 'tidak_berizin'],
        ], $tiang);

        // import ulang (timpa) tidak menggandakan tiang
        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], $service->commit($path, true, null));
        $this->assertSame(3, Titik::first()->tiang()->count());
    }

    public function test_odp_count_must_match_duplicate_providers(): void
    {
        $row = app(ProviderImportService::class)
            ->analyze($this->file('Telkom, Telkom', 'Telkom Ada', '', 2))['rows'][0];

        $this->assertSame('error', $row['status']);
        $this->assertStringContainsString("ODP untuk 'telkom' harus ada 2x", implode(' ', $row['messages']));
    }
}
