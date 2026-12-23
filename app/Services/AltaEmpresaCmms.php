<?php

namespace App\Services;

use App\Models\Empresa\Empresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Da de alta en el CMMS a una empresa recién creada: le habilita los
 * módulos, le crea el rol administrador y el usuario de soporte, con todos
 * los permisos del CMMS, para que se pueda entrar a la cuenta nueva desde el
 * primer momento.
 *
 * Es lo mismo que hace el CMMS cuando registra una empresa (módulos en
 * empresa_has_permissions + rol "Admin" + usuario soporte.*). La
 * configuración vive en config/cmms.php.
 *
 * IMPORTANTE: se llama DENTRO de la transacción que crea la empresa. Ante
 * cualquier problema lanza una excepción, y la transacción revierte todo:
 * la empresa, el rol, el usuario y los permisos. Nunca queda nada a medias.
 *
 * Usa DB::table() a propósito, no los modelos de este sistema: el modelo
 * Permission solo ve los permisos propios (shown_in = 'D') y Rol solo los
 * roles internos (empresa_id = 0). Aquí se trabaja con los del CMMS.
 */
class AltaEmpresaCmms
{
    /** Máximo de caracteres de users.username. */
    private const LARGO_USERNAME = 45;

    /**
     * Palabras que no se suman al username al buscar uno único
     * ("Diseño y Arte" -> soporte.diseno.arte, no soporte.diseno.y).
     */
    private const PALABRAS_VACIAS = ['y', 'e', 'o', 'u', 'de', 'del', 'la', 'las', 'el', 'los', 'en', 'and', 'the', 'of'];

    /**
     * @return array{username: string, password: string, rol_id: int, usuario_id: int, permisos: int, modulos: int}
     */
    public function ejecutar(Empresa $empresa): array
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('AltaEmpresaCmms debe ejecutarse dentro de la transacción que crea la empresa.');
        }

        $modulos = $this->modulosEmpresa();
        $permisos = $this->permisosAdmin($empresa->is_corp === '1');

        if ($permisos === []) {
            throw new RuntimeException('No se encontraron permisos del CMMS para el rol administrador.');
        }

        $this->habilitarModulos($empresa, $modulos);

        $rolId = $this->crearRol($empresa);
        $this->darPermisosAlRol($rolId, $permisos);

        $username = $this->usernameUnico((string) $empresa->nombre_comercial);
        $password = config('cmms.soporte.password') ?: $username;

        $usuarioId = $this->crearUsuario($empresa, $rolId, $username, $password);
        $this->darPermisosAlUsuario($usuarioId, $permisos);

        return [
            'username' => $username,
            'password' => $password,
            'rol_id' => $rolId,
            'usuario_id' => $usuarioId,
            'permisos' => count($permisos),
            'modulos' => count($modulos),
        ];
    }

    /**
     * Ids de los módulos (títulos sin padre) de config('cmms.modulos').
     * Si alguno de los nombres configurados no existe en el CMMS, se detiene:
     * mejor no crear la empresa que crearla con módulos de menos.
     *
     * @return array<int, int>
     */
    public function modulosEmpresa(): array
    {
        $nombres = config('cmms.modulos');

        $modulos = DB::table('permissions')
            ->whereNull('parent_id')
            ->where('active', 1)
            ->whereNull('deleted_at')
            ->whereIn('name', $nombres)
            ->orderBy('id')
            ->get(['id', 'name']);

        $faltan = array_diff($nombres, $modulos->pluck('name')->all());

        if ($faltan !== []) {
            throw new RuntimeException('Módulos de config/cmms.php que no existen en el CMMS: ' . implode(', ', $faltan));
        }

        return $modulos->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    /**
     * Ids de todos los permisos del CMMS que debe tener un administrador.
     * Ver los criterios en config/cmms.php ('admin').
     *
     * @return array<int, int>
     */
    public function permisosAdmin(bool $corporativa = false): array
    {
        $grupos = config('cmms.admin.grupos');

        if ($corporativa) {
            $grupos = [...$grupos, ...config('cmms.admin.grupos_corporativa')];
        }

        $excluir = config('cmms.admin.excluir_modulos');

        return DB::table('permissions as p')
            ->leftJoin('permissions as padre', 'padre.id', '=', 'p.parent_id')
            ->leftJoin('permissions as abuelo', 'abuelo.id', '=', 'padre.parent_id')
            ->where('p.active', 1)
            ->whereNull('p.deleted_at')
            ->whereIn('p.shown_in', $grupos)
            ->where('p.name', 'like', '%.%')
            ->where(fn($q) => $q->whereNull('padre.name')->orWhereNotIn('padre.name', $excluir))
            ->where(fn($q) => $q->whereNull('abuelo.name')->orWhereNotIn('abuelo.name', $excluir))
            ->orderBy('p.id')
            ->pluck('p.id')
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Username único en todo el CMMS (ver las reglas en config/cmms.php).
     */
    public function usernameUnico(string $nombreComercial): string
    {
        $prefijo = $this->limpiar((string) config('cmms.soporte.prefijo')) ?: 'soporte';
        $palabras = $this->palabras($nombreComercial);

        // 1) Primera palabra; 2) si existe, se suman las siguientes de a una.
        $candidato = '';
        $partes = [];

        foreach ($palabras as $i => $palabra) {
            if ($i > 0 && in_array($palabra, self::PALABRAS_VACIAS, true)) {
                continue;
            }

            $partes[] = $palabra;
            $candidato = $this->recortar($prefijo . '.' . implode('.', $partes));

            if (! $this->usernameExiste($candidato)) {
                return $candidato;
            }
        }

        // 3) Si con todas las palabras sigue repetido: número al final.
        $base = $candidato;

        for ($n = 2; ; $n++) {
            $sufijo = (string) $n;
            $numerado = $this->recortar($base, self::LARGO_USERNAME - strlen($sufijo)) . $sufijo;

            if (! $this->usernameExiste($numerado)) {
                return $numerado;
            }
        }
    }

    /**
     * Palabras del nombre comercial, en minúsculas y sin acentos ni signos.
     * "Aramark - Quintero Energía" -> ['aramark', 'quintero', 'energia'].
     *
     * @return array<int, string>
     */
    private function palabras(string $nombre): array
    {
        $palabras = preg_split('/\s+/', $this->limpiar($nombre, separador: ' '), -1, PREG_SPLIT_NO_EMPTY);

        return $palabras ?: ['empresa'];
    }

    /**
     * Minúsculas, sin acentos ni ñ (Str::ascii) y solo letras y números.
     */
    private function limpiar(string $texto, string $separador = ''): string
    {
        $texto = Str::lower(Str::ascii($texto));
        $texto = preg_replace('/[^a-z0-9]+/', $separador, $texto) ?? '';

        return trim($texto);
    }

    private function recortar(string $username, int $largo = self::LARGO_USERNAME): string
    {
        return rtrim(substr($username, 0, $largo), '.');
    }

    private function usernameExiste(string $username): bool
    {
        return DB::table('users')->where('username', $username)->exists();
    }

    /**
     * @param  array<int, int>  $modulos
     */
    private function habilitarModulos(Empresa $empresa, array $modulos): void
    {
        DB::table('empresa_has_permissions')->insert(
            array_map(fn(int $id) => [
                'permission_id' => $id,
                'empresa_id' => $empresa->id,
                'created_at' => now(),
                'updated_at' => now(),
            ], $modulos)
        );
    }

    private function crearRol(Empresa $empresa): int
    {
        return (int) DB::table('roles')->insertGetId([
            'name' => config('cmms.admin.rol'),
            'guard_name' => 'web',
            'active' => 1,
            'description' => config('cmms.admin.descripcion'),
            'empresa_id' => $empresa->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int>  $permisos
     */
    private function darPermisosAlRol(int $rolId, array $permisos): void
    {
        DB::table('role_has_permissions')->insert(
            array_map(fn(int $id) => ['permission_id' => $id, 'role_id' => $rolId], $permisos)
        );
    }

    /**
     * Mismos valores que los usuarios soporte.* que ya crea el CMMS.
     */
    private function crearUsuario(Empresa $empresa, int $rolId, string $username, string $password): int
    {
        return (int) DB::table('users')->insertGetId([
            'empresa_id' => $empresa->id,
            'username' => $username,
            'name' => config('cmms.soporte.nombre'),
            'ap_paterno' => config('cmms.soporte.apellido'),
            'email' => config('cmms.soporte.email'),
            'password' => Hash::make($password),
            'role_id' => $rolId,
            'user_type' => config('cmms.soporte.user_type'),
            'cargo' => config('cmms.soporte.cargo'),
            'active' => 1,
            'isAdmin' => 0,
            // El usuario de soporte siempre nace con register en 0.
            'register' => '0',
            'all_locations' => '1',
            'ui_design' => 'C',
            'layout' => 'LV',
            'pref_lang' => 'es',
            'client_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * El CMMS guarda los permisos del usuario en model_has_permissions con
     * model_type 'C6' (además de los del rol).
     *
     * @param  array<int, int>  $permisos
     */
    private function darPermisosAlUsuario(int $usuarioId, array $permisos): void
    {
        $modelType = config('cmms.admin.model_type');

        DB::table('model_has_permissions')->insert(
            array_map(fn(int $id) => [
                'permission_id' => $id,
                'model_type' => $modelType,
                'model_id' => $usuarioId,
            ], $permisos)
        );
    }
}
