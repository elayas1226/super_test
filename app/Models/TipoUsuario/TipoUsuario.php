<?php

namespace App\Models\TipoUsuario;

use App\Models\Licencias\LicenciaDetalleUsuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * Tipo de usuario (GT-1 Administrador, GT-2 Supervisor...). Cada tipo
 * pertenece a UN plan (tipo_usuario_has_plans), donde tiene su costo.
 * El código no es único: GT-1 es el nivel del cargo y se repite entre planes.
 */
class TipoUsuario extends Model
{
    // El nombre de la tabla no sigue la convención de pluralización de
    // Laravel (sería "tipo_usuarios"), así que se declara explícito.
    protected $table = 'tipos_usuario';

    protected $fillable = [
        'codigo',
        'nombre',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function scopeActivos($query)
    {
        return $query->where('activo', 1);
    }

    /** Su plan y su costo. Puede no existir (tipos creados antes de la pivote). */
    public function asignacion(): HasOne
    {
        return $this->hasOne(TipoUsuarioPlan::class, 'tipo_usuario_id');
    }

    public function detalleUsuarios(): HasMany
    {
        return $this->hasMany(LicenciaDetalleUsuario::class, 'tipo_usuario_id');
    }

    /**
     * Clave para saber si dos tipos de planes distintos "son el mismo":
     * mismo código y mismo nombre, sin importar mayúsculas, tildes ni espacios.
     * "GT-2 Supervisor" de Starter Mensual = "gt-2  supervisor" de Starter Anual.
     */
    public static function claveEmparejar(?string $codigo, ?string $nombre): string
    {
        $normalizar = fn(?string $t) => preg_replace('/\s+/', '', Str::lower(Str::ascii((string) $t)));

        return $normalizar($codigo) . '|' . $normalizar($nombre);
    }

    public function getClaveAttribute(): string
    {
        return self::claveEmparejar($this->codigo, $this->nombre);
    }
}
