<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

// Otro usuario modificó la fila después de que este la leyó.
class ConflictoVersion extends Exception
{
    public function __construct(public readonly int $versionActual)
    {
        parent::__construct('Otro usuario modificó esta fila. Revise el valor actual antes de guardar.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'version' => $this->versionActual], 409);
    }
}
