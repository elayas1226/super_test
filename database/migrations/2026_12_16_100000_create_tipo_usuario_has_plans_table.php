<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos de usuario por plan.
 *
 *   tipo_usuario_has_plans  Cada tipo de usuario pertenece a UN plan y ahí
 *                           tiene su costo. El periodo (mensual / anual) es
 *                           el del plan (plans.lapso).
 *   tipos_usuario           Ya no guarda precio. El código deja de ser único:
 *                           GT-1 es el nivel del cargo y se repite entre planes
 *                           (y también dentro de uno mismo).
 *   licencias               monto_plan_aplicado: precio del plan pactado en la
 *                           venta (igual que precio_unitario_aplicado de los
 *                           usuarios). Si después cambia el precio del plan, la
 *                           licencia no cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipo_usuario_has_plans', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('plan_id');
            $table->unsignedInteger('tipo_usuario_id');
            $table->decimal('costo', 10, 2)->comment('Precio por usuario de este tipo en este plan (periodo = plans.lapso)');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['plan_id', 'tipo_usuario_id'], 'tipo_usuario_has_plans_unico');
            $table->index('tipo_usuario_id', 'tipo_usuario_has_plans_tipo_index');
            $table->foreign('plan_id', 'tipo_usuario_has_plans_plan_foreign')->references('id')->on('plans');
            $table->foreign('tipo_usuario_id', 'tipo_usuario_has_plans_tipo_foreign')->references('id')->on('tipos_usuario');
        });

        Schema::table('tipos_usuario', function (Blueprint $table) {
            $table->dropUnique('tipos_usuario_codigo_unique');
            $table->dropColumn('precio_unitario');
        });

        Schema::table('licencias', function (Blueprint $table) {
            $table->decimal('monto_plan_aplicado', 12, 2)->default(0)->after('plan_id')
                ->comment('Precio del plan pactado en la venta (copia de plans.monto)');
        });

        // Las licencias que ya existían toman el precio actual de su plan.
        DB::statement('UPDATE licencias l JOIN plans p ON p.id = l.plan_id SET l.monto_plan_aplicado = p.monto');
    }

    public function down(): void
    {
        Schema::table('licencias', function (Blueprint $table) {
            $table->dropColumn('monto_plan_aplicado');
        });

        Schema::table('tipos_usuario', function (Blueprint $table) {
            $table->decimal('precio_unitario', 10, 2)->default(0)->after('nombre');
        });

        Schema::dropIfExists('tipo_usuario_has_plans');
    }
};
