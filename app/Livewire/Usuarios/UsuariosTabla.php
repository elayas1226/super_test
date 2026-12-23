<?php

namespace App\Livewire\Usuarios;

use App\Models\User;
use App\Services\RolesUsuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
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

final class UsuariosTabla extends PowerGridComponent
{
    public string $tableName = 'usuariosTablaTable';

    /** El último creado arriba. */
    public string $sortField = 'id';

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
     * Escucha el aviso del componente Usuarios al guardar o al activar/desactivar.
     * No necesita hacer nada: que Livewire lo ejecute ya fuerza que PowerGrid
     * vuelva a consultar.
     */
    #[On('usuario-guardado')]
    public function refrescar(): void
    {
        //
    }

    public function datasource(): Builder
    {
        // Sin este permiso no se consulta nada (responde 403).
        Gate::authorize('beta.usuarios.index');

        // Solo el personal interno de Software4tech.
        return User::query()->internos();
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('name')
            ->add('email')
            ->add('cargo')

            // El rol sale de model_has_roles. Una consulta por fila, pero la tabla es chica.
            ->add('rol_badge', function (User $u) {
                $rol = RolesUsuario::rolDe($u->id);

                [$label, $color] = $rol
                    ? [$rol->name, $rol->esDelSistema() ? 'violet' : 'blue']
                    : ['Sin rol', 'zinc'];

                return Blade::render(
                    '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                    ['color' => $color, 'label' => $label]
                );
            })

            // Cuántos permisos extra (además de los de su rol) tiene este usuario.
            ->add('extras', fn(User $u) => DB::table('model_has_permissions')
                ->where('model_type', User::PERMISOS_MODEL_TYPE)
                ->where('model_id', $u->id)
                ->count())

            ->add('estado_badge', function (User $u) {
                [$label, $color] = (int) $u->active === 1 ? ['Activo', 'green'] : ['Inactivo', 'zinc'];

                return Blade::render(
                    '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                    ['color' => $color, 'label' => $label]
                );
            });
    }

    public function columns(): array
    {
        return [
            Column::make('Nombre', 'name')
                ->bodyAttribute('pg-flex') // se queda con el espacio que sobra (app.css)
                ->sortable()
                ->searchable(),

            Column::make('Correo', 'email')
                ->sortable()
                ->searchable(),

            Column::make('Cargo', 'cargo')
                ->sortable()
                ->searchable(),

            Column::make('Rol', 'rol_badge'),

            Column::make('Permisos extra', 'extras'),

            Column::make('Estado', 'estado_badge', 'active')
                ->sortable(),

            // La columna de acciones SIEMPRE se declara: PowerGrid la exige porque esta
            // clase define actions(), aunque para este usuario no haya botones.
            Column::action('Acciones'),
        ];
    }

    public function filters(): array
    {
        return [
            Filter::inputText('name')->operators(['contains']),
            Filter::inputText('email')->operators(['contains']),
            Filter::boolean('active'),
        ];
    }

    /**
     * Los botones se deciden fila por fila y según tus permisos. Disparan un
     * evento que escucha el componente Usuarios, que vuelve a validar el permiso.
     * Desactivarte a ti mismo no se ofrece.
     */
    public function actions(User $row): array
    {
        $botones = [];

        if (Gate::allows('beta.usuarios.edit')) {
            $botones[] = Button::add('edit')
                ->slot(Blade::render('<flux:icon.pencil-square class="size-4" />'))
                ->id()
                ->class('btn-accion btn-ambar')
                ->tooltip('Editar usuario')
                ->dispatch('editar-usuario', ['id' => $row->id]);
        }

        if (Gate::allows('beta.usuarios.permisos')) {
            $botones[] = Button::add('permisos')
                ->slot(Blade::render('<flux:icon.key class="size-4" />'))
                ->id()
                ->class('btn-accion btn-violeta')
                ->tooltip('Permisos extra del usuario')
                ->dispatch('permisos-usuario', ['id' => $row->id]);
        }

        if (Gate::allows('beta.usuarios.desactivar') && $row->id !== Auth::id()) {
            $botones[] = (int) $row->active === 1
                ? Button::add('estado')
                ->slot(Blade::render('<flux:icon.no-symbol class="size-4" />'))
                ->id()
                ->class('btn-accion btn-rojo')
                ->tooltip('Desactivar usuario')
                ->dispatch('confirmar-estado-usuario', ['id' => $row->id])
                : Button::add('estado')
                ->slot(Blade::render('<flux:icon.check-circle class="size-4" />'))
                ->id()
                ->class('btn-accion btn-verde')
                ->tooltip('Reactivar usuario')
                ->dispatch('confirmar-estado-usuario', ['id' => $row->id]);
        }

        return $botones;
    }
}
