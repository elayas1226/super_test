<?php

namespace App\Livewire\Pagos;

use App\Models\Licencias\LicenciaPago;
use App\Models\Licencias\Licencias;
use App\Services\AccesoEmpresa;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Pagos de licencias (licencia_pagos).
 *
 *  Registrar
 *    - Las licencias nacen sin pagos: TODOS los pagos se registran aquí.
 *    - Primer pago de una licencia: cubre el periodo con el que se creó la
 *      licencia, NO extiende el vencimiento (fecha_vencimiento_anterior = NULL).
 *    - Del segundo pago en adelante: renovación, extiende un periodo.
 *    - Estado: lo decide el servidor con los switches del formulario.
 *        ninguno = Pendiente · Facturado = Facturado · los dos = Pagado.
 *      Las fechas que se llenan toman la fecha de registro.
 *
 *  Cambiar estado (popover del badge, permiso beta.pagos.estado)
 *    Pendiente -> Facturado -> Pagado. No se paga sin facturar. Las fechas se
 *    eligen a mano (solo el día; la hora es la del momento en que se guarda).
 *
 *  Editar
 *    Pendiente: fecha de registro, monto, implementación y descripción
 *               (la licencia no; el vencimiento no se mueve).
 *    Facturado: solo la fecha de facturación.
 *    Pagado:    nada.
 *
 *  Anular (no borra)
 *    Solo Pendiente y solo el último pago de su licencia. El pago queda en
 *    estado X (Anulado) con su código, para que la numeración no tenga
 *    huecos. Si era una renovación, la licencia vuelve al vencimiento anterior.
 *
 *  Código: P000001, P000002... lo genera el backend al registrar.
 */
class Pagos extends Component
{
    /** Null = registrando un pago nuevo. #[Locked]: que no se pueda cambiar desde el navegador. */
    #[Locked]
    public ?int $pago_id = null;

    /** Estado del pago que se edita (P o F): decide qué campos se muestran. */
    #[Locked]
    public ?string $editando_estado = null;

    /** Sin tipo: el select puede devolver '' mientras no se elige nada. */
    public $licencia_id = null;

    /**
     * Fecha de registro (solo el día: Y-m-d). Se guarda en fecha_pendiente; la
     * hora la pone el servidor (la del momento), igual que en facturado y pagado.
     */
    public string $fecha_registro = '';

    /**
     * Monto del PERÍODO, sin implementación. Lo que se guarda en
     * licencia_pagos.monto es el total: período + implementación.
     * Sin tipo a propósito: si el campo queda vacío llega '' y una propiedad float fallaría.
     */
    public $monto = '';

    /** Si este pago también cobra implementación. */
    public bool $implementacion = false;

    public $implementacion_monto = '';

    public string $descripcion = '';

    /** Solo al registrar: el pago ya nace facturado / pagado (con la fecha de registro). */
    public bool $facturado = false;

    public bool $pagado = false;

    /** Editando un pago Facturado: su fecha de facturación (solo el día: Y-m-d). */
    public string $fecha_facturado = '';

    /** Texto de solo lectura del pago que se edita. */
    public string $editando_detalle = '';

    /** Fecha de registro del pago que se edita (Facturado): mínimo para la facturación. */
    #[Locked]
    public string $editando_minimo = '';

    // ---- Modal de anular ----

    #[Locked]
    public ?int $eliminar_id = null;

    public string $eliminar_detalle = '';

    public string $eliminar_resultado = '';

    public function mount(): void
    {
        Gate::authorize('beta.pagos.index');

        // Acceso rápido desde el Dashboard (?nuevo=1): abre el formulario vacío al entrar.
        if (request()->boolean('nuevo') && Gate::allows('beta.pagos.create')) {
            $this->nuevo();
            Flux::modal('pago-form')->show();
        }
    }

    public function updated(string $property): void
    {
        $this->validarCampo($property);
    }

    public function validarCampo(string $campo): void
    {
        if (array_key_exists($campo, $this->rules())) {
            $this->validateOnly($campo);
        }
    }

    /**
     * Al elegir la licencia se propone el monto:
     *   - período = monto de la licencia (sin la implementación que va sumada en él);
     *   - implementación encendida si la licencia tiene y corresponde cobrarla:
     *     en el primer pago siempre; después, solo si es "de cada pago".
     *     Siempre se puede apagar.
     */
    public function updatedLicenciaId(): void
    {
        $this->resetErrorBag(['monto', 'implementacion_monto']);

        $licencia = $this->licencia();

        if (! $licencia) {
            return;
        }

        $impl = (float) $licencia->implementacion;
        $cadaPago = $impl > 0 && ! $licencia->implementacion_unica;
        $primer = ! $licencia->pagos()->exists();

        $this->implementacion = $impl > 0 && ($primer || $cadaPago);
        $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
        // licencias.monto ya incluye la implementación cuando es "de cada pago".
        $this->monto = $this->dinero(max((float) $licencia->monto - ($cadaPago ? $impl : 0), 0));
    }

    public function updatedImplementacion(bool $valor): void
    {
        if (! $valor) {
            $this->resetErrorBag('implementacion_monto');

            return;
        }

        // Al encender: se propone la implementación de la licencia, si tiene.
        if (trim((string) $this->implementacion_monto) === '' && ($licencia = $this->licencia())) {
            $impl = (float) $licencia->implementacion;
            $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
        }
    }

    /** No se puede estar pagado sin facturar: apagar Facturado apaga Pagado. */
    public function updatedFacturado(bool $valor): void
    {
        if (! $valor) {
            $this->pagado = false;
        }
    }

    public function updatedPagado(bool $valor): void
    {
        if ($valor && ! $this->facturado) {
            $this->pagado = false;
        }
    }

    protected function rules(): array
    {
        // Editando un Facturado: solo la fecha de facturación.
        if ($this->editando_estado === LicenciaPago::FACTURADO) {
            return [
                'fecha_facturado' => ['required', 'date', 'after_or_equal:' . $this->editando_minimo],
            ];
        }

        $reglas = [
            'fecha_registro' => ['required', 'date'],
            'monto' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'descripcion' => ['nullable', 'string', 'max:5000'],
        ];

        if ($this->implementacion) {
            $reglas['implementacion_monto'] = ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'];
        }

        if ($this->pago_id === null) {
            $reglas['licencia_id'] = ['required', 'integer'];
        }

        return $reglas;
    }

    protected function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'date' => 'Escribe una fecha válida.',
            'monto.numeric' => 'Escribe un monto válido, por ejemplo: 30 o 29.90',
            'monto.min' => 'El monto no puede ser negativo.',
            'monto.max' => 'Ese monto es demasiado alto.',
            'monto.decimal' => 'El monto admite como máximo 2 decimales.',
            'implementacion_monto.required' => 'Indica el monto de la implementación.',
            'implementacion_monto.numeric' => 'Escribe un monto válido, por ejemplo: 150 o 99.90',
            'implementacion_monto.min' => 'La implementación debe ser mayor a 0 (o apaga el switch).',
            'implementacion_monto.max' => 'Ese monto es demasiado alto.',
            'implementacion_monto.decimal' => 'La implementación admite como máximo 2 decimales.',
            'descripcion.max' => 'La descripción es demasiado larga.',
            'licencia_id.required' => 'Elige la licencia que se está pagando.',
            'fecha_facturado.after_or_equal' => 'La fecha de facturación no puede ser anterior a la fecha de registro.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'fecha_registro' => 'fecha de registro',
            'monto' => 'monto del período',
            'implementacion_monto' => 'implementación',
            'descripcion' => 'descripción',
            'licencia_id' => 'licencia',
            'fecha_facturado' => 'fecha de facturación',
        ];
    }

    public function getPuedeGuardarProperty(): bool
    {
        if ($this->editando_estado === LicenciaPago::FACTURADO) {
            return trim($this->fecha_facturado) !== '' && $this->getErrorBag()->isEmpty();
        }

        $completos = trim($this->fecha_registro) !== ''
            && trim((string) $this->monto) !== ''
            && (! $this->implementacion || trim((string) $this->implementacion_monto) !== '')
            && ($this->pago_id !== null || $this->licencia() !== null);

        return $completos && $this->getErrorBag()->isEmpty();
    }

    /** Botón "+ Registrar pago". */
    public function nuevo(): void
    {
        $this->reset([
            'pago_id', 'editando_estado', 'licencia_id', 'monto', 'implementacion', 'implementacion_monto',
            'descripcion', 'facturado', 'pagado', 'fecha_facturado', 'editando_detalle', 'editando_minimo',
        ]);
        $this->fecha_registro = today()->toDateString();
        $this->resetErrorBag();
    }

    #[On('editar-pago')]
    public function abrirEdicion(int $id): void
    {
        if (! $this->autorizar('beta.pagos.edit')) {
            return;
        }

        $pago = LicenciaPago::with('licencia.empresa')->findOrFail($id);

        if ($pago->estado === LicenciaPago::PAGADO) {
            Flux::toast(heading: 'No se puede editar', text: 'Un pago Pagado ya no se modifica.', variant: 'warning');

            return;
        }

        $this->nuevo();

        $this->pago_id = $pago->id;
        $this->editando_estado = $pago->estado;
        $this->licencia_id = $pago->licencia_id;
        $this->editando_detalle = $this->describir($pago);

        if ($pago->estado === LicenciaPago::FACTURADO) {
            $this->fecha_facturado = $pago->fecha_facturado?->toDateString() ?? '';
            $this->editando_minimo = $pago->fecha_pendiente->toDateString();
        } else {
            $impl = (float) $pago->implementacion;
            $this->fecha_registro = $pago->fecha_pendiente->toDateString();
            $this->implementacion = $impl > 0;
            $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
            $this->monto = $this->dinero(max((float) $pago->monto - $impl, 0));
            $this->descripcion = (string) $pago->descripcion;
        }

        $this->modal('pago-form')->show();
    }

    public function guardar(): void
    {
        $editando = $this->pago_id !== null;

        if (! $this->autorizar($editando ? 'beta.pagos.edit' : 'beta.pagos.create')) {
            return;
        }

        $this->monto = trim((string) $this->monto);
        $this->implementacion_monto = trim((string) $this->implementacion_monto);
        $this->descripcion = trim($this->descripcion);

        $this->validate();

        $editando ? $this->actualizar() : $this->registrar();
    }

    private function registrar(): void
    {
        $licencia = $this->licencia();

        if (! $licencia || ($mensaje = $licencia->motivoNoRenovable())) {
            Flux::toast(heading: 'No se puede registrar', text: $mensaje ?? 'La licencia ya no existe.', variant: 'warning');

            return;
        }

        // Pagado exige facturado (también por si llega manipulado desde el navegador).
        if ($this->pagado && ! $this->facturado) {
            $this->addError('pagado', 'Un pago no puede estar pagado sin estar facturado.');

            return;
        }

        $primer = ! $licencia->pagos()->exists();
        $fecha = $this->conHoraDeAhora($this->fecha_registro);
        $usuario = Auth::id();

        if ($primer) {
            // Cubre el periodo con el que se creó la licencia: no extiende.
            $anterior = null;
            $fin = $licencia->fecha_vencimiento->copy();
        } else {
            [$anterior, $fin] = $licencia->periodoRenovacion();

            if (! $fin) {
                Flux::toast(heading: 'No se puede registrar', text: 'La licencia no tiene un periodo mensual o anual.', variant: 'warning');

                return;
            }
        }

        $estado = match (true) {
            $this->pagado => LicenciaPago::PAGADO,
            $this->facturado => LicenciaPago::FACTURADO,
            default => LicenciaPago::PENDIENTE,
        };

        $codigo = DB::transaction(function () use ($licencia, $primer, $anterior, $fin, $fecha, $usuario, $estado) {
            // Dentro de la transacción: el código se calcula con bloqueo.
            $codigo = LicenciaPago::siguienteCodigo();

            $licencia->pagos()->create([
                'codigo' => $codigo,
                'estado' => $estado,
                'fecha_pendiente' => $fecha,
                'fecha_facturado' => $this->facturado ? $fecha : null,
                'fecha_pagado' => $this->pagado ? $fecha : null,
                'monto' => $this->total(),
                'implementacion' => $this->implementacionCobrada(),
                'descripcion' => $this->descripcion !== '' ? $this->descripcion : null,
                'fecha_vencimiento_anterior' => $anterior?->toDateString(),
                'fecha_vencimiento_nueva' => $fin->toDateString(),
                'registrado_por' => $usuario,
                'facturado_por' => $this->facturado ? $usuario : null,
                'pagado_por' => $this->pagado ? $usuario : null,
            ]);

            if (! $primer) {
                $licencia->update([
                    'fecha_inicio' => $anterior->toDateString(),
                    'fecha_vencimiento' => $fin->toDateString(),
                    'estado' => 'V',
                ]);
            }

            AccesoEmpresa::otorgar($licencia->refresh());

            return $codigo;
        });

        $estadoTexto = LicenciaPago::estadoTexto($estado);

        $this->terminar($primer
            ? "Pago {$codigo} (primer pago de {$licencia->codigo_licencia}) registrado como {$estadoTexto}. Vence el {$fin->format('d/m/Y')}."
            : "Pago {$codigo} registrado como {$estadoTexto}. La licencia {$licencia->codigo_licencia} ahora vence el {$fin->format('d/m/Y')}.");
    }

    private function actualizar(): void
    {
        $pago = LicenciaPago::findOrFail($this->pago_id);

        // El estado pudo cambiar con el modal abierto: se vuelve a revisar.
        if ($pago->estado !== $this->editando_estado || $pago->estado === LicenciaPago::PAGADO) {
            $this->modal('pago-form')->close();
            Flux::toast(heading: 'No se puede editar', text: 'El estado del pago cambió. Vuelve a abrirlo.', variant: 'warning');
            $this->dispatch('pago-guardado');

            return;
        }

        if ($pago->estado === LicenciaPago::FACTURADO) {
            // Mismo día: se conserva la fecha/hora que tenía. Otro día: la hora de ahora,
            // sin quedar antes de la fecha de registro.
            $nueva = $pago->fecha_facturado?->toDateString() === $this->fecha_facturado
                ? $pago->fecha_facturado
                : $this->fechaDelDia($this->fecha_facturado, $pago->fecha_pendiente);

            if (! $nueva) {
                $this->addError('fecha_facturado', 'La fecha de facturación no puede ser anterior a la fecha de registro.');

                return;
            }

            $pago->update(['fecha_facturado' => $nueva]);

            $this->terminar('La fecha de facturación se corrigió correctamente.');

            return;
        }

        // Pendiente: todo menos la licencia. El vencimiento no se mueve.
        $pago->update([
            // Mismo día: se conserva la hora que tenía. Otro día: la hora de ahora.
            'fecha_pendiente' => $pago->fecha_pendiente->toDateString() === $this->fecha_registro
                ? $pago->fecha_pendiente
                : $this->conHoraDeAhora($this->fecha_registro),
            'monto' => $this->total(),
            'implementacion' => $this->implementacionCobrada(),
            'descripcion' => $this->descripcion !== '' ? $this->descripcion : null,
        ]);

        $this->terminar('El pago se actualizó correctamente.');
    }

    private function terminar(string $mensaje): void
    {
        $this->modal('pago-form')->close();
        $this->dispatch('pago-guardado'); // refresca la tabla

        Flux::toast(heading: 'Listo', text: $mensaje, variant: 'success');

        $this->nuevo();
    }

    // =====================================================================
    // CAMBIAR ESTADO: lo manda el popover del badge (x-pago-estado).
    // Las fechas llegan como día (Y-m-d); la hora es la del momento.
    // =====================================================================

    #[On('cambiar-estado-pago')]
    public function cambiarEstado(int $id, bool $facturado = false, ?string $fechaFacturado = null, bool $pagado = false, ?string $fechaPagado = null): void
    {
        if (! $this->autorizar('beta.pagos.estado')) {
            return;
        }

        $pago = LicenciaPago::find($id);

        if (! $pago || $pago->estado === LicenciaPago::PAGADO) {
            Flux::toast(heading: 'Sin cambios', text: 'Ese pago ya está pagado.', variant: 'warning');
            $this->dispatch('pago-guardado');

            return;
        }

        $yaFacturado = $pago->estado === LicenciaPago::FACTURADO;
        $marcaFacturado = ! $yaFacturado && $facturado;
        $marcaPagado = $pagado;

        if (! $marcaFacturado && ! $marcaPagado) {
            Flux::toast(heading: 'Sin cambios', text: 'Activa Facturado o Pagado para cambiar el estado.', variant: 'warning');

            return;
        }

        if ($marcaPagado && ! $yaFacturado && ! $marcaFacturado) {
            Flux::toast(heading: 'No se puede', text: 'Un pago no puede pasar a Pagado sin estar Facturado.', variant: 'warning');

            return;
        }

        // Facturado: el día elegido, no antes del registro.
        $fFacturado = $pago->fecha_facturado;

        if ($marcaFacturado) {
            $fFacturado = $this->fechaDelDia($fechaFacturado, $pago->fecha_pendiente);

            if (! $fFacturado) {
                Flux::toast(heading: 'Fecha inválida', text: 'La fecha de facturación no puede ser anterior a la de registro (' . $pago->fecha_pendiente->format('d/m/Y') . ').', variant: 'warning');

                return;
            }
        }

        // Pagado: el día elegido, no antes de la facturación.
        $fPagado = null;

        if ($marcaPagado) {
            $fPagado = $this->fechaDelDia($fechaPagado, $fFacturado);

            if (! $fPagado) {
                Flux::toast(heading: 'Fecha inválida', text: 'La fecha de pago no puede ser anterior a la de facturación (' . $fFacturado->format('d/m/Y') . ').', variant: 'warning');

                return;
            }
        }

        $usuario = Auth::id();
        $datos = ['estado' => $marcaPagado ? LicenciaPago::PAGADO : LicenciaPago::FACTURADO];

        if ($marcaFacturado) {
            $datos += ['fecha_facturado' => $fFacturado, 'facturado_por' => $usuario];
        }

        if ($marcaPagado) {
            $datos += ['fecha_pagado' => $fPagado, 'pagado_por' => $usuario];
        }

        $pago->update($datos);

        $this->dispatch('pago-guardado');

        Flux::toast(
            heading: 'Estado actualizado',
            text: 'El pago quedó como ' . LicenciaPago::estadoTexto($datos['estado']) . '.',
            variant: 'success',
        );
    }

    /** El día elegido (Y-m-d) con la hora de este momento. */
    private function conHoraDeAhora(string $dia): CarbonInterface
    {
        return Carbon::parse($dia . ' ' . now()->format('H:i:s'));
    }

    /**
     * El día elegido con la hora de este momento. Si ese mismo día la hora
     * quedara antes del mínimo, se usa la hora del mínimo. Null si el día
     * es inválido o anterior al día del mínimo.
     */
    private function fechaDelDia(?string $dia, CarbonInterface $minimo): ?CarbonInterface
    {
        if (! $dia || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) {
            return null;
        }

        try {
            $fecha = Carbon::parse($dia . ' ' . now()->format('H:i:s'));
        } catch (\Throwable) {
            return null;
        }

        if ($fecha->toDateString() < $minimo->toDateString()) {
            return null;
        }

        return $fecha->lt($minimo) ? Carbon::parse($minimo->format('Y-m-d H:i:s')) : $fecha;
    }

    // =====================================================================
    // ANULAR: solo Pendiente y solo el último pago de cada licencia.
    // =====================================================================

    #[On('confirmar-eliminar-pago')]
    public function confirmarEliminar(int $id): void
    {
        if (! $this->autorizar('beta.pagos.eliminar')) {
            return;
        }

        $pago = LicenciaPago::with('licencia.empresa')->findOrFail($id);

        if ($mensaje = $this->motivoNoAnulable($pago)) {
            Flux::toast(heading: 'No se puede anular', text: $mensaje, variant: 'warning');

            return;
        }

        $this->eliminar_id = $pago->id;
        $this->eliminar_detalle = $this->describir($pago);
        $this->eliminar_resultado = $pago->es_primer_pago
            ? 'Era el primer pago: el vencimiento de la licencia no cambia. El pago queda como Anulado (conserva su código).'
            : 'La licencia volverá a vencer el ' . $pago->fecha_vencimiento_anterior->format('d/m/Y') . '. El pago queda como Anulado (conserva su código).';

        $this->modal('confirmar-eliminar-pago')->show();
    }

    public function eliminar(): void
    {
        if (! $this->eliminar_id) {
            return;
        }

        // Se vuelve a validar: el permiso o el estado pudieron cambiar con el modal abierto.
        if (! $this->autorizar('beta.pagos.eliminar')) {
            $this->cerrarEliminar();

            return;
        }

        $pago = LicenciaPago::with('licencia')->findOrFail($this->eliminar_id);

        if ($mensaje = $this->motivoNoAnulable($pago)) {
            $this->cerrarEliminar();
            Flux::toast(heading: 'No se puede anular', text: $mensaje, variant: 'warning');

            return;
        }

        $licencia = $pago->licencia;

        DB::transaction(function () use ($pago, $licencia) {
            // Solo una renovación movió el vencimiento: se devuelve.
            if (! $pago->es_primer_pago) {
                // pagos() ya excluye los anulados.
                $anterior = $licencia->pagos()->where('id', '<', $pago->id)->orderByDesc('id')->first();

                $licencia->update([
                    'fecha_inicio' => $this->inicioPrevio($licencia, $pago, $anterior)->toDateString(),
                    'fecha_vencimiento' => $pago->fecha_vencimiento_anterior->toDateString(),
                ]);
            }

            // No se borra: queda Anulado, con su código (la numeración no tiene huecos).
            $pago->update([
                'estado' => LicenciaPago::ANULADO,
                'fecha_anulado' => now(),
                'anulado_por' => Auth::id(),
            ]);
        });

        $this->cerrarEliminar();
        $this->dispatch('pago-guardado');

        Flux::toast(
            heading: 'Pago anulado',
            text: $pago->es_primer_pago
                ? "Se anuló el pago {$pago->codigo} (primer pago de {$licencia->codigo_licencia})."
                : "Se anuló el pago {$pago->codigo}. La licencia {$licencia->codigo_licencia} vuelve a vencer el {$pago->fecha_vencimiento_anterior->format('d/m/Y')}.",
            variant: 'success',
        );
    }

    private function motivoNoAnulable(LicenciaPago $pago): ?string
    {
        if ($pago->estado !== LicenciaPago::PENDIENTE) {
            return 'Solo se puede anular un pago Pendiente.';
        }

        $ultimo = LicenciaPago::where('licencia_id', $pago->licencia_id)->max('id');

        if ((int) $ultimo !== $pago->id) {
            return 'Solo se puede anular el último pago de la licencia. Anula primero los posteriores.';
        }

        return null;
    }

    /**
     * Inicio del período al que vuelve la licencia. Si el pago anterior fue
     * una renovación, su fecha_vencimiento_anterior es ese inicio. Si fue el
     * primer pago, el inicio se calcula restando un período al vencimiento.
     */
    private function inicioPrevio(Licencias $licencia, LicenciaPago $pago, ?LicenciaPago $anterior): CarbonInterface
    {
        if ($anterior?->fecha_vencimiento_anterior) {
            return $anterior->fecha_vencimiento_anterior->copy();
        }

        $fin = $pago->fecha_vencimiento_anterior->copy();

        return match ($licencia->periodicidad) {
            'M' => $fin->subMonthNoOverflow(),
            'A' => $fin->subYearNoOverflow(),
            default => $licencia->fecha_inicio->copy(),
        };
    }

    private function cerrarEliminar(): void
    {
        $this->modal('confirmar-eliminar-pago')->close();
        $this->reset(['eliminar_id', 'eliminar_detalle', 'eliminar_resultado']);
    }

    // ---- Ayudas ----

    private function implementacionCobrada(): float
    {
        return $this->implementacion && is_numeric($this->implementacion_monto)
            ? round((float) $this->implementacion_monto, 2)
            : 0.0;
    }

    /** Total del pago = período + implementación (si se cobra). */
    private function total(): float
    {
        $periodo = is_numeric($this->monto) ? (float) $this->monto : 0.0;

        return round($periodo + $this->implementacionCobrada(), 2);
    }

    private function dinero(float $valor): string
    {
        return number_format($valor, 2, '.', '');
    }

    private function licencia(): ?Licencias
    {
        return filled($this->licencia_id) ? Licencias::with('empresa')->find((int) $this->licencia_id) : null;
    }

    private function describir(LicenciaPago $pago): string
    {
        $empresa = $pago->licencia?->empresa?->nombre_comercial ?? '—';

        return "{$pago->codigo} · {$pago->tipo_texto} · {$pago->licencia?->codigo_licencia} · {$empresa} · registrado el {$pago->fecha_pendiente->format('d/m/Y H:i')}";
    }

    /**
     * Licencias que se pueden pagar ahora: vigentes o por vencer, sin vencer.
     * Si todavía no tienen pagos, llevan el badge "Primer pago".
     */
    private function opcionesLicencias(): array
    {
        return Licencias::with('empresa')
            ->withCount('pagos')
            ->whereIn('estado', ['V', 'X'])
            ->whereDate('fecha_vencimiento', '>=', today())
            ->orderBy('fecha_vencimiento')
            ->get()
            ->map(function (Licencias $l) {
                $vence = 'Vence ' . $l->fecha_vencimiento->format('d/m/Y');
                $etiqueta = ($l->codigo_licencia ?? "#{$l->id}") . ' — ' . ($l->empresa?->nombre_comercial ?? '—');

                return $l->pagos_count === 0
                    ? ['value' => $l->id, 'label' => $etiqueta, 'badge' => 'Primer pago', 'color' => 'sky', 'detalle' => $vence]
                    : ['value' => $l->id, 'label' => $etiqueta, 'badge' => $vence, 'color' => $l->estado === 'X' ? 'amber' : 'green'];
            })
            ->all();
    }

    private function autorizar(string $permiso): bool
    {
        if (Gate::allows($permiso)) {
            return true;
        }

        Flux::toast(heading: 'Sin permiso', text: 'No tienes permiso para realizar esta acción.', variant: 'danger');

        return false;
    }

    public function render()
    {
        $licencia = $this->pago_id === null ? $this->licencia() : null;
        $primer = $licencia ? ! $licencia->pagos()->exists() : false;
        $nuevoFin = null;

        if ($licencia && ! $primer) {
            $nuevoFin = $licencia->periodoRenovacion()[1];
        }

        $estadoResultante = match (true) {
            $this->pagado && $this->facturado => LicenciaPago::PAGADO,
            $this->facturado => LicenciaPago::FACTURADO,
            default => LicenciaPago::PENDIENTE,
        };

        return view('livewire.pagos.pagos', [
            'opcionesLicencias' => $this->pago_id === null ? $this->opcionesLicencias() : [],
            'licenciaElegida' => $licencia,
            'esPrimerPago' => $primer,
            'nuevoVencimiento' => $nuevoFin,
            'totalPago' => $this->total(),
            'estadoResultante' => $estadoResultante,
        ]);
    }
}
