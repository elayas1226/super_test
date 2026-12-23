<?php

namespace App\Models\Empresa;

use App\Models\Licencias\Licencias;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends Model
{
    protected $table = 'empresas';

    protected $fillable = [
        'cod',
        'razon_social',
        'nombre_comercial',
        'nit',
        'slug',
        'email',
        'telefono',
        'active',
        'pais',
        'direccion',
        'pagina_web',
        'trial_ends_at',
        'is_corp',
    ];

    protected $casts = [
        'active' => 'boolean',
        'trial_ends_at' => 'datetime',
    ];

    public function licencias(): HasMany
    {
        return $this->hasMany(Licencias::class, 'empresa_id');
    }

    /**
     * Licencias Vigentes o Por vencer, la que vence primero adelante. Es la
     * relación que usa la tabla de Empresas (con eager loading, sin N+1).
     */
    public function licenciasActivas(): HasMany
    {
        return $this->hasMany(Licencias::class, 'empresa_id')
            ->whereIn('estado', ['V', 'X'])
            ->orderBy('fecha_vencimiento');
    }

    public function licenciaActiva(): ?Licencias
    {
        return $this->licencias()
            ->whereIn('estado', ['V', 'X', 'P'])
            ->latest('fecha_inicio')
            ->first();
    }

    public function correoAlertas(): ?string
    {
        return $this->email;
    }
}
