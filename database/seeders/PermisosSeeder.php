<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Rol;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Catálogo de permisos y roles base del sistema.
 *
 * Se puede correr las veces que haga falta, sin duplicar nada:
 *
 *   php artisan db:seed --class=PermisosSeeder
 *
 * Qué hace, en orden:
 *   1. Crea o actualiza los permisos del catálogo (y desactiva los que ya no existen).
 *   2. Crea los 3 roles base. El Administrador SIEMPRE se resincroniza con todos los
 *      permisos (así los permisos nuevos le llegan solos). Los demás reciben sus
 *      permisos base solo la PRIMERA vez: después se editan desde la pantalla Roles
 *      y volver a correr el seeder NO pisa esos cambios.
 *
 * Convivencia con el CMMS (base cmms_test):
 *   - La tabla `permissions` es compartida. Todos los permisos de este sistema
 *     llevan shown_in = 'D' (Permission::SISTEMA) y el seeder SOLO crea o
 *     modifica filas con ese valor: nunca toca un permiso del CMMS.
 *   - Si un nombre del catálogo ya existe como permiso de otro sistema, el
 *     seeder se detiene con un error en vez de pisarlo (hay que renombrarlo
 *     aquí). Por eso todos los permisos del catálogo llevan el prefijo "beta.".
 *   - El seeder NO asigna el rol Administrador a ningún usuario. Después de
 *     crear tu usuario, asígnalo con:
 *
 *       php artisan tinker
 *       > App\Services\RolesUsuario::asignar(<id_usuario>, App\Models\Rol::internos()->where('name', 'Administrador')->firstOrFail());
 *
 * Estructura de `permissions`:
 *   - Cada módulo tiene una fila "título" (type 0): agrupa, no otorga nada.
 *   - Cada permiso cuelga de su título vía parent_id.
 *   - type: 1 = lectura, 2 = edición.
 *
 * Reglas de dependencia (aún no se imponen en las pantallas):
 *   - <modulo>.index es la puerta de entrada: sin ella, el resto de acciones de
 *     ese módulo no sirven.
 *   - beta.licenses.descuento.aplicar exige beta.licenses.descuento.ver.
 */
class PermisosSeeder extends Seeder
{
    private const GUARD = 'web';

    /**
     * [nombre del permiso, type, descripción ES, descripción EN]
     */
    private const CATALOGO = [
        'GESTION DE EMPRESAS' => [
            'en' => 'COMPANY MANAGEMENT',
            'permisos' => [
                ['beta.empresas.index', '1', 'Ver la lista de empresas', 'View the companies list'],
                ['beta.empresas.create', '2', 'Crear empresas', 'Create companies'],
                ['beta.empresas.edit', '2', 'Editar empresas', 'Edit companies'],
                ['beta.empresas.desactivar', '2', 'Desactivar y reactivar empresas', 'Deactivate and reactivate companies'],
            ],
        ],

        'GESTION DE LICENCIAS' => [
            'en' => 'LICENSE MANAGEMENT',
            'permisos' => [
                ['beta.licenses.index', '1', 'Ver la lista de licencias (código, empresa, plan, fechas y estado)', 'View the licenses list'],
                ['beta.licenses.create', '2', 'Crear licencias', 'Create licenses'],
                ['beta.licenses.edit', '2', 'Editar licencias', 'Edit licenses'],
                ['beta.licenses.baja', '2', 'Dar de baja licencias', 'Cancel licenses'],
                ['beta.licenses.monto.ver', '1', 'Ver el monto de las licencias', 'View license amounts'],
                ['beta.licenses.descuento.ver', '1', 'Ver el descuento de las licencias', 'View license discounts'],
                ['beta.licenses.descuento.aplicar', '2', 'Aplicar o modificar descuentos (requiere ver descuentos)', 'Apply or change discounts'],
                ['beta.licenses.precios.ver', '1', 'Ver precios por tipo de usuario y monto base del plan', 'View per-user prices and plan base price'],
                ['beta.licenses.observaciones.ver', '1', 'Ver y escribir las observaciones de una licencia', 'View and write license notes'],
                ['beta.licenses.activar', '2', 'Reactivar licencias dadas de baja', 'Reactivate cancelled licenses'],
            ],
        ],

        'GESTION DE TIPOS DE USUARIO' => [
            'en' => 'USER TYPE MANAGEMENT',
            'permisos' => [
                ['beta.tipos_usuario.index', '1', 'Ver el catálogo de tipos de usuario y sus precios', 'View the user types catalog'],
                ['beta.tipos_usuario.create', '2', 'Crear tipos de usuario', 'Create user types'],
                ['beta.tipos_usuario.edit', '2', 'Editar tipos de usuario y sus precios', 'Edit user types and prices'],
                ['beta.tipos_usuario.desactivar', '2', 'Desactivar y reactivar tipos de usuario', 'Deactivate and reactivate user types'],
            ],
        ],

        'GESTION DE PLANES' => [
            'en' => 'PLAN MANAGEMENT',
            'permisos' => [
                ['beta.planes.index', '1', 'Ver el catálogo de planes y sus montos', 'View the plans catalog'],
                ['beta.planes.create', '2', 'Crear planes', 'Create plans'],
                ['beta.planes.edit', '2', 'Editar planes (monto, tipo y mínimo de usuarios)', 'Edit plans'],
                ['beta.planes.eliminar', '2', 'Eliminar planes que ninguna licencia usa', 'Delete unused plans'],
            ],
        ],

        'GESTION DE PAGOS' => [
            'en' => 'PAYMENT MANAGEMENT',
            'permisos' => [
                ['beta.pagos.index', '1', 'Ver el historial de pagos', 'View the payments history'],
                ['beta.pagos.create', '2', 'Registrar pagos (desde el segundo, renuevan la licencia)', 'Register payments (from the second one, they renew the license)'],
                ['beta.pagos.edit', '2', 'Editar pagos (Pendiente: todo menos la licencia; Facturado: solo la fecha de facturación)', 'Edit payments'],
                ['beta.pagos.estado', '2', 'Cambiar el estado de un pago (facturado / pagado)', 'Change the status of a payment (invoiced / paid)'],
                ['beta.pagos.eliminar', '2', 'Anular el último pago de una licencia, solo si está Pendiente', 'Void the last payment of a license, only if Pending'],
            ],
        ],

        'REPORTES' => [
            'en' => 'REPORTS',
            'permisos' => [
                ['beta.reportes.index', '1', 'Entrar a la sección de reportes', 'Access the reports section'],
                ['beta.reportes.montos', '1', 'Ver montos dentro de los reportes', 'View amounts inside reports'],
                ['beta.reportes.export', '1', 'Exportar reportes a Excel y PDF', 'Export reports to Excel and PDF'],
            ],
        ],

        'REPORTES DE DECISION' => [
            'en' => 'DECISION REPORTS',
            'permisos' => [
                ['beta.decisiones.index', '1', 'Entrar a los reportes de decisión (riesgo, retención, vendedores…)', 'Access the decision reports'],
            ],
        ],

        'GESTION DE USUARIOS' => [
            'en' => 'USER MANAGEMENT',
            'permisos' => [
                ['beta.usuarios.index', '1', 'Ver la lista de usuarios del sistema', 'View the system users list'],
                ['beta.usuarios.create', '2', 'Crear usuarios', 'Create users'],
                ['beta.usuarios.edit', '2', 'Editar usuarios y cambiarles el rol', 'Edit users and change their role'],
                ['beta.usuarios.desactivar', '2', 'Desactivar y reactivar usuarios', 'Deactivate and reactivate users'],
                ['beta.usuarios.permisos', '2', 'Dar o quitar permisos extra a un usuario en particular', 'Grant or remove extra permissions for a single user'],
            ],
        ],

        'GESTION DE ROLES' => [
            'en' => 'ROLE MANAGEMENT',
            'permisos' => [
                ['beta.roles.index', '1', 'Ver los roles y los permisos de cada uno', 'View roles and their permissions'],
                ['beta.roles.create', '2', 'Crear roles', 'Create roles'],
                ['beta.roles.edit', '2', 'Editar roles y sus permisos (afecta a todos los usuarios con ese rol)', 'Edit roles and their permissions'],
            ],
        ],
    ];

    /**
     * Permisos que ya no existen en el catálogo (antes había una sola pantalla de
     * "switches" por usuario; ahora son Roles y Usuarios). Se desactivan para que no
     * aparezcan en las pantallas; no se borran.
     */
    private const OBSOLETOS = ['permisos.admin', 'GESTION DE PERMISOS', 'beneficios.index', 'beneficios.edit'];

    /** Nombre del rol de solo lectura. */
    private const VISUALIZADOR = 'Visualizador';

    /**
     * Roles base del personal interno (empresa_id = 0).
     *   'permisos' => '*'       todos los del catálogo.
     *   'permisos' => 'lectura' todos los de type 1 (ver / consultar) del catálogo.
     * Ambos se resincronizan en cada corrida, así los permisos nuevos les llegan solos.
     */
    private const ROLES = [
        Rol::ADMINISTRADOR => [
            'descripcion' => 'Acceso total. Rol del sistema: siempre tiene todos los permisos y no se puede editar.',
            'permisos' => '*',
        ],

        self::VISUALIZADOR => [
            'descripcion' => 'Solo consulta: tiene todos los permisos de ver (lectura) de cada módulo, sin crear, editar ni eliminar.',
            'permisos' => 'lectura',
        ],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            /** @var array<string, int> $idsPorNombre nombre del permiso => id */
            $idsPorNombre = [];

            /** @var array<int, int> $idsLectura ids de los permisos type 1 (ver) */
            $idsLectura = [];

            foreach (self::CATALOGO as $titulo => $modulo) {
                $idTitulo = $this->upsert(
                    ['name' => $titulo, 'guard_name' => self::GUARD],
                    ['parent_id' => null, 'description' => $titulo, 'description_en' => $modulo['en'], 'active' => 1, 'type' => '0'],
                );

                foreach ($modulo['permisos'] as [$nombre, $type, $descripcion, $descripcionEn]) {
                    $idsPorNombre[$nombre] = $this->upsert(
                        ['name' => $nombre, 'guard_name' => self::GUARD],
                        ['parent_id' => $idTitulo, 'description' => $descripcion, 'description_en' => $descripcionEn, 'active' => 1, 'type' => $type],
                    );

                    if ($type === '1') {
                        $idsLectura[] = $idsPorNombre[$nombre];
                    }
                }
            }

            $this->command?->info(count($idsPorNombre) . ' permisos sincronizados (' . count($idsLectura) . ' de lectura).');

            $this->desactivarObsoletos();

            $this->sincronizarRoles($idsPorNombre, $idsLectura);
        });
    }

    /**
     * Crea la fila si no existe; si existe, la actualiza (sin tocar created_at).
     * Devuelve el id.
     *
     * Solo trabaja sobre permisos de este sistema (shown_in = 'D'). Si el nombre
     * ya está ocupado por un permiso de otro sistema (CMMS, CORP…), se detiene
     * sin modificarlo.
     *
     * @param  array<string, mixed>  $clave
     * @param  array<string, mixed>  $valores
     */
    private function upsert(array $clave, array $valores): int
    {
        $ajeno = DB::table('permissions')
            ->where($clave)
            ->where(fn($q) => $q->where('shown_in', '!=', Permission::SISTEMA)->orWhereNull('shown_in'))
            ->first();

        if ($ajeno) {
            throw new RuntimeException(
                "El permiso '{$clave['name']}' ya existe en otro sistema (id {$ajeno->id}, shown_in '{$ajeno->shown_in}'). "
                . 'Renómbralo en el catálogo de PermisosSeeder; el seeder no modifica permisos ajenos.'
            );
        }

        $clave += ['shown_in' => Permission::SISTEMA];

        $existente = DB::table('permissions')->where($clave)->first();

        if ($existente) {
            DB::table('permissions')
                ->where('id', $existente->id)
                ->update($valores + ['updated_at' => now()]);

            return (int) $existente->id;
        }

        return (int) DB::table('permissions')->insertGetId(
            $clave + $valores + ['created_at' => now(), 'updated_at' => now()]
        );
    }

    private function desactivarObsoletos(): void
    {
        DB::table('permissions')
            ->where('shown_in', Permission::SISTEMA)
            ->whereIn('name', self::OBSOLETOS)
            ->update(['active' => 0, 'updated_at' => now()]);
    }

    /**
     * Crea los roles que falten y les da sus permisos base.
     *
     * @param  array<string, int>  $idsPorNombre
     * @param  array<int, int>  $idsLectura
     * @return array<string, int> nombre del rol => id
     */
    private function sincronizarRoles(array $idsPorNombre, array $idsLectura): array
    {
        $roles = [];

        foreach (self::ROLES as $nombre => $definicion) {
            $existente = DB::table('roles')
                ->where('name', $nombre)
                ->where('guard_name', self::GUARD)
                ->where('empresa_id', Rol::EMPRESA_INTERNA)
                ->first();

            $esNuevo = $existente === null;

            $idRol = $esNuevo
                ? (int) DB::table('roles')->insertGetId([
                    'name' => $nombre,
                    'guard_name' => self::GUARD,
                    'active' => 1,
                    'description' => $definicion['descripcion'],
                    'empresa_id' => Rol::EMPRESA_INTERNA,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                : (int) $existente->id;

            $roles[$nombre] = $idRol;

            if ($definicion['permisos'] === '*') {
                // Administrador: siempre todos, también en cada corrida posterior.
                $this->darPermisos($idRol, array_values($idsPorNombre));
            } elseif ($definicion['permisos'] === 'lectura') {
                // Visualizador: siempre todos los de ver (type 1), también en cada corrida.
                $this->darPermisos($idRol, $idsLectura);
            }

            $this->command?->info($esNuevo ? "Rol creado: {$nombre}" : "Rol existente: {$nombre}");
        }

        return $roles;
    }

    /**
     * @param  array<int, int>  $idsPermisos
     */
    private function darPermisos(int $idRol, array $idsPermisos): void
    {
        // insertOrIgnore: la clave primaria es (permission_id, role_id), así que
        // volver a correr el seeder no duplica ni falla.
        DB::table('role_has_permissions')->insertOrIgnore(
            array_map(fn(int $idPermiso) => ['permission_id' => $idPermiso, 'role_id' => $idRol], $idsPermisos)
        );
    }
}
