<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/properties es público: sin sesión solo lo publicado y aprobado, y sin datos de contacto del dueño. */
class PropertyPublicIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtra_lo_oculto_y_no_expone_contacto(): void
    {
        $dueno = User::factory()->create(['role' => 'landlord']);
        $visible = Property::factory()->create(['user_id' => $dueno->id, 'visibility' => 'published', 'approval_status' => 'approved']);
        $oculta = Property::factory()->create(['user_id' => $dueno->id, 'visibility' => 'hidden', 'approval_status' => 'pending']);

        $r = $this->getJson('/api/properties?per_page=50&email=' . urlencode($dueno->email))->assertOk();
        $this->assertSame([$visible->id], collect($r->json('data'))->pluck('id')->all());
        $this->assertArrayNotHasKey('email', $r->json('data.0.user'));
        $this->assertArrayNotHasKey('phone', $r->json('data.0.user'));

        // El dueño con sesión ve también lo suyo oculto.
        $ids = collect($this->actingAs($dueno, 'api')->getJson('/api/properties?per_page=50')->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($oculta->id));
    }

    public function test_detalle_oculto_solo_para_su_dueno(): void
    {
        $dueno = User::factory()->create(['role' => 'landlord']);
        $otro = User::factory()->create(['role' => 'tenant']);
        $visible = Property::factory()->create(['user_id' => $dueno->id, 'visibility' => 'published', 'approval_status' => 'approved']);
        $oculta = Property::factory()->create(['user_id' => $dueno->id, 'visibility' => 'hidden', 'approval_status' => 'pending']);

        $r = $this->getJson("/api/properties/{$visible->id}")->assertOk();
        $this->assertArrayNotHasKey('email', $r->json('data.user'));
        $this->getJson("/api/properties/{$oculta->id}")->assertNotFound();
        $this->actingAs($otro, 'api')->getJson("/api/properties/{$oculta->id}")->assertNotFound();
        $this->actingAs($dueno, 'api')->getJson("/api/properties/{$oculta->id}")->assertOk();
    }
}
