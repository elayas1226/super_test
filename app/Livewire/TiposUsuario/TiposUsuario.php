<?php

namespace App\Livewire\TiposUsuario;

use App\Models\Plan\Plan;
use App\Models\TipoUsuario\TipoUsuario;
use App\Models\TipoUsuario\TipoUsuarioPlan;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Tipos de usuario por plan. Cada tipo pertenece a UN plan y ahí tiene su
 * costo (tipo_usuario_has_plans). El periodo es el del plan. Cada fila es
 * independiente: renombrar o desactivar una no toca las de otros planes.
 */
class TiposUsuario extends Component
{
    /**
     * Null = se está creando un tipo nuevo.
     * Con valor = se está editando el tipo con ese id.
     *
     * #[Locked]: sin esto, cualquiera podría cambiar este id desde el
     * navegador y hacer que "Guardar cambios" edite OTRO tipo.
     */
    #[Locked]
    public ?int $tipo_id = null;

    public string $codigo = '';

    /** Sin tipo: el select puede mandar '' mientras no se elige nada. */
    public $plan_id = null;

    /**
     * Costo por usuario en el plan elegido (tipo_usuario_has_plans.costo).
     * Sin tipo a propósito: si el campo numérico queda vacío, el navegador
     * manda '' y una propiedad `float` estricta lanzaría error.
     */
    public $precio_unitario = '';

    public string $nombre = '';

    // ---- Modal de activar / desactivar ----

    #[Locked]
    public ?int $estado_id = null;

    /** true = se va a reactivar; false = se va a desactivar. */
    #[Locked]
    public bool $estado_activar = false;

    public string $estado_tipo = '';

    /** Cuántas licencias activas tienen este tipo (solo informativo). */
    public int $estado_en_uso = 0;

    public function mount(): void
    {
        Gate::authorize('beta.tipos_usuario.index');
    }

    /**
     * Validación en tiempo real: se dispara cada vez que el valor de un campo
     * con wire:model.live cambia (ver el blade).
     */
    public function updated(string $property): void
    {
        $this->validarCampo($property);
    }

    /**
     * Al elegir el plan: si el código está vacío, se propone el siguiente de
     * ESE plan (último GT-n + 1). Si ya tiene algo escrito, no se toca.
     */
    public function updatedPlanId(): void
    {
        if (trim($this->codigo) === '' && filled($this->plan_id)) {
            $this->codigo = $this->sugerirCodigo((int) $this->plan_id);
            $this->resetErrorBag('codigo');
        }
    }

    /**
     * Valida UN solo campo, sin esperar a "Guardar". La llaman updated()
     * (el valor cambió) y wire:blur (el usuario salió del campo, aunque no
     * haya escrito nada: Livewire no manda valores sin cambios, pero una
     * acción sí se manda siempre). El nombre llega del navegador, por eso
     * solo se acepta si está en rules().
     */
    public function validarCampo(string $campo): void
    {
        if (array_key_exists($campo, $this->rules())) {
            $this->validateOnly($campo);
        }
    }

    /**
     * No reemplaza la validación de guardar(), que revisa todo antes de
     * tocar la base de datos: solo decide si el botón se deja presionar.
     */
    public function getPuedeGuardarProperty(): bool
    {
        $completos = trim($this->codigo) !== ''
            && filled($this->plan_id)
            && trim($this->nombre) !== ''
            && trim((string) $this->precio_unitario) !== '';

        return $completos && $this->getErrorBag()->isEmpty();
    }

    protected function rules(): array
    {
        return [
            // El código NO es único: GT-1 es el nivel del cargo y se repite.
            'codigo' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/'],
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')],
            // La columna es decimal(10,2): hasta 99,999,999.99 con 2 decimales.
            'precio_unitario' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'nombre' => ['required', 'string', 'max:60'],
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'codigo.max' => 'El código no puede superar los :max caracteres.',
            'codigo.regex' => 'El código solo puede tener letras, números y guiones (ej. GT-4).',
            'nombre.max' => 'El nombre no puede superar los :max caracteres.',
            'plan_id.required' => 'Elige el plan al que pertenece este tipo.',
            'plan_id.exists' => 'El plan elegido ya no existe.',
            'precio_unitario.numeric' => 'Escribe un precio válido, por ejemplo: 10 o 7.50',
            'precio_unitario.min' => 'El precio no puede ser negativo.',
            'precio_unitario.max' => 'Ese precio es demasiado alto.',
            'precio_unitario.decimal' => 'El precio admite como máximo 2 decimales.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'codigo' => 'código',
            'plan_id' => 'plan',
            'nombre' => 'nombre',
            'precio_unitario' => 'precio unitario',
        ];
    }

    /**
     * Siguiente código del plan: el GT-n más alto de ese plan + 1 (GT-1 si
     * el plan no tiene ninguno). Con el número más alto, no con un conteo.
     */
    private function sugerirCodigo(int $planId): string
    {
        $siguiente = (int) TipoUsuario::query()
            ->join('tipo_usuario_has_plans as h', 'h.tipo_usuario_id', '=', 'tipos_usuario.id')
            ->where('h.plan_id', $planId)
            ->whereRaw('tipos_usuario.codigo REGEXP ?', ['^GT-[0-9]+$'])
            ->max(DB::raw('CAST(SUBSTRING(tipos_usuario.codigo, 4) AS UNSIGNED)')) + 1;

        return 'GT-' . $siguiente;
    }

    /**
     * Botón "+ Nuevo tipo". Limpia el formulario por si el modal quedó con
     * datos de una edición anterior.
     */
    public function nuevo(): void
    {
        // El código queda vacío: se propone al elegir el plan.
        $this->reset(['tipo_id', 'codigo', 'plan_id', 'nombre', 'precio_unitario']);
        $this->resetErrorBag();
    }

    /**
     * Lo dispara el botón de lápiz de la tabla. Se puede invocar desde el
     * navegador aunque el botón esté oculto, así que el permiso se valida aquí.
     */
    #[On('editar-tipo-usuario')]
    public function abrirEdicion(int $id): void
    {
        if (! $this->autorizar('beta.tipos_usuario.edit')) {
            return;
        }

        $tipo = TipoUsuario::with('asignacion')->findOrFail($id);

        $this->tipo_id = $tipo->id;
        $this->codigo = (string) $tipo->codigo;
        // Tipos antiguos (de antes de la pivote) no tienen plan: se elige al editar.
        $this->plan_id = $tipo->asignacion?->plan_id;
        $this->precio_unitario = $tipo->asignacion
            ? number_format((float) $tipo->asignacion->costo, 2, '.', '')
            : '';
        $this->nombre = (string) $tipo->nombre;

        $this->resetErrorBag();
        $this->modal('nuevo-tipo-usuario')->show();
    }

    public function guardar(): void
    {
        $editando = $this->tipo_id !== null;

        if (! $this->autorizar($editando ? 'beta.tipos_usuario.edit' : 'beta.tipos_usuario.create')) {
            return;
        }

        $this->codigo = Str::upper(trim($this->codigo));
        $this->nombre = trim($this->nombre);
        $this->precio_unitario = trim((string) $this->precio_unitario);

        $this->validate();

        $tipo = DB::transaction(function () use ($editando) {
            $datos = ['codigo' => $this->codigo, 'nombre' => $this->nombre];

            if ($editando) {
                $tipo = TipoUsuario::findOrFail($this->tipo_id);
                $tipo->update($datos);
            } else {
                $tipo = TipoUsuario::create($datos + ['activo' => true]);
            }

            // Un tipo = un plan: se crea o se actualiza su única fila en la pivote.
            TipoUsuarioPlan::updateOrCreate(
                ['tipo_usuario_id' => $tipo->id],
                ['plan_id' => (int) $this->plan_id, 'costo' => round((float) $this->precio_unitario, 2)],
            );

            return $tipo;
        });

        $plan = Plan::find($this->plan_id);
        $donde = $plan ? " en {$plan->nombre} (" . Plan::periodoTexto($plan->lapso) . ')' : '';
        $mensaje = $editando
            ? "El tipo {$tipo->codigo} {$tipo->nombre}{$donde} se actualizó correctamente."
            : "El tipo {$tipo->codigo} {$tipo->nombre}{$donde} se creó correctamente.";

        $this->modal('nuevo-tipo-usuario')->close();
        $this->dispatch('tipo-usuario-guardado'); // refresca la tabla

        Flux::toast(heading: 'Listo', text: $mensaje, variant: 'success');

        $this->nuevo();
    }

    /**
     * Cuántas licencias activas (Vigente, Por vencer o En proceso) tienen
     * este tipo con al menos un usuario. Es una consulta directa, sin pasar
     * por los modelos de licencias, para no depender de sus relaciones.
     */
    private function licenciasActivasQueLoUsan(int $tipoId): int
    {
        return DB::table('licencia_detalle_usuarios as d')
            ->join('licencias as l', 'l.id', '=', 'd.licencia_id')
            ->where('d.tipo_usuario_id', $tipoId)
            ->where('d.cantidad', '>', 0)
            ->whereIn('l.estado', ['V', 'X', 'P'])
            ->count();
    }

    /**
     * Sin tipos activos, el formulario de licencias no tendría ningún
     * stepper y no se podría vender nada con usuarios.
     */
    private function esElUltimoActivo(TipoUsuario $tipo): bool
    {
        return $tipo->activo && TipoUsuario::where('activo', 1)->count() <= 1;
    }

    /**
     * Lo dispara el botón de activar/desactivar de la tabla. Abre el modal
     * de confirmación; el cambio real ocurre en cambiarEstado().
     */
    #[On('confirmar-estado-tipo-usuario')]
    public function confirmarEstado(int $id): void
    {
        if (! $this->autorizar('beta.tipos_usuario.desactivar')) {
            return;
        }

        $tipo = TipoUsuario::findOrFail($id);

        if ($this->esElUltimoActivo($tipo)) {
            Flux::toast(
                heading: 'No se puede desactivar',
                text: 'Debe quedar al menos un tipo de usuario activo; sin tipos activos no se pueden armar licencias.',
                variant: 'warning',
            );

            return;
        }

        $this->estado_id = $tipo->id;
        $this->estado_activar = ! $tipo->activo;
        $this->estado_tipo = "{$tipo->codigo} · {$tipo->nombre}";
        $this->estado_en_uso = $this->licenciasActivasQueLoUsan($tipo->id);

        $this->modal('confirmar-estado-tipo-usuario')->show();
    }

    public function cambiarEstado(): void
    {
        if (! $this->estado_id) {
            return;
        }

        // Se valida otra vez aquí: el permiso pudo cambiar con el modal
        // abierto, o alguien pudo llamar este método directamente.
        if (! $this->autorizar('beta.tipos_usuario.desactivar')) {
            $this->cerrarModalEstado();

            return;
        }

        $tipo = TipoUsuario::findOrFail($this->estado_id);
        $activar = $this->estado_activar;

        if (! $activar && $this->esElUltimoActivo($tipo)) {
            $this->cerrarModalEstado();

            Flux::toast(
                heading: 'No se puede desactivar',
                text: 'Debe quedar al menos un tipo de usuario activo.',
                variant: 'warning',
            );

            return;
        }

        $tipo->activo = $activar;
        $tipo->save();

        $this->cerrarModalEstado();
        $this->dispatch('tipo-usuario-guardado'); // refresca la tabla

        Flux::toast(
            heading: $activar ? 'Tipo reactivado' : 'Tipo desactivado',
            text: 'El tipo ' . $tipo->codigo . ($activar ? ' se reactivó' : ' se desactivó') . ' correctamente.',
            variant: 'success',
        );
    }

    private function cerrarModalEstado(): void
    {
        $this->modal('confirmar-estado-tipo-usuario')->close();
        $this->reset(['estado_id', 'estado_activar', 'estado_tipo', 'estado_en_uso']);
    }

    /**
     * true si el usuario tiene el permiso; si no, avisa con un toast y
     * devuelve false para que el método que llamó se detenga.
     */
    private function autorizar(string $permiso): bool
    {
        if (Gate::allows($permiso)) {
            return true;
        }

        Flux::toast(
            heading: 'Sin permiso',
            text: 'No tienes permiso para realizar esta acción.',
            variant: 'danger',
        );

        return false;
    }

    /** Todos los planes (también Personal y Otro), con el periodo en un badge. */
    private function opcionesPlanes(): array
    {
        return Plan::query()
            ->orderBy('nombre')
            ->orderByRaw("FIELD(lapso, 'M', 'A')")
            ->get()
            ->map(fn(Plan $plan) => $plan->opcionSelect())
            ->all();
    }

    public function render()
    {
        return view('livewire.tipos-usuario.tipos-usuario', [
            'opcionesPlanes' => $this->opcionesPlanes(),
        ]);
    }
}
