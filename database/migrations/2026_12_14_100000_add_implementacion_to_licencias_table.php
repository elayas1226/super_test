<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costo de implementación de una licencia (puesta en marcha: configuración,
 * carga de datos, capacitación).
 *
 *   implementacion        Monto en USD. 0 = la licencia no tiene implementación.
 *   implementacion_unica  1 = se cobra solo en el primer pago (venta nueva o
 *                         activación); las renovaciones no la incluyen.
 *                         0 = se cobra en cada pago: va sumada en licencias.monto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('licencias', function (Blueprint $table) {
            $table->decimal('implementacion', 12, 2)->default(0)->after('descuento')
                ->comment('Costo de implementación en USD (0 = sin implementación)');
            $table->boolean('implementacion_unica')->default(true)->after('implementacion')
                ->comment('1 = se cobra solo en el primer pago; 0 = se cobra en cada pago (incluida en monto)');
        });
    }

    public function down(): void
    {
        Schema::table('licencias', function (Blueprint $table) {
            $table->dropColumn(['implementacion', 'implementacion_unica']);
        });
    }
};
