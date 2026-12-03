<?php

namespace Tests\Feature;

use App\Models\Provider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapPointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_and_provider_must_match_the_same_tiang(): void
    {
        $campur = $this->titik(['Telkom' => 'tidak_berizin', 'Link Net' => 'berizin']);
        $kosong = $this->titik(['Telkom' => null]);

        $this->assertIds([$campur], ['status' => 'berizin']);
        $this->assertIds([$campur], ['status' => 'tidak_berizin']);
        $this->assertIds([$kosong], ['status' => 'kosong']);
        $this->assertIds([], ['status' => 'berizin', 'provider' => 'Telkom']);
        $this->assertIds([$campur, $kosong], ['provider' => 'Telkom']);
        $this->getJson('/peta/titik?status=aktif')->assertUnprocessable();
    }

    private function titik(array $tiang): int
    {
        $provider = Provider::create(['x' => 110.82, 'y' => -7.55]);
        foreach ($tiang as $nama => $izin) {
            $provider->tiang()->create(['n_provider' => $nama, 'status_izin' => $izin]);
        }
        return $provider->id;
    }

    private function assertIds(array $ids, array $query): void
    {
        $points = $this->getJson('/peta/titik?' . http_build_query($query))->assertOk()->json('points');
        $this->assertSame($ids, array_column($points, 'id'));
    }
}
