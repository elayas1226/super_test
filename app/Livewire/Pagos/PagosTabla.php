<?php

namespace App\Livewire\Pagos;

use App\Models\Licencias\LicenciaPago;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

/**
 * Pantalla general de pagos: TODOS los pagos de TODAS las licencias (también
 * los anulados), el último registrado arriba. El estado se cambia haciendo
 * clic en su badge (componente x-pago-estado).
 */
final class PagosTabla extends PowerGridComponent
{
    public string $tableName = 'pagosTablaTable';

    /** El último registrado arriba (el id sigue el orden del código P000001...). */
    public string $sortField = 'licencia_pagos.id';

    public string $sortDirection = 'desc';

    public function setUp(): array
    {
        return [
            PowerGrid::header()
                ->showSearchInput(),
            PowerGrid::footer()
                ->showPerPage()
                ->showRecordCount(),
        ];
    }

    /** Escucha el aviso del componente Pagos al registrar, editar, cambiar estado o anular. */
    #[On('pago-guardado')]
    public function refrescar(): void
    {
        //
    }

    public function datasource(): Builder
    {
        Gate::authorize('beta.pagos.index');

        // with(): evita N+1 (licencia -> empresa, licencia -> plan, y quién hizo cada estado).
        // es_ultimo: si es el pago más reciente de su licencia (solo ese se puede anular).
        // withoutGlobalScope: aquí SÍ se ven los anulados (el resto del sistema los ignora).
        // es_ultimo no cuenta los anulados.
        return LicenciaPago::withoutGlobalScope(LicenciaPago::SIN_ANULADOS)
            ->select('licencia_pagos.*')
            ->selectRaw("licencia_pagos.id = (SELECT MAX(lp2.id) FROM licencia_pagos lp2 WHERE lp2.licencia_id = licencia_pagos.licencia_id AND lp2.estado <> 'X') AS es_ultimo")
            ->with(['licencia.empresa', 'licencia.plan', 'registradoPor', 'facturadoPor', 'pagadoPor', 'anuladoPor']);
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        $puedeCambiar = Gate::allows('beta.pagos.estado');

        return PowerGrid::fields()
            ->add('id')
            ->add('codigo')
            ->add('fecha_pendiente')
            // Solo la fecha: la hora se ve en el tooltip del estado.
            ->add('fecha_registro_formatted', fn(LicenciaPago $p) => $p->fecha_pendiente->format('d/m/Y'))

            ->add('empresa_nombre', fn(LicenciaPago $p) => e($p->licencia?->empresa?->nombre_comercial ?? '—'))
            ->add('codigo_licencia', fn(LicenciaPago $p) => e($p->licencia?->codigo_licencia ?? '—'))
            ->add('plan_nombre', fn(LicenciaPago $p) => e($p->licencia?->plan?->nombre ?? '—'))

            ->add('monto')
            ->add('monto_formatted', fn(LicenciaPago $p) => '$' . number_format((float) $p->monto, 2))
            ->add('implementacion_formatted', fn(LicenciaPago $p) => (float) $p->implementacion > 0 ? '$' . number_format((float) $p->implementacion, 2) : '—')

            // Sin fecha_vencimiento_anterior = primer pago (no extendió); con ella, renovación.
            ->add('tipo_badge', fn(LicenciaPago $p) => Blade::render(
                '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                $p->es_primer_pago
                    ? ['color' => 'sky', 'label' => 'Primer pago']
                    : ['color' => 'violet', 'label' => 'Renovación']
            ))

            ->add('estado')
            ->add('estado_badge', fn(LicenciaPago $p) => Blade::render(
                '<x-pago-estado :pago="$pago" :puede-cambiar="$puede" />',
                ['pago' => $p, 'puede' => $puedeCambiar]
            ))

            ->add('registrado_por_nombre', fn(LicenciaPago $p) => e($p->registradoPor?->name ?? '—'))
            ->add('fecha_vencimiento_nueva_formatted', fn(LicenciaPago $p) => optional($p->fecha_vencimiento_nueva)->format('d/m/Y') ?? '—');
    }

    public function columns(): array
    {
        $verMontos = Gate::allows('beta.reportes.montos');

        // Orden: código, licencia, empresa, plan, tipo, monto, implementación,
        // estado, fecha de registro, vence ahora, registrado por y acciones.
        // pg-flex: la columna que se queda con el espacio que sobra (ver app.css).
        return [
            Column::make('Código', 'codigo', 'licencia_pagos.codigo')
                ->sortable()
                ->searchable(),

            Column::make('Licencia', 'codigo_licencia')
                ->sortable()
                ->searchable(),

            Column::make('Empresa', 'empresa_nombre')
                ->bodyAttribute('pg-flex') // se queda con el espacio que sobra (app.css)
                ->sortable()
                ->searchable(),

            Column::make('Plan', 'plan_nombre')
                ->sortable()
                ->searchable(),

            Column::make('Tipo', 'tipo_badge'),

            // El monto es un dato delicado: solo lo ve quien tiene el permiso de montos de reportes.
            ...($verMontos
                ? [
                    Column::make('Monto', 'monto_formatted', 'licencia_pagos.monto')->sortable(),
                    Column::make('Implementación', 'implementacion_formatted', 'licencia_pagos.implementacion')->sortable(),
                ]
                : []),

            Column::make('Estado', 'estado_badge', 'licencia_pagos.estado')
                ->sortable(),

            Column::make('Fecha de registro', 'fecha_registro_formatted', 'licencia_pagos.fecha_pendiente')
                ->sortable(),

            Column::make('Vence ahora', 'fecha_vencimiento_nueva_formatted', 'licencia_pagos.fecha_vencimiento_nueva')
                ->sortable(),

            Column::make('Registrado por', 'registrado_por_nombre'),

            ...(Gate::any(['beta.pagos.edit', 'beta.pagos.eliminar'])
                ? [Column::action('Acciones')]
                : []),
        ];
    }

    public function actions(LicenciaPago $row): array
    {
        $botones = [];

        // Pendiente: se edita todo menos la licencia. Facturado: solo la fecha de facturación.
        if (Gate::allows('beta.pagos.edit') && in_array($row->estado, [LicenciaPago::PENDIENTE, LicenciaPago::FACTURADO], true)) {
            $botones[] = Button::add('edit')
                ->slot(Blade::render('<flux:icon.pencil-square class="size-4" />'))
                ->id()
                ->class('btn-accion btn-ambar')
                ->tooltip($row->estado === LicenciaPago::FACTURADO ? 'Corregir fecha de facturación' : 'Editar pago')
                ->dispatch('editar-pago', ['id' => $row->id]);
        }

        // Anular: solo Pendiente y solo el último pago de su licencia.
        if (Gate::allows('beta.pagos.eliminar') && $row->estado === LicenciaPago::PENDIENTE && (bool) $row->es_ultimo) {
            $botones[] = Button::add('eliminar')
                ->slot(Blade::render('<flux:icon.trash class="size-4" />'))
                ->id()
                ->class('btn-accion btn-rojo')
                ->tooltip('Anular pago')
                ->dispatch('confirmar-eliminar-pago', ['id' => $row->id]);
        }

        return $botones;
    }

    public function filters(): array
    {
        return [
            Filter::select('estado_badge', 'licencia_pagos.estado')
                ->dataSource(collect(LicenciaPago::ESTADOS)->map(fn($e, $codigo) => ['id' => $codigo, 'nombre' => $e[0]])->values())
                ->optionValue('id')
                ->optionLabel('nombre'),
            Filter::datepicker('fecha_registro_formatted', 'licencia_pagos.fecha_pendiente'),
            Filter::datepicker('fecha_vencimiento_nueva_formatted', 'licencia_pagos.fecha_vencimiento_nueva'),
        ];
    }
}
