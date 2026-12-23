<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modelo liviano sobre la tabla `permissions` (la misma que ya usa
 * PermisosSeeder). Solo para leer y navegar el catálogo — crear o
 * editar permisos sigue siendo trabajo del seeder, no de esta pantalla.
 *
 * La tabla es compartida con el CMMS (cmms_test). La columna `shown_in`
 * dice a qué sistema pertenece cada permiso (A=CMMS, B=Ambos, C=CORP,
 * D=este sistema). El scope global hace que este sistema SOLO vea y
 * use los suyos (shown_in = 'D'); los del CMMS quedan fuera.
 */
class Permission extends Model
{
    /** Valor de `shown_in` que identifica a los permisos de este sistema. */
    public const SISTEMA = 'D';

    protected $table = 'permissions';

    protected $fillable = ['parent_id', 'name', 'guard_name', 'description', 'description_en', 'active', 'type', 'shown_in'];

    protected $casts = [
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('sistema', function (Builder $query) {
            $query->where($query->qualifyColumn('shown_in'), self::SISTEMA);
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    /**
     * Los "módulos": las filas título (type = '0', sin padre) que agrupan
     * al resto. Son las que se ven como encabezado en la pantalla de
     * switches (ej. "GESTION DE LICENCIAS").
     */
    public function scopeModulos($query)
    {
        return $query->whereNull('parent_id')
            ->where('type', '0')
            ->where('active', true)
            ->orderBy('id');
    }
}