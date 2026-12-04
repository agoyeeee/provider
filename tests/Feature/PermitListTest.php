<?php

namespace Tests\Feature;

use App\Models\Titik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermitListTest extends TestCase
{
    use RefreshDatabase;

    public function test_filter_search_and_pagination(): void
    {
        $jebres = Titik::create(['kecamatan' => 'Jebres', 'kelurahan' => 'Mojosongo', 'sijali' => 'Jl. Slamet']);
        $laweyan = Titik::create(['kecamatan' => 'Laweyan', 'kelurahan' => 'Pajang']);
        for ($i = 1; $i <= 13; $i++) {
            $jebres->tiang()->create(['n_provider' => "P$i", 'status_izin' => 'berizin']);
        }
        $laweyan->tiang()->create(['n_provider' => 'Telkom']);

        $this->getJson('/perizinan')->assertOk()
            ->assertJsonPath('counts', ['all' => 14, 'berizin' => 13, 'tidak_berizin' => 0, 'kosong' => 1])
            ->assertJsonPath('lastPage', 2)->assertJsonCount(12, 'list');
        $this->getJson('/perizinan?status=berizin&page=2')->assertJsonCount(1, 'list')->assertJsonPath('list.0.provider', 'P1');
        $this->getJson('/perizinan?status=kosong')->assertJsonPath('list.0.provider', 'Telkom');
        $this->getJson('/perizinan?kecamatan=Laweyan')->assertJsonPath('total', 1);
        $this->getJson('/perizinan?q=slamet')->assertJsonPath('total', 13);
        $this->getJson('/perizinan?q=telk&kecamatan=Jebres')->assertJsonPath('total', 0)->assertJsonPath('page', 1);
        $this->getJson('/perizinan?status=aktif')->assertUnprocessable();
    }
}
