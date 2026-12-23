<?php

namespace App\Models\TipoUsuario;

use App\Models\Plan\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fila de tipo_usuario_has_plans: a qué plan pertenece un tipo de usuario y
 * cuánto cuesta cada usuario de ese tipo en ese plan. El periodo (mensual /
 * anual) es el del plan.
 */
class TipoUsuarioPlan extends Model
{
    protected $table = 'tipo_usuario_has_plans';

    protected $fillable = [
        'plan_id',
        'tipo_usuario_id',
        'costo',
    ];

    protected $casts = [
        'costo' => 'decimal:2',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function tipoUsuario(): BelongsTo
    {
        return $this->belongsTo(TipoUsuario::class, 'tipo_usuario_id');
    }
}
