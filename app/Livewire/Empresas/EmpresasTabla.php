<?php

namespace App\Livewire\Empresas;

use App\Models\Empresa\Empresa;
use App\Support\Paises;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

final class EmpresasTabla extends PowerGridComponent
{
    public string $tableName = 'empresasTablaTable';

    // Orden por defecto: la última empresa creada primero (el id crece con cada alta).
    // Si el usuario ordena por otra columna, esa elección manda hasta que recargue.
    public string $sortField = 'id';

    public string $sortDirection = 'desc';

    public function setUp(): array
    {
        // $this->showCheckBox();

        return [
            PowerGrid::header()
                ->showSearchInput(),
            PowerGrid::footer()
                ->showPerPage()
                ->showRecordCount(),

            // Detalle desplegable de cada fila (razón social, NIT, correo, teléfono, etc.), como en Licencias.
            // Se abre con el botón "Ver detalles" que va junto al menú de tres puntos (campo acciones_menu).
            // Ver resources/views/livewire/empresas/detalle.blade.php
            PowerGrid::detail()
                ->view('livewire.empresas.detalle'),
        ];
    }

    /**
     * Escucha el aviso que manda el componente Empresas al guardar o al
     * activar/desactivar. No necesita hacer nada adentro: que Livewire
     * ejecute este método ya fuerza que PowerGrid vuelva a consultar.
     */
    #[On('empresa-guardada')]
    public function refrescar(): void
    {
        //
    }

    public function datasource(): Builder
    {
        // Sin este permiso no se consulta nada (responde 403).
        Gate::authorize('beta.empresas.index');

        // usuarios_registrados: usuarios ACTIVOS del CMMS de esa empresa, sin el usuario
        // de soporte que crea beta al dar de alta la empresa (soporte.*): es nuestro.
        // licenciasActivas (con su plan y la suma de usuarios contratados): una sola
        // consulta para toda la página, sin N+1.
        return Empresa::query()
            ->select('empresas.*')
            ->selectSub(
                DB::table('users')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('users.empresa_id', 'empresas.id')
                    ->where('users.active', 1)
                    ->where('users.username', 'not like', 'soporte.%'),
                'usuarios_registrados'
            )
            ->with(['licenciasActivas' => fn($q) => $q
                ->with('plan')
                ->withSum('detalleUsuarios as usuarios_contratados', 'cantidad')]);
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('cod')
            ->add('razon_social')
            ->add('nombre_comercial')
            ->add('nit')
            ->add('slug')
            ->add('email')
            ->add('telefono')
            ->add('active')
            ->add('pais')
            // En la base está el código (CL, PE…); en la tabla se muestra el nombre del país.
            ->add('pais_nombre', fn(Empresa $model) => Paises::nombre($model->pais))
            ->add('direccion')

            // Empresa: nombre comercial y, debajo, razón social · correo
            ->add('empresa_html', fn(Empresa $model) => Blade::render(
                '<x-empresas.nombre :nombre="$n" :razon="$r" :email="$e" />',
                ['n' => $model->nombre_comercial, 'r' => $model->razon_social, 'e' => $model->email]
            ))

            // Badge de estado: verde si está activa, gris si está inactiva
            ->add('estado_badge', function (Empresa $model) {
                [$label, $color] = $model->active ? ['Activa', 'green'] : ['Inactiva', 'zinc'];

                return Blade::render(
                    '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                    ['color' => $color, 'label' => $label]
                );
            })

            // Licencia: demo, "Con licencia" + código de la licencia activa, o "Sin licencia"
            ->add('licencia_html', fn(Empresa $model) => Blade::render(
                '<x-empresas.licencia :codigo="$c" :con-licencia="$con" :demo-hasta="$demo" />',
                [
                    'c' => $model->licenciasActivas->first()?->codigo_licencia,
                    'con' => $model->con_licencia === '1',
                    'demo' => $model->trial_ends_at,
                ]
            ))

            // Plan de la licencia activa, con su periodo
            ->add('plan_html', fn(Empresa $model) => Blade::render(
                '<x-empresas.plan :nombre="$n" :lapso="$l" />',
                ['n' => $model->licenciasActivas->first()?->plan?->nombre, 'l' => $model->licenciasActivas->first()?->plan?->lapso]
            ))

            // Monto por periodo de la licencia activa
            ->add('monto_html', fn(Empresa $model) => Blade::render(
                '<x-empresas.monto :monto="$m" :periodicidad="$p" />',
                ['m' => $model->licenciasActivas->first()?->monto, 'p' => $model->licenciasActivas->first()?->periodicidad]
            ))

            // Usuarios: registrados / contratados (suma de sus licencias activas), con barra de llenado
            ->add('usuarios_html', fn(Empresa $model) => Blade::render(
                '<x-empresas.usuarios :registrados="$r" :contratados="$c" />',
                ['r' => (int) $model->usuarios_registrados, 'c' => (int) $model->licenciasActivas->sum('usuarios_contratados')]
            ))

            // Próximo pago = vencimiento de su licencia activa (la que vence primero)
            ->add('proximo_pago', fn(Empresa $model) => Blade::render(
                '<x-empresas.proximo-pago :fecha="$f" />',
                ['f' => $model->licenciasActivas->first()?->fecha_vencimiento]
            ))

            // Menú de tres puntos con las acciones de la fila + botón "Ver detalles" a su izquierda
            // (components/menu-acciones.blade.php, el mismo de Licencias).
            ->add('acciones_menu', function (Empresa $model) {
                return Blade::render(
                    '<x-menu-acciones :items="$items" :detalle="$detalle" />',
                    ['items' => $this->accionesDe($model), 'detalle' => "toggleDetail('{$model->id}')"]
                );
            })

            ->add('created_at_formatted', fn(Empresa $model) => Carbon::parse($model->created_at)->format('d/m/Y H:i:s'));
    }

    /**
     * La tabla muestra lo esencial; el resto (razón social, NIT, correo, teléfono, país, último pago...)
     * está en el detalle desplegable. Las columnas ocultas siguen siendo buscables: el buscador de arriba
     * encuentra una empresa por su razón social, NIT, correo, teléfono o país aunque no se vean.
     */
    public function columns(): array
    {
        return [
            // Column::make('Id', 'id'),

            Column::make('Código', 'cod')
                ->sortable()
                ->searchable(),

            // Nombre comercial + razón social · correo debajo
            Column::make('Empresa', 'empresa_html', 'nombre_comercial')
                ->bodyAttribute('pg-flex') // se queda con el espacio que sobra (app.css)
                ->sortable()
                ->searchable(),

            Column::make('País', 'pais_nombre', 'pais')
                ->sortable()
                ->searchable(),

            Column::make('Razón social', 'razon_social')->searchable()->hidden(),
            Column::make('NIT', 'nit')->searchable()->hidden(),
            Column::make('Email', 'email')->searchable()->hidden(),
            Column::make('Teléfono', 'telefono')->searchable()->hidden(),
            Column::make('País', 'pais')->searchable()->hidden(),

            Column::make('Licencia', 'licencia_html'),

            Column::make('Plan', 'plan_html'),

            // El monto solo lo ve quien puede ver montos de licencias
            ...(Gate::allows('beta.licenses.monto.ver')
                ? [Column::make('Monto', 'monto_html')]
                : []),

            Column::make('Usuarios', 'usuarios_html'),

            Column::make('Próximo pago', 'proximo_pago'),

            Column::make('Estado', 'estado_badge', 'active')
                ->sortable(),

            // Una sola columna con "Ver detalles" + el menú de tres puntos.
            Column::make('Acciones', 'acciones_menu'),
        ];
    }

    public function filters(): array
    {
        return [
            Filter::inputText('cod')->operators(['contains']),
            Filter::inputText('nombre_comercial')->operators(['contains']),
            Filter::boolean('active'),
        ];
    }

    // Los items del menú llaman a estos métodos; cada uno reenvía el aviso al componente Empresas (el del
    // modal), que vuelve a validar el permiso en el servidor.

    public function editarEmpresa(int $id): void
    {
        $this->dispatch('editar-empresa', id: $id);
    }

    public function estadoEmpresa(int $id): void
    {
        $this->dispatch('confirmar-estado-empresa', id: $id);
    }

    /**
     * Las acciones se deciden fila por fila y solo aparecen si el usuario tiene el permiso. Van dentro del
     * menú de tres puntos (los íconos de colores de siempre, cada uno con su tooltip).
     *
     * @return array<int, array<string, string>>
     */
    private function accionesDe(Empresa $row): array
    {
        $items = [];
        $id = (int) $row->id;

        if (Gate::allows('beta.empresas.edit')) {
            $items[] = ['wire' => "editarEmpresa({$id})", 'etiqueta' => 'Editar empresa', 'icono' => 'pencil-square', 'clase' => 'btn-ambar'];
        }

        if (Gate::allows('beta.empresas.desactivar')) {
            $items[] = $row->active
                ? ['wire' => "estadoEmpresa({$id})", 'etiqueta' => 'Desactivar empresa', 'icono' => 'no-symbol', 'clase' => 'btn-rojo']
                : ['wire' => "estadoEmpresa({$id})", 'etiqueta' => 'Reactivar empresa', 'icono' => 'check-circle', 'clase' => 'btn-verde'];
        }

        return $items;
    }
}
