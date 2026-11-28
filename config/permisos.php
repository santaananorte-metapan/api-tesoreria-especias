<?php

/*
|--------------------------------------------------------------------------
| Catálogo de permisos del sistema (guard "api")
|--------------------------------------------------------------------------
|
| Dos permisos:
|  - seguridad.gestionar: la sección Usuarios y seguridad (roles y permisos, y usuarios).
|  - sistema.usar: todo lo demás (hoja de cuadre, entregas, traslados, compras, cierres, reportes,
|    catálogos...) en todos los distritos.
|
| Roles base: "admin" (solo seguridad) y "editor" (todo el sistema). El seeder RolesYPermisosSeeder
| los crea o actualiza y quita los permisos que ya no están en este catálogo.
|
*/

return [

    'permisos' => [
        'sistema.usar'        => 'Usar todo el sistema',
        'seguridad.gestionar' => 'Gestionar usuarios, roles y permisos',
    ],

    // Orden y nombre de cada módulo en la matriz de permisos
    'modulos' => [
        'sistema'   => 'Sistema de especies',
        'seguridad' => 'Usuarios y seguridad',
    ],

    'roles' => [
        'admin'  => ['seguridad.gestionar'],
        'editor' => ['sistema.usar'],
    ],

    /*
    | Explicación larga de cada permiso. Se muestra con el botón «?» en la matriz de Roles y permisos.
    */
    'ayuda' => [
        'sistema.usar' => 'Entra a todas las pantallas del control de especies, en los cinco distritos: hoja de cuadre, entregas y actas, traslados (también desde y hacia la bodega general), compras al M.H., cajas y receptores, cierre y reapertura de meses, reportes oficiales, marcha en paralelo, buscar correlativo y catálogos y tarifas.',
        'seguridad.gestionar' => 'Entra a la sección Usuarios y seguridad: crea y edita usuarios y les asigna su rol, y administra los roles y sus permisos. Es un permiso delicado: quien lo tiene puede darse cualquier otro permiso.',
    ],

];
