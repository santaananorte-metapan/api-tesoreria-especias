<?php

// Mensajes de validación en español para la API (los que el sistema usa). Lo que falte se muestra en inglés.
return [
    'accepted' => 'El campo :attribute debe ser aceptado.',
    'alpha_dash' => 'El campo :attribute solo admite letras, números, guiones y guion bajo.',
    'array' => 'El campo :attribute debe ser una lista.',
    'boolean' => 'El campo :attribute debe ser verdadero o falso.',
    'date' => 'El campo :attribute no es una fecha válida.',
    'date_format' => 'El campo :attribute debe tener el formato :format.',
    'between' => ['numeric' => 'El campo :attribute debe estar entre :min y :max.'],
    'exists' => 'El valor elegido en :attribute no existe.',
    'gte' => ['numeric' => 'El campo :attribute debe ser mayor o igual que :value.'],
    'in' => 'El valor elegido en :attribute no es válido.',
    'integer' => 'El campo :attribute debe ser un número entero.',
    'max' => ['numeric' => 'El campo :attribute no puede ser mayor que :max.', 'string' => 'El campo :attribute no puede tener más de :max caracteres.'],
    'min' => ['numeric' => 'El campo :attribute debe ser al menos :min.', 'string' => 'El campo :attribute debe tener al menos :min caracteres.'],
    'numeric' => 'El campo :attribute debe ser un número.',
    'prohibited' => 'El campo :attribute no se puede modificar.',
    'required' => 'El campo :attribute es obligatorio.',
    'required_if' => 'El campo :attribute es obligatorio.',
    'string' => 'El campo :attribute debe ser texto.',
    'unique' => 'El valor de :attribute ya está en uso.',
    'password' => [
        'letters' => 'La contraseña debe contener al menos una letra.',
        'numbers' => 'La contraseña debe contener al menos un número.',
        'mixed' => 'La contraseña debe contener mayúsculas y minúsculas.',
        'symbols' => 'La contraseña debe contener al menos un símbolo.',
        'uncompromised' => 'Esa contraseña apareció en una filtración de datos; elija otra.',
    ],

    'attributes' => [
        'name' => 'nombre', 'username' => 'usuario', 'password' => 'contraseña', 'rol' => 'rol',
        'distrito_id' => 'distrito', 'especie_id' => 'especie', 'denominacion_id' => 'valor', 'fecha' => 'fecha',
        'del' => 'número Del', 'al' => 'número Al', 'serie' => 'serie', 'nombre' => 'nombre', 'valor' => 'valor',
        'numero_factura' => 'número de factura', 'poseedor_destino_id' => 'bodega de destino', 'motivo' => 'motivo',
        'vigente_desde' => 'vigente desde', 'precio_costo' => 'precio de costo', 'precio_venta' => 'precio de venta',
        'recibe_nombre' => 'nombre de quien recibe', 'anio' => 'año', 'mes' => 'mes',
    ],
];
