<?php

namespace App\Models\Licencias;

use App\Models\Empresa\Empresa;
use App\Models\Plan\Plan;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Licencias extends Model
{
    protected $table = 'licencias';

    protected $fillable = [
        'empresa_id',
        'plan_id',
        'monto_plan_aplicado',
        'reemplaza_a_licencia_id',
        'codigo_licencia',
        'fecha_inicio',
        'fecha_vencimiento',
        'periodicidad',
        'monto',
        'descuento',
        'implementacion',
        'implementacion_unica',
        'moneda',
        'estado',
        'vendedor_id',
        'observaciones',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_vencimiento' => 'date',
        'monto_plan_aplicado' => 'decimal:2',
        'monto' => 'decimal:2',
        'descuento' => 'decimal:2',
        'implementacion' => 'decimal:2',
        'implementacion_unica' => 'boolean',
    ];

    // ---- Relaciones ----

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_id');
    }

    public function reemplazaA(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reemplaza_a_licencia_id');
    }

    public function detalleUsuarios(): HasMany
    {
        return $this->hasMany(LicenciaDetalleUsuario::class, 'licencia_id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(LicenciaPago::class, 'licencia_id');
    }

    // ---- Scopes ----

    /** Vigente, Por vencer o En proceso: cuenta como "activa" para la regla de una sola licencia por empresa. */
    public function scopeActivas($query)
    {
        return $query->whereIn('estado', ['V', 'X', 'P']);
    }

    // ---- Cálculo del monto (el mismo que usa LicenciaForm) ----

    /**
     * Monto de cada período (lo que se cobra en cada renovación). La
     * implementación entra solo si NO es de cobro único.
     */
    public function recalcularMonto(): float
    {
        // Precio del plan pactado en la venta, no el actual del catálogo.
        $base = (float) $this->monto_plan_aplicado;
        $usuarios = $this->detalleUsuarios->sum(fn (LicenciaDetalleUsuario $d) => $d->cantidad * $d->precio_unitario_aplicado);
        $implementacion = $this->implementacion_unica ? 0 : (float) $this->implementacion;

        return max($base + $usuarios + $implementacion - $this->descuento, 0);
    }

    /**
     * Lo que se cobra en el PRIMER pago (venta nueva o activación): el monto
     * del período más la implementación de cobro único (si la tiene).
     */
    public function montoPrimerPago(): float
    {
        $unica = $this->implementacion_unica ? (float) $this->implementacion : 0;

        return (float) $this->monto + $unica;
    }

    // ---- Renovación (la usan Licencias y Pagos, para que la regla sea una sola) ----

    /** Null si se puede renovar; si no, el motivo listo para mostrar. */
    public function motivoNoRenovable(): ?string
    {
        if (! in_array($this->estado, ['V', 'X'], true)) {
            return "La licencia {$this->codigo_licencia} no está vigente. Si ya venció, crea una licencia nueva.";
        }

        if ($this->fecha_vencimiento->lt(today())) {
            return "La licencia {$this->codigo_licencia} ya venció el {$this->fecha_vencimiento->format('d/m/Y')}. Crea una licencia nueva.";
        }

        return null;
    }

    /**
     * [inicio, fin] del siguiente período. El nuevo inicio es el vencimiento
     * actual. El fin es un mes o un año después (sin pasarse de fin de mes:
     * 31/01 + 1 mes = 28/02), o $hasta si la licencia es personalizada.
     *
     * @return array{0: Carbon, 1: ?Carbon}
     */
    public function periodoRenovacion(?string $hasta = null): array
    {
        $inicio = $this->fecha_vencimiento->copy();

        $fin = match ($this->periodicidad) {
            'M' => $inicio->copy()->addMonthNoOverflow(),
            'A' => $inicio->copy()->addYearNoOverflow(),
            default => filled($hasta) ? Carbon::parse($hasta) : null,
        };

        return [$inicio, $fin];
    }

    public function getDiasRestantesAttribute(): int
    {
        return now()->startOfDay()->diffInDays($this->fecha_vencimiento, false);
    }
}