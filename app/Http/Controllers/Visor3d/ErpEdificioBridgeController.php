<?php

namespace App\Http\Controllers\Visor3d;

use App\Http\Controllers\Controller;
use App\Http\Requests\Visor3d\ErpEdificioRequest;
use App\Http\Requests\Visor3d\ErpLoteoRequest;
use App\Http\Requests\Visor3d\ErpRetiroRequest;
use App\Models\Building;
use App\Models\Property;
use App\Models\User;
use App\Services\Visor3d\UnitGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use App\Services\Visor3d\PanoramaService;

/**
 * Puente ERP → NexiLiving: el proyecto vertical configurado en NexiLiving Business
 * (ERP virtualt) crea o actualiza su edificio 3D aquí. Idempotente por `erp_ref`.
 * El ERP manda la estructura (torres, pisos, tipos) y el estado de cada unidad;
 * fotos, fachadas y recorridos se siguen editando en NexiLiving.
 */
class ErpEdificioBridgeController extends Controller
{
    private const ESTADOS = ['disponible' => 'available', 'reservado' => 'reserved', 'vendido' => 'sold'];
    public const TORRE_LOTES = 'L';

    public function sincronizar(ErpEdificioRequest $request, UnitGenerator $generador): JsonResponse
    {
        $dueno = $this->propietario($request->input('propietario'));

        [$building, $creado] = DB::transaction(function () use ($request, $dueno) {
            $building = Building::where('erp_ref', $request->input('erp_ref'))->first();
            $creado = ! $building;
            $building ??= new Building();
            $building->forceFill([
                'erp_ref' => $request->input('erp_ref'),
                'user_id' => $dueno->id,
                'name'    => $request->input('name'),
                'address' => $request->input('address'),
                'city'    => $request->input('city'),
            ]);
            // Lo que se editó en NexiLiving (fotos por torre, posición en el plano, planos de unidad) se conserva.
            $anterior = $building->config ?? [];
            $config = $request->input('config');
            foreach ($config['towers'] as $i => $t) {
                $previa = collect($anterior['towers'] ?? [])->firstWhere('code', $t['code']) ?? [];
                $config['towers'][$i] = $t + $previa;
            }
            foreach (['site', 'unit_plans', 'colors'] as $k) {
                if (! isset($config[$k]) && isset($anterior[$k])) {
                    $config[$k] = $anterior[$k];
                }
            }
            $building->config = $config;
            $building->config_version = ($building->config_version ?? 0) + 1;
            $building->public_token ??= Str::random(40);
            $building->save();

            $codigos = [];
            foreach ($request->input('unit_types', []) as $t) {
                $building->unitTypes()->updateOrCreate(['code' => $t['code']], $t);
                $codigos[] = $t['code'];
            }
            if ($request->has('unit_types')) {
                $building->unitTypes()->whereNotIn('code', $codigos)->delete();
            }

            return [$building, $creado];
        });

        $this->portada($building, $request->input('cover'));
        $generado = $generador->generate($building);

        $sinPosicion = [];
        $unidades = $building->units()->get()->keyBy(fn ($u) => "{$u->tower}|{$u->unit_code}");
        foreach ($request->input('unidades') as $u) {
            $prop = $unidades->get("{$u['tower']}|{$u['unit_code']}");
            if (! $prop) {
                $sinPosicion[] = "{$u['tower']}-{$u['unit_code']}";
                continue;
            }
            $estado = self::ESTADOS[$u['estado']];
            $prop->forceFill([
                'commercial_status' => $estado,
                'status'            => $estado,
                'monthly_price'     => $u['precio'] ?? $prop->monthly_price,
                'visibility'        => ($u['publicado'] ?? false) ? 'published' : 'hidden',
                'approval_status'   => ($u['publicado'] ?? false) ? 'approved' : $prop->approval_status,
            ])->save();
            if (isset($u['fotos'])) {
                $this->fotosLote($building, $prop, $u['fotos']);
            }
        }
        $building->increment('config_version');

        $enlace = app(PublicLinkController::class)->linkData($building->fresh(), null);

        return response()->json([
            'building_id'  => $building->id,
            'creado'       => $creado,
            'unidades'     => $generado['total_slots'],
            'nuevas'       => $generado['created'],
            'sin_posicion' => $sinPosicion,
            'visor_url'    => $enlace['url'] ?? null,
            'embed_url'    => $enlace['embed_url'] ?? null,
        ], $creado ? 201 : 200);
    }

    /**
     * Proyecto de lotes del ERP: un Building con `config.kind = lotes` y el GLB generado
     * desde el plano. Cada lote es una Property (torre "L", código del lote) que se puede
     * publicar y vender como cualquier inmueble. Lotes que ya no vienen quedan ocultos.
     */
    public function sincronizarLoteo(ErpLoteoRequest $request): JsonResponse
    {
        $dueno = $this->propietario($request->input('propietario'));

        [$building, $creado] = DB::transaction(function () use ($request, $dueno) {
            $building = Building::where('erp_ref', $request->input('erp_ref'))->first();
            $creado = ! $building;
            $building ??= new Building();
            $building->forceFill([
                'erp_ref' => $request->input('erp_ref'),
                'user_id' => $dueno->id,
                'name'    => $request->input('name'),
                'address' => $request->input('address'),
                'city'    => $request->input('city'),
            ]);
            $building->config = ['kind' => 'lotes', 'towers' => []] + array_intersect_key($building->config ?? [], array_flip(['model_path', 'model_prev_path', 'model_name', 'erp_cover']));
            $building->config_version = ($building->config_version ?? 0) + 1;
            $building->public_token ??= Str::random(40);
            $building->save();

            $lotes = collect($request->input('lotes'));
            $existentes = $building->units()->get()->keyBy('unit_code');
            foreach ($lotes as $l) {
                $estado = self::ESTADOS[$l['estado']];
                $publicado = (bool) ($l['publicado'] ?? false);
                $prop = $existentes->get($l['codigo']) ?? new Property([
                    'building_id'       => $building->id,
                    'tower'             => self::TORRE_LOTES,
                    'unit_code'         => $l['codigo'],
                    'floor'             => 0,
                    'num_bedrooms'      => '0',
                    'num_bathrooms'     => '0',
                    'included_services' => [],
                    'image_url'         => [],
                    'publication_date'  => now()->toDateString(),
                ]);
                $prop->forceFill([
                    'user_id'           => $building->user_id,
                    'title'             => "{$building->name} · Lote {$l['codigo']}",
                    'description'       => trim(implode("\n", array_filter([
                        "Lote {$l['codigo']}" . (! empty($l['manzana']) ? ", manzana {$l['manzana']}" : '') . ", {$building->name}.",
                        ! empty($l['frente']) ? "Frente: {$l['frente']} m." : null,
                        $l['caracteristicas'] ?? null,
                    ]))),
                    'address'           => $building->address ?? '',
                    'city'              => $building->city ?? '',
                    'area_m2'           => (int) round((float) ($l['area'] ?? 0)),
                    'commercial_status' => $estado,
                    'status'            => $estado,
                    'monthly_price'     => $l['precio'] ?? 0,
                    'visibility'        => $publicado ? 'published' : 'hidden',
                    'approval_status'   => $publicado ? 'approved' : ($prop->approval_status ?? 'pending'),
                ])->save();
                if (array_key_exists('fotos', $l)) {
                    $this->fotosLote($building, $prop, $l['fotos']);
                }
            }
            $building->units()->whereNotIn('unit_code', $lotes->pluck('codigo'))->update(['visibility' => 'hidden']);

            return [$building, $creado];
        });

        $this->modelo($building, $request->input('modelo'));
        $this->portada($building, $request->input('cover'));
        $building->increment('config_version');

        $enlace = app(PublicLinkController::class)->linkData($building->fresh(), null);

        return response()->json([
            'building_id' => $building->id,
            'creado'      => $creado,
            'unidades'    => $building->units()->count(),
            'visor_url'   => $enlace['url'] ?? null,
            'embed_url'   => $enlace['embed_url'] ?? null,
        ], $creado ? 201 : 200);
    }

    /**
     * El proyecto se borró en el ERP: el edificio o loteo sale de NexiLiving (borrado lógico)
     * y sus unidades quedan ocultas. Los contratos y pagos existentes no se tocan.
     */
    public function retirar(ErpRetiroRequest $request): JsonResponse
    {
        $building = Building::where('erp_ref', $request->input('erp_ref'))->first();
        if (! $building) {
            return response()->json(['error' => 'No existe un proyecto con esa referencia.'], 404);
        }
        DB::transaction(function () use ($building) {
            $building->units()->update(['visibility' => 'hidden']);
            $building->forceFill(['public_token' => null, 'public_expires_at' => null])->save();
            $building->delete();
        });

        return response()->json(['ok' => true, 'building_id' => $building->id]);
    }

    /** Reemplaza las fotos del lote solo si cambiaron (el nombre es la huella que calcula el ERP). */
    private function fotosLote(Building $building, Property $prop, array $fotos): void
    {
        $disk = Storage::disk('public');
        $dir = "properties/loteos/{$building->id}/{$prop->id}"; // por inmueble: el mismo código se repite entre torres
        $actuales = DB::table('property_images')->where('property_id', $prop->id)->orderBy('order')->pluck('path');
        $nuevas = collect($fotos)->map(fn ($f) => "$dir/{$f['nombre']}");
        if ($actuales->values()->all() === $nuevas->values()->all()) {
            return;
        }
        DB::table('property_images')->where('property_id', $prop->id)->delete();
        $disk->delete($actuales->diff($nuevas)->all());
        $orden = 0;
        foreach ($fotos as $f) {
            $bytes = base64_decode($f['contenido'], true);
            if (! $bytes || ! in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                continue;
            }
            $disk->put("$dir/{$f['nombre']}", $bytes);
            DB::table('property_images')->insert(['property_id' => $prop->id, 'path' => "$dir/{$f['nombre']}", 'is_main' => $orden === 0,
                'order' => $orden++, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** GLB del loteo: solo se reemplaza si cambió (el ERP le pone un nombre nuevo en cada generación). */
    private function modelo(Building $building, ?array $modelo): void
    {
        $config = $building->config ?? [];
        if (! $modelo || ($config['model_name'] ?? null) === $modelo['nombre']) {
            return;
        }
        $bytes = base64_decode($modelo['contenido'], true);
        if (! $bytes || ! str_starts_with($bytes, 'glTF')) {
            return;
        }
        $disk = Storage::disk(PanoramaService::DISK);
        $path = PanoramaService::DIR . '/' . $building->id . '/loteo-' . Str::random(20) . '.glb';
        $disk->put($path, $bytes);
        // El anterior se conserva una vuelta: un visor abierto con esa URL sigue cargando hasta refrescar.
        if (! empty($config['model_prev_path'])) {
            $disk->delete($config['model_prev_path']);
        }
        $config['model_prev_path'] = $config['model_path'] ?? null;
        $config['model_path'] = $path;
        $config['model_name'] = $modelo['nombre'];
        $building->forceFill(['config' => $config])->save();
    }

    /**
     * Portada que llega del ERP. Solo se guarda si cambió (por nombre) y no pisa
     * una foto subida a mano en NexiLiving.
     */
    private function portada(Building $building, ?array $cover): void
    {
        $config = $building->config ?? [];
        $previa = $config['erp_cover'] ?? null;
        if (! $cover || $previa === $cover['nombre'] || ($building->cover_path && ! $previa)) {
            return;
        }
        $bytes = base64_decode($cover['contenido'], true);
        $ext = $bytes ? match ((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)) {
            'image/webp' => 'webp', 'image/png' => 'png', 'image/jpeg' => 'jpg', default => null,
        } : null;
        if (! $ext) {
            return;
        }
        $disk = Storage::disk(PanoramaService::DISK);
        $path = PanoramaService::DIR . '/' . $building->id . '/cover-erp-' . Str::random(20) . ".$ext";
        $disk->put($path, $bytes);
        if ($building->cover_path) {
            $disk->delete($building->cover_path);
        }
        $config['erp_cover'] = $cover['nombre'];
        $building->forceFill(['cover_path' => $path, 'config' => $config])->save();
    }

    /** El dueño es la inmobiliaria: se busca por correo o documento; si no existe se crea sin clave usable. */
    private function propietario(array $p): User
    {
        $usuario = User::where('email', $p['email'])->first()
            ?? (! empty($p['id_documento']) ? User::where('id_documento', $p['id_documento'])->first() : null);
        if ($usuario) {
            if ($usuario->role === 'tenant') {
                $usuario->forceFill(['role' => 'landlord'])->save();
            }
            return $usuario;
        }

        $id = DB::table('users')->insertGetId([
            'name'                => $p['nombre'],
            'email'               => $p['email'],
            'password'            => Hash::make(Str::random(40)), // entra con "recuperar clave" o al sincronizar la de NexiService
            'phone'               => 'sin-telefono-' . uniqid(),
            'id_documento'        => $p['id_documento'] ?? ('erp-' . uniqid()),
            'address'             => 'No especificada',
            'role'                => 'landlord',
            'status'              => 'active',
            'verification_status' => 'verified',
            'email_verified_at'   => now(),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return User::findOrFail($id);
    }
}
