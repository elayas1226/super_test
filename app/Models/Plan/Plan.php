<?php

namespace App\Models\Plan;

use App\Models\Licencias\Licencias;
use App\Models\TipoUsuario\TipoUsuario;
use App\Models\TipoUsuario\TipoUsuarioPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $table = 'plans';

    /** Periodo del plan (lapso) => [texto, color del badge]. Un solo lugar para todo el sistema. */
    public const PERIODOS = [
        'M' => ['Mensual', 'teal'],
        'A' => ['Anual', 'purple'],
    ];

    public const TIPOS = [
        '1' => 'Primario',
        '2' => 'Personal',
        '3' => 'Otro',
    ];

    protected $fillable = [
        'nombre',
        'sigla',
        'monto',
        'lapso',
        'tipo',
        'cantidad_min',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'cantidad_min' => 'integer',
    ];

    public function scopePrimarios($query)
    {
        return $query->where('tipo', '1');
    }

    public function licencias(): HasMany
    {
        return $this->hasMany(Licencias::class, 'plan_id');
    }

    /** Filas de la pivote (tipo + costo) de este plan. */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(TipoUsuarioPlan::class, 'plan_id');
    }

    public function tiposUsuario(): BelongsToMany
    {
        return $this->belongsToMany(TipoUsuario::class, 'tipo_usuario_has_plans', 'plan_id', 'tipo_usuario_id')
            ->withPivot('costo')
            ->withTimestamps();
    }

    public static function periodoTexto(?string $lapso): string
    {
        return self::PERIODOS[$lapso][0] ?? '—';
    }

    public static function periodoColor(?string $lapso): string
    {
        return self::PERIODOS[$lapso][1] ?? 'zinc';
    }

    public static function tipoTexto(?string $tipo): string
    {
        return self::TIPOS[(string) $tipo] ?? '—';
    }

    /**
     * Opción para <x-select-buscador>: nombre, badge del periodo y el tipo de plan en gris.
     *
     * @return array{value: int, label: string, badge: string, color: string, detalle: string}
     */
    public function opcionSelect(): array
    {
        return [
            'value' => $this->id,
            'label' => (string) $this->nombre,
            'badge' => self::periodoTexto($this->lapso),
            'color' => self::periodoColor($this->lapso),
            'detalle' => self::tipoTexto($this->tipo),
        ];
    }

    public function getMontoFormateadoAttribute(): string
    {
        return '$'.number_format((float) $this->monto, 2);
    }
}
