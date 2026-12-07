<?php

namespace App\Http\Requests\Visor3d;

/** El ERP borró el proyecto: solo trae la referencia. Mismo token que los edificios. */
class ErpRetiroRequest extends ErpEdificioRequest
{
    public function rules(): array
    {
        return ['erp_ref' => ['required', 'string', 'max:80']];
    }
}
