<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parte de cada pago que corresponde a implementación.
 * licencia_pagos.monto sigue siendo el TOTAL cobrado (período + implementación);
 * esta columna solo dice cuánto de ese total fue implementación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('licencia_pagos', function (Blueprint $table) {
            $table->decimal('implementacion', 12, 2)->default(0)->after('monto')
                ->comment('Parte del monto que es implementación en USD (0 = no incluye)');
        });
    }

    public function down(): void
    {
        Schema::table('licencia_pagos', function (Blueprint $table) {
            $table->dropColumn('implementacion');
        });
    }
};
