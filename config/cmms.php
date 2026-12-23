<?php

/*
|--------------------------------------------------------------------------
| Alta de empresas en el CMMS
|--------------------------------------------------------------------------
|
| Cuando este sistema crea una empresa nueva, también le crea en el CMMS
| (misma base de datos) lo necesario para que alguien pueda entrar:
|
|   1. Los módulos habilitados de la empresa (tabla empresa_has_permissions).
|   2. El rol administrador de la empresa (tabla roles).
|   3. Los permisos de ese rol (tabla role_has_permissions).
|   4. El usuario de soporte de la empresa (tabla users).
|   5. Los permisos de ese usuario (tabla model_has_permissions).
|
| Todo ocurre en la misma transacción que crea la empresa: si algo falla,
| no se guarda nada (ni la empresa). Ver App\Services\AltaEmpresaCmms.
|
*/

return [

    'soporte' => [

        /*
        | USERNAME del usuario de soporte:
        |
        |   <prefijo>.<primera palabra del nombre comercial>
        |
        | En minúsculas y sin acentos ni ñ. Ejemplo: "Diseño y Arte" -> soporte.diseno
        |
        | Si ya existe, se le suman las siguientes palabras del nombre hasta que
        | sea único (soporte.aramark -> soporte.aramark.enea) y, si aun así
        | existe, un número (soporte.aramark.enea2). Máximo 45 caracteres.
        */
        'prefijo' => env('CMMS_SOPORTE_PREFIJO', 'soporte'),

        /*
        | CONTRASEÑA del usuario de soporte.
        |
        | POR DEFECTO (si CMMS_SOPORTE_PASSWORD está vacío o no existe en el .env)
        | la contraseña es IGUAL AL USERNAME. Ejemplo: usuario soporte.diseno,
        | contraseña soporte.diseno.
        |
        | Si prefieren otra contraseña para todos los usuarios de soporte,
        | definan CMMS_SOPORTE_PASSWORD en el .env. Se guarda con hash (bcrypt).
        */
        'password' => env('CMMS_SOPORTE_PASSWORD') ?: null,

        /*
        | Correo del usuario de soporte. Modificable en el .env.
        */
        'email' => env('CMMS_SOPORTE_EMAIL', 'soporte.s4t@outlook.com'),

        /*
        | Datos fijos, iguales a los de los usuarios soporte.* que ya existen
        | en el CMMS.
        */
        'nombre' => 'Soporte',
        'apellido' => 'S4T',
        'cargo' => 'Administrador',
        'user_type' => 'O', // O = Soporte
    ],

    /*
    | MÓDULOS que se habilitan a la empresa (tabla empresa_has_permissions).
    |
    | El CMMS solo muestra los módulos habilitados para cada empresa (por
    | ejemplo, las pestañas de "Cambiar privilegios"): sin esto, aunque el
    | usuario tenga los permisos, la empresa no ve los módulos.
    |
    | Son los títulos de módulo (permisos sin padre) que tienen las empresas
    | completas del CMMS (ARAMARK - SONDA, Simon Eléctrica y otras 59): 18
    | filas, porque "REPORTES E INDICADORES" existe dos veces. Para habilitar
    | otro módulo, agréguenlo a la lista con su nombre exacto.
    */
    'modulos' => [
        'MIEMPRESA',
        'ROLES',
        'USERS',
        'WORK ORDERS',
        'REQUESTS ORDERS',
        'CLIENTES',
        'INVENTORY',
        'PROGRAMAS DE MANTENIMIENTO',
        'ST',
        'CALENDARIO',
        'REPORTES E INDICADORES',
        'ORDENES DE COMPRA',
        'MEDIDORES',
        'CREDENCIALES Y CERTIFICACIONES TÉCNICAS',
        'VEHÍCULOS',
        'INSPECCIONES',
        'ÓRDENES DE REQUISICIÓN',
    ],

    'admin' => [

        /*
        | Rol administrador que se crea para cada empresa (igual que el CMMS).
        */
        'rol' => 'Admin',
        'descripcion' => 'Administrador',

        /*
        | Permisos que reciben el rol y el usuario de soporte.
        |
        | Se calculan EN EL MOMENTO de crear la empresa, así que siempre están
        | al día: si mañana el CMMS agrega un permiso, la próxima empresa ya lo
        | recibe. Entran todos los permisos que cumplen:
        |
        |   - active = 1 y sin borrar (deleted_at nulo).
        |   - shown_in en 'grupos' (A = CMMS, B = Ambos). Si la empresa es
        |     corporativa, además los de 'grupos_corporativa' (C = CORP).
        |   - El nombre tiene un punto (workorders.create, areas.admin...).
        |     Las filas sin punto son títulos o encabezados de módulo que solo
        |     agrupan y no otorgan nada.
        |   - No pertenecen a 'excluir_modulos'. SUPER es el módulo del
        |     superadministrador de Software4tech (administra TODAS las
        |     empresas): ningún cliente debe tenerlo.
        */
        'grupos' => ['A', 'B'],
        'grupos_corporativa' => ['C'],
        'excluir_modulos' => ['SUPER'],

        /*
        | Así guarda el CMMS los permisos de sus usuarios en model_has_permissions.
        | (Este sistema usa 'US' para los suyos; no se mezclan.)
        */
        'model_type' => 'C6',
    ],

];
