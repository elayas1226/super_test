<?php

namespace App\Livewire\TiposUsuario;

use App\Models\Plan\Plan;
use App\Models\TipoUsuario\TipoUsuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

final class TiposUsuarioTabla extends PowerGridComponent
{
    public string $tableName = 'tiposUsuarioTablaTable';

    /** Con los JOIN, "id" a secas sería ambiguo (plans y la pivote también tienen id). */
    public string $sortField = 'tipos_usuario.id';

    /** El último creado arriba. */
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

    /**
     * Escucha el aviso que manda el componente TiposUsuario al guardar o al
     * activar/desactivar. No necesita hacer nada adentro: que Livewire
     * ejecute este método ya fuerza que PowerGrid vuelva a consultar.
     */
    #[On('tipo-usuario-guardado')]
    public function refrescar(): void
    {
        //
    }

    public function datasource(): Builder
    {
        // Sin este permiso no se consulta nada (responde 403).
        Gate::authorize('beta.tipos_usuario.index');

        // LEFT JOIN: los tipos antiguos (de antes de la pivote) no tienen plan y también se listan.
        return TipoUsuario::query()
            ->leftJoin('tipo_usuario_has_plans as h', 'h.tipo_usuario_id', '=', 'tipos_usuario.id')
            ->leftJoin('plans as p', 'p.id', '=', 'h.plan_id')
            ->select('tipos_usuario.*', 'h.plan_id', 'h.costo', 'p.nombre as plan_nombre', 'p.lapso as plan_lapso');
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('codigo')
            ->add('nombre')
            ->add('plan_html', function (TipoUsuario $t) {
                if (! $t->plan_id) {
                    return Blade::render('<flux:badge color="zinc" size="sm">Sin plan</flux:badge>');
                }

                return Blade::render(
                    '<div class="flex items-center gap-2"><span>{{ $nombre }}</span><x-badge-periodo :lapso="$lapso" /></div>',
                    ['nombre' => $t->plan_nombre, 'lapso' => $t->plan_lapso]
                );
            })
            ->add('costo')
            ->add('precio_formateado', fn(TipoUsuario $t) => $t->plan_id ? '$' . number_format((float) $t->costo, 2) : '—')
            ->add('activo')

            // Cuántas licencias activas (Vigente, Por vencer o En proceso) lo
            // usan ahora. Es una consulta por fila, pero el catálogo tiene
            // pocas filas, así que no pesa.
            ->add('en_uso', fn(TipoUsuario $t) => DB::table('licencia_detalle_usuarios as d')
                ->join('licencias as l', 'l.id', '=', 'd.licencia_id')
                ->where('d.tipo_usuario_id', $t->id)
                ->where('d.cantidad', '>', 0)
                ->whereIn('l.estado', ['V', 'X', 'P'])
                ->count())

            ->add('estado_badge', function (TipoUsuario $t) {
                [$label, $color] = $t->activo ? ['Activo', 'green'] : ['Inactivo', 'zinc'];

                return Blade::render(
                    '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                    ['color' => $color, 'label' => $label]
                );
            });
    }

    public function columns(): array
    {
        return [
            Column::make('Código', 'codigo', 'tipos_usuario.codigo')
                ->sortable()
                ->searchable(),

            Column::make('Nombre', 'nombre', 'tipos_usuario.nombre')
                ->bodyAttribute('pg-flex') // se queda con el espacio que sobra (app.css)
                ->sortable()
                ->searchable(),

            Column::make('Plan', 'plan_html', 'p.nombre')
                ->sortable(),

            Column::make('Precio unitario', 'precio_formateado', 'h.costo')
                ->sortable(),

            Column::make('Licencias activas', 'en_uso'),

            Column::make('Estado', 'estado_badge', 'tipos_usuario.activo')
                ->sortable(),

            // La columna de acciones SIEMPRE se declara: PowerGrid la exige
            // porque esta clase define actions(), aunque para este usuario
            // no haya botones. Lo que varía por permiso es qué botones hay.
            Column::action('Acciones'),
        ];
    }

    public function filters(): array
    {
        return [
            Filter::inputText('codigo', 'tipos_usuario.codigo')->operators(['contains']),
            Filter::inputText('nombre', 'tipos_usuario.nombre')->operators(['contains']),
            Filter::select('plan_html', 'h.plan_id')
                ->dataSource(
                    Plan::query()->orderBy('nombre')->orderByRaw("FIELD(lapso, 'M', 'A')")->get()
                        ->map(fn(Plan $p) => ['id' => $p->id, 'nombre' => $p->nombre . ' (' . Plan::periodoTexto($p->lapso) . ')'])
                )
                ->optionValue('id')
                ->optionLabel('nombre'),
            Filter::boolean('activo', 'tipos_usuario.activo'),
        ];
    }

    /**
     * Los botones se deciden fila por fila y solo aparecen si el usuario
     * tiene el permiso. Disparan un evento que escucha el componente
     * TiposUsuario, que vuelve a validar el permiso en el servidor.
     */
    public function actions(TipoUsuario $row): array
    {
        $botones = [];

        if (Gate::allows('beta.tipos_usuario.edit')) {
            $botones[] = Button::add('edit')
                ->slot(Blade::render('<flux:icon.pencil-square class="size-4" />'))
                ->id()
                ->class('btn-accion btn-ambar')
                ->tooltip('Editar tipo de usuario')
                ->dispatch('editar-tipo-usuario', ['id' => $row->id]);
        }

        if (Gate::allows('beta.tipos_usuario.desactivar')) {
            $botones[] = $row->activo
                ? Button::add('estado')
                ->slot(Blade::render('<flux:icon.no-symbol class="size-4" />'))
                ->id()
                ->class('btn-accion btn-rojo')
                ->tooltip('Desactivar tipo de usuario')
                ->dispatch('confirmar-estado-tipo-usuario', ['id' => $row->id])
                : Button::add('estado')
                ->slot(Blade::render('<flux:icon.check-circle class="size-4" />'))
                ->id()
                ->class('btn-accion btn-verde')
                ->tooltip('Reactivar tipo de usuario')
                ->dispatch('confirmar-estado-tipo-usuario', ['id' => $row->id]);
        }

        return $botones;
    }
}
