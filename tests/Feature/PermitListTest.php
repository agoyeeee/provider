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

    public function test_provider_groups_are_aggregated(): void
    {
        $jalan = Titik::create(['kecamatan' => 'Jebres', 'kelurahan' => 'Mojosongo', 'sijali' => 'Jl. Slamet', 'x' => 110.8, 'y' => -7.5]);
        $tanpaJalan = Titik::create(['kecamatan' => 'Laweyan', 'kelurahan' => 'Pajang']);
        $jalan->tiang()->create(['n_provider' => 'Link Net']);
        $jalan->tiang()->create(['n_provider' => 'Telkom']);
        $tanpaJalan->tiang()->create(['n_provider' => 'LinkNet']);

        $this->getJson('/data-provider')->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.key', 'linknet')->assertJsonPath('0.total', 2)
            ->assertJsonPath('0.sample.sijali', 'Jl. Slamet')->assertJsonPath('0.sample.street_total', 2);
        $this->getJson('/data-provider?kecamatan=Laweyan')->assertJsonCount(1)->assertJsonPath('0.total', 1);
        $this->getJson('/data-provider?q=telk')->assertJsonCount(1)->assertJsonPath('0.key', 'telkom');
        $this->getJson('/data-provider?q=zzz')->assertOk()->assertJsonCount(0);
        $this->get('/')->assertOk();
    }
}
