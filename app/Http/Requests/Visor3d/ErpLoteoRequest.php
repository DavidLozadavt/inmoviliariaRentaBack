<?php

namespace App\Http\Requests\Visor3d;

/**
 * Proyecto de lotes que envía el ERP (NexiLiving Business): el modelo 3D generado
 * desde el plano (GLB en base64) y el estado de cada lote. Mismo token que los edificios.
 */
class ErpLoteoRequest extends ErpEdificioRequest
{
    public function rules(): array
    {
        return [
            'erp_ref'                  => ['required', 'string', 'max:80'],
            'name'                     => ['required', 'string', 'max:150'],
            'address'                  => ['nullable', 'string', 'max:255'],
            'city'                     => ['nullable', 'string', 'max:100'],
            'propietario.email'        => ['required', 'email', 'max:255'],
            'propietario.nombre'       => ['required', 'string', 'max:255'],
            'propietario.id_documento' => ['nullable', 'string', 'max:45'],
            // GLB del ERP: plano como suelo + un objeto por lote llamado como su código (~30 MB máx.).
            'modelo'                   => ['nullable', 'array'],
            'modelo.nombre'            => ['required_with:modelo', 'string', 'max:255'],
            'modelo.contenido'         => ['required_with:modelo', 'string', 'max:40000000'],
            'lotes'                    => ['present', 'array', 'max:5000'],
            'lotes.*.codigo'           => ['required', 'string', 'max:20', 'distinct'],
            'lotes.*.manzana'          => ['nullable', 'string', 'max:30'],
            'lotes.*.area'             => ['nullable', 'numeric', 'min:0'],
            'lotes.*.frente'           => ['nullable', 'numeric', 'min:0'],
            'lotes.*.caracteristicas'  => ['nullable', 'string', 'max:2000'],
            'lotes.*.estado'           => ['required', 'in:disponible,reservado,vendido'],
            'lotes.*.precio'           => ['nullable', 'numeric', 'min:0'],
            'lotes.*.publicado'        => ['boolean'],
            // Fotos del lote (solo cuando el ERP las manda; sin la clave se conservan las actuales).
            'lotes.*.fotos'            => ['sometimes', 'array', 'max:3'],
            'lotes.*.fotos.*.nombre'   => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$/'],
            'lotes.*.fotos.*.contenido' => ['required', 'string', 'max:3000000'],
            'cover'                    => ['nullable', 'array'],
            'cover.nombre'             => ['required_with:cover', 'string', 'max:255'],
            'cover.contenido'          => ['required_with:cover', 'string', 'max:14000000'],
        ];
    }
}
