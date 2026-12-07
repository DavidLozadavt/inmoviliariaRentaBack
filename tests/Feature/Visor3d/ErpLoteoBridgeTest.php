<?php

namespace Tests\Feature\Visor3d;

use App\Models\Building;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Puente ERP → NexiLiving para proyectos de lotes: modelo 3D desde el plano y un inmueble por lote. */
class ErpLoteoBridgeTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $lotes, string $modelo = 'plano3d-a.glb'): array
    {
        return [
            'erp_ref' => 'vt:1:86',
            'name' => 'Lotes El Mirador',
            'city' => 'Popayán',
            'propietario' => ['email' => 'inmo@test.local', 'nombre' => 'Inmobiliaria Prueba', 'id_documento' => '900111222'],
            'modelo' => ['nombre' => $modelo, 'contenido' => base64_encode('glTF' . str_repeat("\0", 16))],
            'lotes' => $lotes,
        ];
    }

    private function enviar(array $payload, ?string $token = null)
    {
        return $this->postJson('/api/integration/loteos', $payload, ['X-Bridge-Token' => $token ?? config('services.bridge.token')]);
    }

    public function test_exige_el_token_del_puente(): void
    {
        $this->enviar($this->payload([]), 'otro')->assertStatus(401);
        $this->assertSame(0, Building::count());
    }

    public function test_crea_el_loteo_con_su_modelo_y_refleja_las_ventas(): void
    {
        Storage::fake('public');
        $lotes = [
            ['codigo' => 'M1-01', 'manzana' => 'M1', 'area' => 200, 'estado' => 'disponible', 'precio' => 85000000, 'publicado' => true],
            ['codigo' => 'M1-02', 'manzana' => 'M1', 'area' => 210, 'estado' => 'disponible', 'precio' => 85000000, 'publicado' => false],
        ];
        $r = $this->enviar($this->payload($lotes))->assertCreated()->assertJsonPath('unidades', 2);
        $this->assertStringContainsString('/visor/', $r->json('visor_url'));

        $b = Building::where('erp_ref', 'vt:1:86')->firstOrFail();
        $this->assertSame('lotes', $b->config['kind']);
        Storage::disk('public')->assertExists($b->config['model_path']);
        $lote = Property::where('building_id', $b->id)->where('unit_code', 'M1-01')->firstOrFail();
        $this->assertSame(['available', 'published', 'approved', 200], [$lote->commercial_status, $lote->visibility, $lote->approval_status, (int) $lote->area_m2]);
        $this->assertSame('hidden', Property::where('unit_code', 'M1-02')->value('visibility'));

        // Venta en el ERP + lote retirado + modelo nuevo: mismo loteo, sin duplicar.
        $primerModelo = $b->config['model_path'];
        $this->enviar($this->payload([['codigo' => 'M1-01', 'estado' => 'vendido', 'precio' => 90000000, 'publicado' => true]], 'plano3d-b.glb'))
            ->assertOk();
        $b->refresh();
        $this->assertSame(1, Building::count());
        $this->assertSame('sold', $lote->fresh()->commercial_status);
        $this->assertSame('hidden', Property::where('unit_code', 'M1-02')->value('visibility'));
        Storage::disk('public')->assertMissing($primerModelo);
        Storage::disk('public')->assertExists($b->config['model_path']);

        // El visor recibe la URL del modelo, no la ruta interna.
        $config = $this->actingAs($b->owner ?? \App\Models\User::find($b->user_id), 'api')->getJson("/api/buildings/{$b->id}/config")->assertOk()->json('data.config');
        $this->assertSame('lotes', $config['kind']);
        $this->assertArrayHasKey('model_url', $config);
        $this->assertArrayNotHasKey('model_path', $config);
    }

    public function test_rechaza_un_modelo_que_no_es_glb(): void
    {
        Storage::fake('public');
        $p = $this->payload([['codigo' => 'A-1', 'estado' => 'disponible']]);
        $p['modelo']['contenido'] = base64_encode('<html>no</html>');
        $this->enviar($p)->assertCreated();
        $this->assertArrayNotHasKey('model_path', Building::firstOrFail()->config);
    }
}
