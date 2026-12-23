<?php

namespace App\Models\Licencias;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pago de una licencia.
 *
 *   codigo           P000001, P000002... correlativo sin huecos (siguienteCodigo()).
 *   estado           P = Pendiente, F = Facturado, C = Pagado, X = Anulado.
 *                    Solo avanza: Pendiente -> Facturado -> Pagado (no se paga sin
 *                    facturar). Anular no borra: deja el pago en X.
 *
 * Los pagos ANULADOS no cuentan para nada (licencia, reportes, último pago...):
 * un scope global los excluye. Solo la tabla de Pagos los muestra, con
 * withoutGlobalScope(self::SIN_ANULADOS).
 *   fecha_pendiente  fecha de registro (siempre existe).
 *   fecha_facturado  cuándo se facturó (estado F o C).
 *   fecha_pagado     cuándo se pagó (estado C).
 *   monto            total del pago: periodo + implementación.
 *   fecha_vencimiento_anterior  NULL = primer pago (no extiende el vencimiento);
 *                               con fecha = renovación (extendió un periodo).
 */
class LicenciaPago extends Model
{
    protected $table = 'licencia_pagos';

    public $timestamps = false; // la tabla solo tiene created_at, no updated_at

    public const PENDIENTE = 'P';

    public const FACTURADO = 'F';

    public const PAGADO = 'C';

    public const ANULADO = 'X';

    /** Nombre del scope global que oculta los anulados. */
    public const SIN_ANULADOS = 'sin_anulados';

    /** estado => [texto, color del badge] */
    public const ESTADOS = [
        self::PENDIENTE => ['Pendiente', 'amber'],
        self::FACTURADO => ['Facturado', 'blue'],
        self::PAGADO => ['Pagado', 'green'],
        self::ANULADO => ['Anulado', 'zinc'],
    ];

    protected $fillable = [
        'codigo',
        'licencia_id',
        'estado',
        'fecha_pendiente',
        'fecha_facturado',
        'fecha_pagado',
        'fecha_anulado',
        'monto',
        'implementacion',
        'descripcion',
        'fecha_vencimiento_anterior',
        'fecha_vencimiento_nueva',
        'registrado_por',
        'facturado_por',
        'pagado_por',
        'anulado_por',
    ];

    protected $casts = [
        'fecha_pendiente' => 'datetime',
        'fecha_facturado' => 'datetime',
        'fecha_pagado' => 'datetime',
        'fecha_anulado' => 'datetime',
        'fecha_vencimiento_anterior' => 'date',
        'fecha_vencimiento_nueva' => 'date',
        'monto' => 'decimal:2',
        'implementacion' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(self::SIN_ANULADOS, function (Builder $q) {
            $q->where('licencia_pagos.estado', '!=', self::ANULADO);
        });

        static::creating(function (self $pago) {
            $pago->created_at ??= now();
        });
    }

    /**
     * Siguiente código: el número más alto + 1 (P000001 si no hay ninguno).
     * Cuenta también los anulados (conservan su código: no hay huecos).
     * Llamar DENTRO de una transacción: el lockForUpdate evita que dos
     * registros al mismo tiempo saquen el mismo número.
     */
    public static function siguienteCodigo(): string
    {
        $ultimo = (int) static::withoutGlobalScopes()
            ->lockForUpdate()
            ->max(\Illuminate\Support\Facades\DB::raw('CAST(SUBSTRING(codigo, 2) AS UNSIGNED)'));

        return 'P' . str_pad((string) ($ultimo + 1), 6, '0', STR_PAD_LEFT);
    }

    public function licencia(): BelongsTo
    {
        return $this->belongsTo(Licencias::class, 'licencia_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function facturadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'facturado_por');
    }

    public function pagadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pagado_por');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public static function estadoTexto(?string $estado): string
    {
        return self::ESTADOS[$estado][0] ?? '—';
    }

    public static function estadoColor(?string $estado): string
    {
        return self::ESTADOS[$estado][1] ?? 'zinc';
    }

    /** Primer pago de la licencia: no extendió el vencimiento. */
    public function getEsPrimerPagoAttribute(): bool
    {
        return $this->fecha_vencimiento_anterior === null;
    }

    public function getTipoTextoAttribute(): string
    {
        return $this->es_primer_pago ? 'Primer pago' : 'Renovación';
    }

    /**
     * Las 3 fechas con quién hizo cada una, para el tooltip del estado.
     *
     * @return array<int, array{etapa:string, fecha:?string, quien:?string}>
     */
    public function lineaDeEstados(): array
    {
        $f = fn($fecha) => $fecha?->format('d/m/Y H:i');

        $linea = [
            ['etapa' => 'Pendiente', 'fecha' => $f($this->fecha_pendiente), 'quien' => $this->registradoPor?->name],
            ['etapa' => 'Facturado', 'fecha' => $f($this->fecha_facturado), 'quien' => $this->facturadoPor?->name],
            ['etapa' => 'Pagado', 'fecha' => $f($this->fecha_pagado), 'quien' => $this->pagadoPor?->name],
        ];

        if ($this->estado === self::ANULADO) {
            $linea[] = ['etapa' => 'Anulado', 'fecha' => $f($this->fecha_anulado), 'quien' => $this->anuladoPor?->name];
        }

        return $linea;
    }
}
