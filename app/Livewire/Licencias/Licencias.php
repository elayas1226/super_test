<?php

namespace App\Livewire\Licencias;

use App\Models\Empresa\Empresa;
use App\Models\Licencias\Licencias as ModelsLicencias;
use App\Models\Plan\Plan;
use App\Models\TipoUsuario\TipoUsuario;
use App\Models\TipoUsuario\TipoUsuarioPlan;
use App\Services\AccesoEmpresa;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class Licencias extends Component
{
    // I have not failed. I've just found 10,000 ways that won't work. - Thomas Edison

    /**
     * Null = se está creando una licencia nueva.
     * Con valor = se está editando la licencia con ese id.
     *
     * #[Locked]: sin esto, cualquiera podría cambiar este id desde el
     * navegador y hacer que "Guardar cambios" edite OTRA licencia.
     */
    #[Locked]
    public ?int $licencia_id = null;

    public ?int $empresa_id = null;

    public ?int $plan_id = null;

    /**
     * Editando: el plan con el que la licencia está guardada. Si se elige
     * otro, aparece el switch $recalcular_precios. #[Locked]: no se puede
     * cambiar desde el navegador.
     */
    #[Locked]
    public ?int $plan_original_id = null;

    /**
     * Solo cuando se cambia de plan al editar.
     *   true  (por defecto) los tipos pasan a los del plan nuevo, emparejados
     *         por código + nombre, con los precios del plan nuevo.
     *   false se mantienen el precio del plan anterior y los tipos con sus
     *         precios anteriores; al guardar queda anotado en observaciones.
     */
    public bool $recalcular_precios = true;

    public string $start_date = '';

    public string $end_date = '';

    public string $periodicidad = '';

    /**
     * Sin tipo a propósito: si el vendedor borra el campo numérico, el
     * navegador manda '' y una propiedad `float` estricta lanzaría error.
     * Siempre se lee con (float) y se valida como numérico.
     */
    public $descuento = 0;

    public string $observaciones = '';

    /**
     * Implementación (costo aparte por la puesta en marcha).
     *   $implementacion        switch: la licencia tiene implementación.
     *   $implementacion_monto  precio en USD (sin tipo por la misma razón que $descuento).
     *   $implementacion_unica  marcado: se cobra solo en el primer pago;
     *                          sin marcar: se cobra en cada pago (va sumada en el monto).
     */
    public bool $implementacion = false;

    public $implementacion_monto = '';

    public bool $implementacion_unica = true;

    public string $codigo_actual = '';

    /**
     * tipo_usuario_id => cantidad.
     *
     * SOLO cantidades. Los precios no viven aquí: todo lo que está en una
     * propiedad pública viaja al navegador y se puede leer en la pestaña
     * Network. Los precios se calculan en el servidor (tiposConPrecio()).
     *
     * @var array<int, int>
     */
    public array $cantidades = [];

    // ---- Modal de baja ----

    #[Locked]
    public ?int $baja_id = null;

    public string $baja_codigo = '';

    // ---- Modal de reactivación (Cancelada -> Vigente) ----

    #[Locked]
    public ?int $activar_id = null;

    public string $activar_codigo = '';

    // ---- Modal de historial de pagos (se abre desde la tabla o desde edición) ----

    #[Locked]
    public ?int $pagos_licencia_id = null;

    public string $pagos_codigo = '';

    /** @var array<int, array{fecha_registro:string, monto:float, tipo:string, estado:string, registrado_por:?string}> */
    public array $historialPagos = [];

    public function mount(): void
    {
        Gate::authorize('beta.licenses.index');

        $this->cargarCantidades();

        // Acceso rápido desde el Dashboard (?nuevo=1): abre el formulario vacío al entrar.
        if (request()->boolean('nuevo') && Gate::allows('beta.licenses.create')) {
            $this->nuevo();
            Flux::modal('nueva-licencia')->show();
        }
    }

    /**
     * Reglas de validación. Se llama tanto desde guardar() como desde el
     * hook de validación en vivo, para no duplicarlas en dos lugares.
     * Toda licencia nace Vigente (ya no hay "Estado inicial").
     */
    private function reglas(bool $editando): array
    {
        $reglas = [
            'empresa_id' => ['required', 'exists:empresas,id'],
            'plan_id' => ['required', 'exists:plans,id'],
            // Al crear, el inicio no puede ser anterior a hoy; al editar sí (la licencia ya existía).
            'start_date' => $editando
                ? ['required', 'date']
                : ['required', 'date', 'after_or_equal:today'],
            // Al crear, el vencimiento no puede ser menor que inicio + 1 mes / 1 año (ver getMinEndDateProperty).
            'end_date' => $editando
                ? ['required', 'date', 'after:start_date']
                : ['required', 'date', 'after_or_equal:' . $this->minEndDate],
            // Personalizada (P) quedó fuera del formulario: solo Mensual o Anual.
            'periodicidad' => ['required', 'in:M,A'],
            'descuento' => ['nullable', 'numeric', 'min:0'],
            'implementacion_monto' => [Rule::requiredIf($this->implementacion), 'nullable', 'numeric', 'min:0.01'],
        ];

        return $reglas;
    }

    /**
     * Validación en tiempo real: se dispara cada vez que el valor de un campo
     * con wire:model.live cambia (ver el blade).
     */
    public function updated(string $property): void
    {
        $this->validarCampo($property);
    }

    protected function messages(): array
    {
        $minimo = match ($this->periodicidad) {
            'M' => 'un mes',
            'A' => 'un año',
            default => 'un día',
        };

        return [
            'start_date.after_or_equal' => 'La fecha de inicio no puede ser anterior a hoy.',
            'end_date.after_or_equal' => "El vencimiento debe ser al menos {$minimo} después del inicio ({$this->fechaMinima()}).",
            'implementacion_monto.required' => 'Indica el precio de la implementación.',
            'implementacion_monto.numeric' => 'Escribe un monto válido.',
            'implementacion_monto.min' => 'El precio de la implementación debe ser mayor a 0.',
        ];
    }

    /** Fecha mínima de vencimiento en formato legible (d/m/Y), para los mensajes de error. */
    private function fechaMinima(): string
    {
        return Carbon::parse($this->minEndDate)->format('d/m/Y');
    }

    /** start_date como Carbon, o null si está vacío o no es una fecha válida. */
    private function fechaInicio(): ?Carbon
    {
        if ($this->start_date === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $this->start_date)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Mensual y Anual: el vencimiento se calcula solo a partir del inicio
     * (sin pasarse de fin de mes: 31/01 + 1 mes = 28/02). Personalizada: lo elige el
     * usuario, pero tiene que ser posterior al inicio.
     */
    private function recalcularVencimiento(): void
    {
        $inicio = $this->fechaInicio();

        if (! $inicio) {
            $this->end_date = '';
        } elseif ($this->periodicidad === 'M') {
            $this->end_date = $inicio->copy()->addMonthNoOverflow()->format('Y-m-d');
        } elseif ($this->periodicidad === 'A') {
            $this->end_date = $inicio->copy()->addYearNoOverflow()->format('Y-m-d');
        } elseif ($this->end_date !== '' && $this->end_date <= $inicio->format('Y-m-d')) {
            $this->end_date = '';
        }

        $this->resetValidation('end_date');
    }

    public function updatedStartDate(): void
    {
        $this->recalcularVencimiento();
    }

    /**
     * El periodo filtra los planes: si el plan elegido es de otro periodo,
     * se quita (y con él los tipos de usuario).
     */
    public function updatedPeriodicidad(): void
    {
        $this->recalcularVencimiento();

        if ($this->plan_id && Plan::whereKey($this->plan_id)->value('lapso') !== $this->periodicidad) {
            $this->plan_id = null;
            $this->resetValidation('plan_id');
            $this->alCambiarPlan();
        }
    }

    /**
     * Valida UN solo campo, sin esperar a "Guardar". La llaman updated()
     * (el valor cambió) y wire:blur (el usuario salió del campo, aunque no
     * haya cambiado nada: Livewire no manda valores sin cambios, pero una
     * acción sí se manda siempre). El nombre llega del navegador, por eso
     * solo se acepta si está en las reglas.
     */
    public function validarCampo(string $campo): void
    {
        $reglas = $this->reglas($this->licencia_id !== null);

        if (array_key_exists($campo, $reglas)) {
            $this->validateOnly($campo, $reglas);
        }
    }

    /**
     * Se dispara solo con "Estado inicial" (Vigente/En proceso), porque
     * decide si hace falta al menos un usuario. Actualiza el aviso de
     * "detalle" al instante, sin esperar a "Guardar".
     */
    public function updatedEstadoInicial(): void
    {
        $this->refrescarErrorDetalle();
    }

    /**
     * Al cambiar de plan puede cambiar el mínimo de usuarios que se exige:
     * se actualiza el aviso al instante.
     */
    public function updatedPlanId(): void
    {
        $this->alCambiarPlan();
    }

    /** El switch de recalcular cambia qué tipos y qué precios se muestran. */
    public function updatedRecalcularPrecios(): void
    {
        $this->armarCantidadesEdicion();
        $this->refrescarErrorDetalle();
    }

    /**
     * Al elegir otro plan: creando, se cargan sus tipos en 0. Editando,
     * depende del switch (ver armarCantidadesEdicion). Si se vuelve al plan
     * original, el switch desaparece y vuelve a quedar encendido.
     */
    private function alCambiarPlan(): void
    {
        if ($this->licencia_id) {
            if (! $this->cambioDePlan()) {
                $this->recalcular_precios = true;
            }

            $this->armarCantidadesEdicion();
        } else {
            $this->cargarCantidades();
        }

        $this->refrescarErrorDetalle();
    }

    /** Editando, ¿se eligió un plan distinto al guardado? */
    private function cambioDePlan(): bool
    {
        return $this->licencia_id !== null
            && $this->plan_original_id !== null
            && $this->plan_id !== null
            && (int) $this->plan_id !== (int) $this->plan_original_id;
    }

    /** Cambió de plan y se eligió mantener los precios anteriores. */
    private function mantenerPrecios(): bool
    {
        return $this->cambioDePlan() && ! $this->recalcular_precios;
    }

    /**
     * Tipos de usuario ACTIVOS de un plan, con su costo en ese plan
     * (costo_plan). Ordenados por código y nombre.
     *
     * @return Collection<int, TipoUsuario>
     */
    private function tiposDelPlan(?int $planId): Collection
    {
        if (! $planId) {
            return collect();
        }

        return TipoUsuario::query()
            ->join('tipo_usuario_has_plans as h', 'h.tipo_usuario_id', '=', 'tipos_usuario.id')
            ->where('h.plan_id', $planId)
            ->where('tipos_usuario.activo', 1)
            ->orderBy('tipos_usuario.codigo')
            ->orderBy('tipos_usuario.nombre')
            ->get(['tipos_usuario.*', 'h.costo as costo_plan']);
    }

    /**
     * Editando: arma $cantidades según el plan elegido y el switch.
     * La base es SIEMPRE lo que la licencia tiene guardado (no lo que se
     * haya tocado en pantalla), así ir y volver entre planes no acumula.
     *
     *   mismo plan            tipos del plan + los que la licencia ya tenía.
     *   otro plan, recalcular tipos del plan nuevo; los que coinciden por
     *                         código + nombre conservan su cantidad, el resto en 0.
     *   otro plan, mantener   los tipos que la licencia ya tenía, con su cantidad.
     */
    private function armarCantidadesEdicion(): void
    {
        $licencia = ModelsLicencias::with('detalleUsuarios.tipoUsuario')->find($this->licencia_id);

        if (! $licencia) {
            return;
        }

        if (! $this->cambioDePlan()) {
            $this->cargarCantidades($licencia);

            return;
        }

        if (! $this->recalcular_precios) {
            $this->cantidades = $licencia->detalleUsuarios
                ->mapWithKeys(fn($d) => [(int) $d->tipo_usuario_id => (int) $d->cantidad])
                ->all();

            return;
        }

        // Cantidad guardada por clave (código + nombre). Si hubiera dos tipos con
        // la misma clave en la licencia, se suman.
        $porClave = [];
        foreach ($licencia->detalleUsuarios as $d) {
            if ($d->tipoUsuario) {
                $porClave[$d->tipoUsuario->clave] = ($porClave[$d->tipoUsuario->clave] ?? 0) + (int) $d->cantidad;
            }
        }

        // Si en el plan nuevo hay dos tipos con la misma clave, la cantidad va al primero.
        $usadas = [];
        $this->cantidades = $this->tiposDelPlan($this->plan_id)
            ->mapWithKeys(function (TipoUsuario $t) use ($porClave, &$usadas) {
                $cantidad = isset($usadas[$t->clave]) ? 0 : (int) ($porClave[$t->clave] ?? 0);
                $usadas[$t->clave] = true;

                return [(int) $t->id => $cantidad];
            })
            ->all();
    }

    /**
     * Al recalcular con otro plan: los usuarios guardados que el plan nuevo
     * NO tiene (por código + nombre). Quedan en 0; se avisa cuáles.
     *
     * @return array<int, array{codigo:string, nombre:string, cantidad:int}>
     */
    private function tiposQueNoCoinciden(): array
    {
        if (! $this->cambioDePlan() || ! $this->recalcular_precios) {
            return [];
        }

        $licencia = ModelsLicencias::with('detalleUsuarios.tipoUsuario')->find($this->licencia_id);
        $clavesNuevas = $this->tiposDelPlan($this->plan_id)->map(fn(TipoUsuario $t) => $t->clave)->all();

        return ($licencia?->detalleUsuarios ?? collect())
            ->filter(fn($d) => $d->cantidad > 0 && ! in_array($d->tipoUsuario?->clave, $clavesNuevas, true))
            ->map(fn($d) => [
                'codigo' => (string) ($d->tipoUsuario?->codigo ?? '—'),
                'nombre' => (string) ($d->tipoUsuario?->nombre ?? 'Tipo eliminado'),
                'cantidad' => (int) $d->cantidad,
            ])
            ->values()
            ->all();
    }

    /**
     * Al apagar el switch de implementación se limpia el precio y su error;
     * al encenderlo, el check de "cobro una sola vez" arranca marcado.
     */
    public function updatedImplementacion(bool $valor): void
    {
        if (! $valor) {
            $this->implementacion_monto = '';
            $this->resetValidation('implementacion_monto');
        } else {
            $this->implementacion_unica = true;
        }
    }

    /**
     * Mínimo de usuarios que exige el plan elegido (plans.cantidad_min).
     * 0 = el plan no exige mínimo.
     */
    private function minimoUsuarios(): int
    {
        return $this->plan_id
            ? max((int) (Plan::whereKey($this->plan_id)->value('cantidad_min') ?? 0), 0)
            : 0;
    }

    /**
     * Cuántos usuarios hacen falta para que una licencia Vigente / Por vencer
     * sea válida: siempre al menos 1, o el mínimo del plan si es mayor.
     */
    private function minimoRequerido(): int
    {
        return max(1, $this->minimoUsuarios());
    }

    /**
     * Quita (o deja) el error de "falta al menos un usuario" apenas
     * cambia la cantidad o el estado — así el aviso desaparece en cuanto
     * se corrige, sin que el usuario tenga que volver a apretar Guardar.
     */
    private function refrescarErrorDetalle(): void
    {
        if (! $this->getErrorBag()->has('detalle')) {
            return;
        }

        $editando = $this->licencia_id !== null;
        $estadoRelevante = $editando
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : 'V'; // toda licencia nace Vigente

        $necesitaUsuarios = in_array($estadoRelevante, ['V', 'X'], true);
        $tieneUsuarios = array_sum($this->cantidades) >= $this->minimoRequerido();

        if (! $necesitaUsuarios || $tieneUsuarios) {
            $this->resetErrorBag('detalle');
        }
    }

    /**
     * Nada de esto reemplaza la validación de guardar() (que revisa TODO,
     * incluida la regla de "una sola licencia activa por empresa", antes
     * de tocar la base de datos) — esto solo decide si el botón se deja
     * presionar, para "impedir el avance" mientras falte algo básico.
     */
    public function getPuedeGuardarProperty(): bool
    {
        $editando = $this->licencia_id !== null;
        $estadoRelevante = $editando
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : 'V'; // toda licencia nace Vigente

        $basicosCompletos = $this->empresa_id
            && $this->plan_id
            && $this->periodicidad !== ''
            && $this->start_date !== ''
            && $this->end_date !== '';

        $usuariosOk = ! in_array($estadoRelevante, ['V', 'X'], true)
            || array_sum($this->cantidades) >= $this->minimoRequerido();

        // Con el switch de implementación encendido, el precio es obligatorio.
        $implementacionOk = ! $this->implementacion
            || ! $this->puedeEditarImplementacion()
            || (float) $this->implementacion_monto > 0;

        return $basicosCompletos && $usuariosOk && $implementacionOk && $this->getErrorBag()->isEmpty();
    }

    /**
     * Arma $cantidades con los tipos ACTIVOS del plan elegido (más los que ya
     * tenga la licencia, aunque hoy estén desactivados o sean de otro plan,
     * para no perderlos al guardar). Sin plan, no hay tipos.
     */
    private function cargarCantidades(?ModelsLicencias $licencia = null): void
    {
        $enLicencia = $licencia
            ? $licencia->detalleUsuarios->pluck('cantidad', 'tipo_usuario_id')
            : collect();

        $ids = $this->tiposDelPlan($this->plan_id)->pluck('id')
            ->merge($enLicencia->keys())
            ->unique();

        $this->cantidades = $ids
            ->mapWithKeys(fn($id) => [(int) $id => (int) ($enLicencia[$id] ?? 0)])
            ->all();
    }

    /**
     * Botón "+ Nueva licencia". Resetea todo por si el modal quedó con
     * datos de una edición anterior.
     */
    public function nuevo(): void
    {
        $this->reset(['licencia_id', 'codigo_actual', 'empresa_id', 'plan_id', 'plan_original_id', 'recalcular_precios', 'start_date', 'end_date', 'periodicidad', 'descuento', 'observaciones', 'implementacion', 'implementacion_monto', 'implementacion_unica']);
        $this->cargarCantidades();
        $this->resetErrorBag();
    }

    /**
     * Lo dispara LicenciasTabla cuando el usuario hace clic en "Editar".
     *
     * Este método se puede invocar desde el navegador aunque el botón
     * esté oculto, así que el permiso se valida aquí, en el servidor.
     */
    #[On('editar-licencia')]
    public function abrirEdicion(int $id): void
    {
        if (! $this->autorizar('beta.licenses.edit')) {
            return;
        }

        $licencia = ModelsLicencias::with('detalleUsuarios')->findOrFail($id);

        if (in_array($licencia->estado, ['N', 'C'], true)) {
            Flux::toast(
                heading: 'No se puede editar',
                text: "La licencia {$licencia->codigo_licencia} está Vencida o Cancelada.",
                variant: 'warning',
            );

            return;
        }

        $this->licencia_id = $licencia->id;
        $this->empresa_id = $licencia->empresa_id;
        $this->plan_id = $licencia->plan_id;
        $this->plan_original_id = $licencia->plan_id;
        $this->recalcular_precios = true;
        $this->start_date = $licencia->fecha_inicio->format('Y-m-d');
        $this->end_date = $licencia->fecha_vencimiento->format('Y-m-d');
        $this->periodicidad = $licencia->periodicidad;
        $this->codigo_actual = (string) $licencia->codigo_licencia;

        // Lo que el usuario no tiene permiso de ver NO se carga en
        // propiedades públicas (viajaría al navegador aunque no se pinte).
        $this->descuento = Gate::allows('beta.licenses.descuento.ver') ? (float) $licencia->descuento : 0;
        $this->observaciones = Gate::allows('beta.licenses.observaciones.ver') ? (string) $licencia->observaciones : '';

        // La implementación se ve con el permiso de precios (igual que plan y usuarios).
        if (Gate::allows('beta.licenses.precios.ver')) {
            $this->implementacion = (float) $licencia->implementacion > 0;
            $this->implementacion_monto = $this->implementacion ? (float) $licencia->implementacion : '';
            $this->implementacion_unica = (bool) $licencia->implementacion_unica;
        }

        $this->cargarCantidades($licencia);

        $this->resetErrorBag();
        $this->modal('nueva-licencia')->show();
    }

    /**
     * Abre el historial de pagos de una licencia. Sirve para las dos
     * entradas: el botón de la tabla (evento reenviado) y el link dentro
     * del propio formulario de edición (llamada directa).
     */
    #[On('ver-pagos-licencia')]
    public function verPagos(int $id): void
    {
        if (! $this->autorizar('beta.pagos.index')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        $this->pagos_licencia_id = $licencia->id;
        $this->pagos_codigo = (string) $licencia->codigo_licencia;

        // El más reciente arriba, por fecha de registro.
        $this->historialPagos = $licencia->pagos()
            ->with('registradoPor')
            ->orderByDesc('fecha_pendiente')
            ->get()
            ->map(fn($pago) => [
                'fecha_registro' => $pago->fecha_pendiente->format('d/m/Y H:i'),
                'monto' => (float) $pago->monto,
                // Sin fecha_vencimiento_anterior = primer pago (no extendió); con ella, renovación.
                'tipo' => $pago->tipo_texto,
                'estado' => (string) $pago->estado,
                'registrado_por' => $pago->registradoPor?->name,
            ])
            ->all();

        $this->modal('ver-pagos')->show();
    }

    public function incrementar(int $tipoId): void
    {
        if (array_key_exists($tipoId, $this->cantidades)) {
            $this->cantidades[$tipoId]++;
        }

        $this->refrescarErrorDetalle();
    }

    public function decrementar(int $tipoId): void
    {
        if (array_key_exists($tipoId, $this->cantidades) && $this->cantidades[$tipoId] > 0) {
            $this->cantidades[$tipoId]--;
        }

        $this->refrescarErrorDetalle();
    }

    /**
     * Fecha de vencimiento más temprana que se puede elegir.
     * Al crear: inicio + 1 mes (Mensual), + 1 año (Anual) o + 1 día (Personalizada).
     * Al editar solo se exige que sea posterior al inicio (hay licencias viejas con otros plazos).
     */
    public function getMinEndDateProperty(): string
    {
        $inicio = $this->fechaInicio() ?? today();

        if ($this->licencia_id === null) {
            if ($this->periodicidad === 'M') {
                return $inicio->copy()->addMonthNoOverflow()->format('Y-m-d');
            }

            if ($this->periodicidad === 'A') {
                return $inicio->copy()->addYearNoOverflow()->format('Y-m-d');
            }
        }

        return $inicio->copy()->addDay()->format('Y-m-d');
    }

    /**
     * Vista previa de cuál sería el próximo código (solo aplica cuando
     * se está creando; en edición se muestra el código ya existente).
     */
    public function getProximoCodigoProperty(): string
    {
        $siguienteId = (ModelsLicencias::max('id') ?? 0) + 1;

        return 'L' . str_pad((string) $siguienteId, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Tipos de usuario con su precio efectivo y la cantidad elegida (los de
     * $cantidades, que ya vienen filtrados por plan).
     *
     * Precio efectivo:
     *   - editando con el mismo plan (o manteniendo precios): el precio con el
     *     que se vendió cada tipo; un tipo agregado después, el costo del plan;
     *   - creando o recalculando con otro plan: el costo del tipo en el plan.
     *
     * fuera_plan = el tipo no pertenece al plan elegido (tipos antiguos sin
     * plan, o mantenidos de otro plan). Se muestra marcado.
     *
     * @return array<int, array{id:int, codigo:string, nombre:string, precio:float, cantidad:int, fuera_plan:bool}>
     */
    private function tiposConPrecio(): array
    {
        $ids = array_keys($this->cantidades);

        if ($ids === []) {
            return [];
        }

        $aplicados = $this->licencia_id
            ? (ModelsLicencias::find($this->licencia_id)?->detalleUsuarios()->pluck('precio_unitario_aplicado', 'tipo_usuario_id') ?? collect())
            : collect();

        $costos = $this->plan_id
            ? TipoUsuarioPlan::where('plan_id', $this->plan_id)->pluck('costo', 'tipo_usuario_id')
            : collect();

        $usarAplicado = $this->licencia_id !== null && (! $this->cambioDePlan() || $this->mantenerPrecios());

        return TipoUsuario::query()
            ->whereIn('id', $ids)
            ->orderBy('codigo')
            ->orderBy('nombre')
            ->get()
            ->map(fn(TipoUsuario $tipo) => [
                'id' => $tipo->id,
                'codigo' => $tipo->codigo,
                'nombre' => $tipo->nombre,
                'precio' => (float) (($usarAplicado ? $aplicados[$tipo->id] ?? null : null)
                    ?? $costos[$tipo->id]
                    ?? $aplicados[$tipo->id]
                    ?? 0),
                'cantidad' => (int) ($this->cantidades[$tipo->id] ?? 0),
                'fuera_plan' => ! isset($costos[$tipo->id]),
            ])
            ->all();
    }

    /**
     * Único lugar donde se calcula el monto. La vista solo lo muestra.
     *
     * @param  array<int, array{id:int, codigo:string, nombre:string, precio:float, cantidad:int}>  $tipos
     *   monto_periodo  lo que se cobra en cada período (se guarda en licencias.monto y
     *                  es lo que cobra cada renovación): plan + usuarios − descuento,
     *                  + implementación solo si NO es de cobro único.
     *   total          lo que se cobra en el PRIMER pago: monto_periodo + implementación
     *                  de cobro único (si la tiene).
     *
     * @return array{plan_nombre:?string, plan_monto:float, subtotal_usuarios:float, descuento:float, implementacion:float, implementacion_unica:bool, monto_periodo:float, total:float, cantidad_total:int, minimo_usuarios:int, faltan:int}
     */
    private function calcular(array $tipos): array
    {
        $plan = $this->plan_id ? Plan::find($this->plan_id) : null;
        $planMonto = $this->montoPlanEfectivo($plan);
        $subtotal = (float) collect($tipos)->sum(fn(array $t) => $t['cantidad'] * $t['precio']);
        $descuento = $this->descuentoEfectivo();
        $cantidadTotal = (int) collect($tipos)->sum('cantidad');
        $minimo = max((int) ($plan->cantidad_min ?? 0), 0);
        [$implementacion, $unica] = $this->implementacionEfectiva();

        $montoPeriodo = max($planMonto + $subtotal + ($unica ? 0 : $implementacion) - $descuento, 0);

        return [
            'plan_nombre' => $plan?->nombre,
            'plan_monto' => $planMonto,
            'subtotal_usuarios' => $subtotal,
            'descuento' => $descuento,
            'implementacion' => $implementacion,
            'implementacion_unica' => $unica,
            'monto_periodo' => $montoPeriodo,
            'total' => $montoPeriodo + ($unica ? $implementacion : 0),
            'cantidad_total' => $cantidadTotal,
            'minimo_usuarios' => $minimo,
            'faltan' => max($minimo - $cantidadTotal, 0),
        ];
    }

    /**
     * Precio del plan que cuenta para el monto:
     *   - editando con el mismo plan, o manteniendo precios: el pactado en la
     *     venta (licencias.monto_plan_aplicado), aunque el plan haya subido;
     *   - creando, o recalculando con otro plan: el precio actual del plan.
     */
    private function montoPlanEfectivo(?Plan $plan): float
    {
        if ($this->licencia_id !== null && (! $this->cambioDePlan() || $this->mantenerPrecios())) {
            return (float) (ModelsLicencias::whereKey($this->licencia_id)->value('monto_plan_aplicado') ?? 0);
        }

        return (float) ($plan->monto ?? 0);
    }

    /**
     * La implementación ya no se puede cambiar cuando la licencia tuvo su
     * primer pago (venta Vigente o activación): ya se cobró.
     */
    private function implementacionBloqueada(): bool
    {
        return $this->licencia_id !== null
            && ModelsLicencias::whereKey($this->licencia_id)->first()?->pagos()->exists();
    }

    /**
     * Quién puede tocar la implementación: quien ve precios, y mientras no
     * se haya cobrado.
     */
    private function puedeEditarImplementacion(): bool
    {
        return Gate::allows('beta.licenses.precios.ver') && ! $this->implementacionBloqueada();
    }

    /**
     * La implementación que realmente cuenta: [monto, es de cobro único].
     * Si no se puede editar, se usa la que la licencia ya tiene guardada
     * (al crear sin permiso: sin implementación).
     *
     * @return array{0: float, 1: bool}
     */
    private function implementacionEfectiva(): array
    {
        if ($this->puedeEditarImplementacion()) {
            return $this->implementacion
                ? [max((float) $this->implementacion_monto, 0), $this->implementacion_unica]
                : [0.0, true];
        }

        $licencia = $this->licencia_id ? ModelsLicencias::find($this->licencia_id) : null;

        return $licencia
            ? [(float) $licencia->implementacion, (bool) $licencia->implementacion_unica]
            : [0.0, true];
    }

    /**
     * Empresas a las que se les puede vender una licencia: las que están en
     * demo (trial_ends_at) o sin licencia (con_licencia = 0). Al editar se
     * incluye también la empresa de la licencia, aunque ya la tenga.
     *
     * Formato de <x-select-buscador>: value, label y badge opcional.
     *
     * @return array<int, array{value:int, label:string, badge:?string, color:?string}>
     */
    private function opcionesEmpresas(): array
    {
        $actual = $this->licencia_id
            ? ModelsLicencias::whereKey($this->licencia_id)->value('empresa_id')
            : null;

        return Empresa::query()
            ->where(fn($q) => $q->whereNotNull('trial_ends_at')
                ->orWhere('con_licencia', '0')
                ->orWhereNull('con_licencia')
                ->when($actual, fn($q) => $q->orWhere('id', $actual)))
            ->orderByRaw('trial_ends_at IS NULL') // demos primero
            ->orderBy('razon_social')
            ->get(['id', 'razon_social', 'con_licencia', 'trial_ends_at'])
            ->map(function (Empresa $empresa) {
                [$badge, $color] = match (true) {
                    $empresa->trial_ends_at !== null => ['Demo', 'blue'],
                    $empresa->con_licencia !== '1' => ['Sin licencia', 'amber'],
                    default => [null, null], // la empresa de la licencia que se edita
                };

                return [
                    'value' => $empresa->id,
                    'label' => (string) $empresa->razon_social,
                    'badge' => $badge,
                    'color' => $color,
                ];
            })
            ->all();
    }

    /** ¿Se le puede vender una licencia nueva a esta empresa? (demo o sin licencia) */
    private function empresaDisponible(int $empresaId): bool
    {
        return Empresa::whereKey($empresaId)
            ->where(fn($q) => $q->whereNotNull('trial_ends_at')
                ->orWhere('con_licencia', '0')
                ->orWhereNull('con_licencia'))
            ->exists();
    }

    /**
     * Aplicar un descuento exige poder verlo: si pudiera aplicar sin ver,
     * el campo llegaría vacío y al guardar borraría el descuento existente.
     */
    private function puedeAplicarDescuento(): bool
    {
        return Gate::allows('beta.licenses.descuento.aplicar') && Gate::allows('beta.licenses.descuento.ver');
    }

    /**
     * El descuento que realmente cuenta para el cálculo.
     * Sin permiso para aplicarlo, se ignora lo que llegue del formulario:
     * en edición se conserva el que la licencia ya tenía; en creación, 0.
     */
    private function descuentoEfectivo(): float
    {
        if ($this->puedeAplicarDescuento()) {
            return max((float) $this->descuento, 0);
        }

        return $this->licencia_id
            ? (float) (ModelsLicencias::whereKey($this->licencia_id)->value('descuento') ?? 0)
            : 0.0;
    }

    public function guardar(): void
    {
        $editando = $this->licencia_id !== null;

        if (! $this->autorizar($editando ? 'beta.licenses.edit' : 'beta.licenses.create')) {
            return;
        }

        $this->validate($this->reglas($editando));

        $licenciaActual = $editando ? ModelsLicencias::findOrFail($this->licencia_id) : null;

        if ($licenciaActual && in_array($licenciaActual->estado, ['N', 'C'], true)) {
            Flux::toast(
                heading: 'No se puede editar',
                text: 'Una licencia Vencida o Cancelada ya no se puede modificar.',
                variant: 'warning',
            );

            return;
        }

        // Estado "vivo" a validar: al crear, Vigente (toda licencia nace así);
        // al editar, el que la licencia ya tiene.
        $estadoRelevante = $licenciaActual?->estado ?? 'V';

        // El plan tiene que ser del periodo elegido (el select ya lo filtra).
        if (Plan::whereKey($this->plan_id)->value('lapso') !== $this->periodicidad) {
            $this->addError('plan_id', 'El plan elegido no es del periodo seleccionado.');

            return;
        }

        $tipos = $this->tiposConPrecio();
        $calculo = $this->calcular($tipos);

        if (in_array($estadoRelevante, ['V', 'X'], true) && $calculo['cantidad_total'] < $this->minimoRequerido()) {
            $minimo = $this->minimoUsuarios();

            $this->addError('detalle', $minimo > 1
                ? "Este plan necesita mínimo {$minimo} usuarios (ahora tienes {$calculo['cantidad_total']})."
                : 'Una licencia Vigente o Por vencer necesita al menos un usuario.');

            return;
        }

        // En edición manda la empresa de la licencia, no lo que diga el formulario.
        $empresaId = $licenciaActual?->empresa_id ?? $this->empresa_id;

        // Al crear, solo empresas en demo o sin licencia (lo mismo que lista el select).
        if (! $licenciaActual && ! $this->empresaDisponible((int) $empresaId)) {
            $this->addError('empresa_id', 'Esta empresa ya tiene licencia: elige una empresa en demo o sin licencia.');

            return;
        }

        $otraActiva = ModelsLicencias::where('empresa_id', $empresaId)
            ->whereIn('estado', ['V', 'X', 'P'])
            ->when($licenciaActual, fn($q) => $q->where('id', '!=', $licenciaActual->id))
            ->exists();

        if ($otraActiva) {
            $this->addError('empresa_id', 'Esta empresa ya tiene otra licencia activa.');

            return;
        }

        // Todo o nada: si falla el detalle, no queda una licencia huérfana.
        DB::transaction(function () use ($licenciaActual, $tipos, $calculo, $empresaId) {
            $datos = [
                'plan_id' => $this->plan_id,
                'fecha_inicio' => $this->start_date,
                'fecha_vencimiento' => $this->end_date,
                'periodicidad' => $this->periodicidad,
                // Precio del plan pactado: si después cambia el precio del plan, esta licencia no cambia.
                'monto_plan_aplicado' => $calculo['plan_monto'],
                'descuento' => $calculo['descuento'],
                'implementacion' => $calculo['implementacion'],
                'implementacion_unica' => $calculo['implementacion_unica'],
                // Monto de cada período (lo que cobran las renovaciones). El primer
                // pago suma además la implementación de cobro único (se registra en Pagos).
                'monto' => $calculo['monto_periodo'],
            ];

            // Sin permiso para ver observaciones, tampoco se escriben ni se pisan.
            if (Gate::allows('beta.licenses.observaciones.ver')) {
                $datos['observaciones'] = $this->observaciones;
            }

            // Cambio de plan manteniendo precios: queda anotado al final de las observaciones
            // (aunque quien edita no pueda verlas: se agrega a lo que ya estaba guardado).
            if ($licenciaActual && $this->mantenerPrecios()) {
                $base = Gate::allows('beta.licenses.observaciones.ver')
                    ? $this->observaciones
                    : (string) $licenciaActual->observaciones;
                $nota = $this->notaPreciosMantenidos($licenciaActual, $tipos, $calculo['plan_monto']);

                $datos['observaciones'] = trim($base) === '' ? $nota : rtrim($base) . "\n" . $nota;
            }

            if ($licenciaActual) {
                $licenciaActual->update($datos);
                $licencia = $licenciaActual;
            } else {
                $licencia = ModelsLicencias::create($datos + [
                    'empresa_id' => $empresaId,
                    'moneda' => 'USD',
                    'estado' => 'V', // toda licencia nace Vigente
                    'vendedor_id' => Auth::id(),
                ]);

                // El código real se asigna DESPUÉS del insert, con el id que
                // MySQL ya le dio a esta fila: nunca puede chocar con otro.
                $licencia->codigo_licencia = 'L' . str_pad((string) $licencia->id, 4, '0', STR_PAD_LEFT);
                $licencia->save();

                // La licencia nace SIN pagos: el primer pago se registra a mano en Pagos.
            }

            // Sincroniza el detalle (igual al crear que al editar): guarda o
            // actualiza los tipos con cantidad > 0 y borra los que quedaron en 0.
            $conservados = [];

            foreach ($tipos as $tipo) {
                if ($tipo['cantidad'] > 0) {
                    $fila = $licencia->detalleUsuarios()->updateOrCreate(
                        ['tipo_usuario_id' => $tipo['id']],
                        ['cantidad' => $tipo['cantidad'], 'precio_unitario_aplicado' => $tipo['precio']]
                    );
                    $conservados[] = $fila->id;
                }
            }

            $licencia->detalleUsuarios()->whereNotIn('id', $conservados)->delete();

            // Licencia Vigente: la empresa puede entrar al CMMS (y si estaba
            // inactiva por un vencimiento anterior, se reactiva; si era demo,
            // deja de serlo).
            if (in_array($licencia->estado, ['V', 'X'], true)) {
                AccesoEmpresa::otorgar($licencia);
            }
        });

        $this->modal('nueva-licencia')->close();
        $this->dispatch('licencia-creada');

        Flux::toast(
            heading: 'Listo',
            text: $licenciaActual ? 'La licencia se actualizó correctamente.' : 'La licencia se creó. Su primer pago se registra en Pagos.',
            variant: 'success',
        );

        $this->nuevo();
    }

    /**
     * "16/12/2026: se cambió del plan Starter (Mensual) a Profesional (Mensual)
     * manteniendo los precios anteriores: plan $30.00; GT-1 Administrador $10.00; ..."
     *
     * @param  array<int, array{codigo:string, nombre:string, precio:float, cantidad:int}>  $tipos
     */
    private function notaPreciosMantenidos(ModelsLicencias $licencia, array $tipos, float $planMonto): string
    {
        $anterior = Plan::find($this->plan_original_id);
        $nuevo = Plan::find($this->plan_id);
        $nombrePlan = fn(?Plan $p) => $p ? "{$p->nombre} (" . Plan::periodoTexto($p->lapso) . ')' : '—';

        $usuarios = collect($tipos)
            ->filter(fn(array $t) => $t['cantidad'] > 0)
            ->map(fn(array $t) => "{$t['codigo']} {$t['nombre']} $" . number_format($t['precio'], 2))
            ->implode('; ');

        return today()->format('d/m/Y')
            . ": se cambió del plan {$nombrePlan($anterior)} a {$nombrePlan($nuevo)} manteniendo los precios anteriores:"
            . ' plan $' . number_format($planMonto, 2)
            . ($usuarios !== '' ? "; {$usuarios}" : '')
            . '.';
    }

    // =====================================================================
    // REACTIVAR: Cancelada -> Vigente (se revierte una baja).
    // Ya no existe "En proceso" ni "Activar": toda licencia nace Vigente.
    // Le devuelve el acceso al CMMS a la empresa, así que es una acción
    // explícita y con su propio permiso. No registra pagos.
    // =====================================================================

    #[On('confirmar-activacion')]
    public function confirmarActivacion(int $id): void
    {
        if (! $this->autorizar('beta.licenses.activar')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        if ($mensaje = $this->motivoNoActivable($licencia)) {
            Flux::toast(heading: 'No se puede activar', text: $mensaje, variant: 'warning');

            return;
        }

        $this->activar_id = $licencia->id;
        $this->activar_codigo = (string) $licencia->codigo_licencia;

        $this->modal('confirmar-activacion')->show();
    }

    public function activar(): void
    {
        if (! $this->activar_id) {
            return;
        }

        if (! $this->autorizar('beta.licenses.activar')) {
            $this->cerrarActivacion();

            return;
        }

        $licencia = ModelsLicencias::findOrFail($this->activar_id);

        if ($mensaje = $this->motivoNoActivable($licencia)) {
            $this->cerrarActivacion();
            Flux::toast(heading: 'No se puede activar', text: $mensaje, variant: 'warning');

            return;
        }

        $codigo = $this->activar_codigo;

        DB::transaction(function () use ($licencia) {
            $licencia->update(['estado' => 'V']);
            AccesoEmpresa::otorgar($licencia);
        });

        $this->cerrarActivacion();
        $this->dispatch('licencia-creada');

        Flux::toast(
            heading: 'Licencia reactivada',
            text: "La licencia {$codigo} quedó Vigente y la empresa recuperó el acceso al CMMS.",
            variant: 'success',
        );
    }

    private function motivoNoActivable(ModelsLicencias $licencia): ?string
    {
        $codigo = $licencia->codigo_licencia;

        if ($licencia->estado !== 'C') {
            return "Solo se puede reactivar una licencia Cancelada.";
        }

        if ($licencia->fecha_vencimiento->lt(today())) {
            return "La licencia {$codigo} ya venció el {$licencia->fecha_vencimiento->format('d/m/Y')}. Crea una licencia nueva.";
        }

        $minimo = max(1, (int) ($licencia->plan?->cantidad_min ?? 0));
        $usuarios = (int) $licencia->detalleUsuarios()->sum('cantidad');

        if ($usuarios < $minimo) {
            return $minimo > 1
                ? "La licencia {$codigo} necesita mínimo {$minimo} usuarios por su plan y tiene {$usuarios}. Edítala y completa los que faltan."
                : "La licencia {$codigo} no tiene usuarios. Edítala y agrega al menos uno.";
        }

        $otraActiva = ModelsLicencias::where('empresa_id', $licencia->empresa_id)
            ->whereIn('estado', ['V', 'X', 'P'])
            ->where('id', '!=', $licencia->id)
            ->exists();

        if ($otraActiva) {
            return 'Esta empresa ya tiene otra licencia activa.';
        }

        return null;
    }

    private function cerrarActivacion(): void
    {
        $this->modal('confirmar-activacion')->close();
        $this->reset(['activar_id', 'activar_codigo']);
    }

    // =====================================================================
    // DAR DE BAJA (reversible con "Reactivar").
    // Pasa a Cancelada (C), que es un código distinto de Vencida (N), y la
    // empresa pierde el acceso al CMMS.
    // =====================================================================

    /**
     * Lo dispara LicenciasTabla al hacer clic en "Dar de baja".
     * Abre el modal de confirmación; el cambio real ocurre en darDeBaja().
     */
    #[On('confirmar-baja')]
    public function confirmarBaja(int $id): void
    {
        if (! $this->autorizar('beta.licenses.baja')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        if (! in_array($licencia->estado, ['V', 'X', 'P'], true)) {
            Flux::toast(
                heading: 'No se puede dar de baja',
                text: "La licencia {$licencia->codigo_licencia} ya está Vencida o Cancelada.",
                variant: 'warning',
            );

            return;
        }

        $this->baja_id = $licencia->id;
        $this->baja_codigo = (string) $licencia->codigo_licencia;

        $this->modal('confirmar-baja')->show();
    }

    public function darDeBaja(): void
    {
        if (! $this->baja_id) {
            return;
        }

        // Se vuelve a validar aquí: el permiso pudo cambiar mientras el modal
        // estaba abierto, o alguien pudo llamar este método directamente.
        if (! $this->autorizar('beta.licenses.baja')) {
            $this->cerrarBaja();

            return;
        }

        $licencia = ModelsLicencias::findOrFail($this->baja_id);

        if (! in_array($licencia->estado, ['V', 'X', 'P'], true)) {
            $this->cerrarBaja();

            return;
        }

        DB::transaction(function () use ($licencia) {
            $licencia->estado = 'C';
            $licencia->save();

            AccesoEmpresa::suspender($licencia->empresa);
        });

        $codigo = $this->baja_codigo;

        $this->cerrarBaja();
        $this->dispatch('licencia-creada'); // refresca la tabla

        Flux::toast(
            heading: 'Licencia dada de baja',
            text: "La licencia {$codigo} se dio de baja y la empresa quedó sin acceso al CMMS.",
            variant: 'success',
        );
    }

    private function cerrarBaja(): void
    {
        $this->modal('confirmar-baja')->close();
        $this->reset(['baja_id', 'baja_codigo']);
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

    public function render()
    {
        $tipos = $this->tiposConPrecio();

        $verPrecios = Gate::allows('beta.licenses.precios.ver');
        $verMonto = Gate::allows('beta.licenses.monto.ver');
        $verDescuento = Gate::allows('beta.licenses.descuento.ver');

        // ¿La licencia que se está armando exige usuarios (Vigente / Por vencer)?
        $estadoRelevante = $this->licencia_id
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : 'V'; // toda licencia nace Vigente

        return view('livewire.licencias.licencias', [
            'exigeUsuarios' => in_array($estadoRelevante, ['V', 'X'], true),
            'opcionesEmpresas' => $this->opcionesEmpresas(),
            // Sin periodo no hay planes; con periodo, solo los de ese periodo
            // (editando, también el plan guardado aunque ya no sea primario).
            'planes' => $this->periodicidad === ''
                ? collect()
                : Plan::query()
                    ->where('lapso', $this->periodicidad)
                    ->where(fn($q) => $q->where('tipo', '1')
                        ->when($this->plan_original_id, fn($q) => $q->orWhere('id', $this->plan_original_id)))
                    ->orderBy('monto')
                    ->get(),
            'tipos' => $tipos,
            'cambioDePlan' => $this->cambioDePlan(),
            'noCoinciden' => $this->tiposQueNoCoinciden(),
            'calculo' => $this->calcular($tipos),

            // Qué puede ver / hacer este usuario dentro del formulario
            'verPrecios' => $verPrecios,
            'verMonto' => $verMonto,
            'verDescuento' => $verDescuento,
            'aplicarDescuento' => $this->puedeAplicarDescuento(),
            'implementacionBloqueada' => $this->implementacionBloqueada(),
            'verObservaciones' => Gate::allows('beta.licenses.observaciones.ver'),
            'verResumen' => $verPrecios || $verMonto || $verDescuento,
        ]);
    }
}
