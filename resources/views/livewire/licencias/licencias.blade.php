<div>
    {{-- I have not failed. I've just found 10,000 ways that won't work. - Thomas Edison --}}

    <x-pagina-titulo icono="clipboard-document-list" titulo="Licencias">
        @can('beta.licenses.create')
            <flux:modal.trigger name="nueva-licencia">
                <flux:button icon="plus" variant="primary" wire:click="nuevo">Nueva licencia</flux:button>
            </flux:modal.trigger>
        @endcan
    </x-pagina-titulo>

    <flux:modal name="nueva-licencia" class="max-w-[50vw]! lg:max-w-[960px]! w-full!">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    <div class="flex">
                        <flux:icon.plus />
                        {{ $licencia_id ? 'Editar licencia' : 'Nueva licencia' }}
                    </div>
                </flux:heading>
            </div>

            {{-- Solo aparece editando una licencia ya existente --}}
            @can('beta.pagos.index')
                @if ($licencia_id)
                    <flux:button size="sm" variant="ghost" icon="banknotes" wire:click="verPagos({{ $licencia_id }})">
                        Ver historial de pagos
                    </flux:button>
                @endif
            @endcan

            <flux:separator />

            {{-- Si el usuario no puede ver nada del resumen, el formulario ocupa todo el ancho --}}
            <div class="grid grid-cols-1 {{ $verResumen ? 'lg:grid-cols-[1fr_320px]' : '' }} gap-6 items-start">
                {{-- Columna izquierda: el formulario (min-w-0: su contenido nunca la ensancha) --}}
                <div class="space-y-6 min-w-0">

                    {{-- Código de licencia: se genera solo, no es un input --}}
                    <div>
                        <flux:label>Código de Licencia</flux:label>
                        <div
                            class="mt-1 w-full border border-zinc-300 dark:border-zinc-700 rounded-lg py-3 text-center bg-zinc-50 dark:bg-zinc-800/50">
                            <span
                                class="text-2xl font-bold tracking-wide text-blue-600 dark:text-blue-400 tabular-nums">
                                {{ $licencia_id ? $codigo_actual : $this->proximoCodigo }}
                            </span>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        {{-- Solo empresas en demo o sin licencia (Licencias::opcionesEmpresas) --}}
                        <x-select-buscador wire:model.live="empresa_id" label="Empresa"
                            placeholder="Selecciona una empresa..." buscar-placeholder="Buscar empresa..."
                            vacio="No hay empresas en demo ni sin licencia" :opciones="$opcionesEmpresas"
                            :disabled="(bool) $licencia_id" />

                        <x-select-buscador wire:model.live="periodicidad" label="Periodo"
                            placeholder="Selecciona un periodo..." :buscar="false"
                            :opciones="[['value' => 'M', 'label' => 'Mensual'], ['value' => 'A', 'label' => 'Anual']]" />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        {{-- El mínimo de "hoy" solo aplica al crear; al editar la fecha de inicio ya puede ser pasada --}}
                        <flux:input label="Fecha de inicio" type="date" wire:model.live="start_date"
                            wire:blur="validarCampo('start_date')"
                            :min="$licencia_id ? null : now()->format('Y-m-d')" />
                        <flux:input label="Fecha de vencimiento" type="date" wire:model.live="end_date"
                            wire:blur="validarCampo('end_date')" :min="$this->minEndDate"
                            :disabled="$periodicidad === '' || $start_date === ''" />
                    </div>

                    {{-- Plan: control segmentado. Solo aparecen los planes del periodo elegido --}}
                    <flux:field>
                        <flux:label>Plan
                            @if ($periodicidad !== '')
                                <x-badge-periodo :lapso="$periodicidad" class="ms-2" />
                            @endif
                        </flux:label>

                        @if ($periodicidad === '')
                            <flux:text class="text-sm">Elige primero el periodo para ver los planes.</flux:text>
                        @elseif ($planes->isEmpty())
                            <flux:text class="text-sm">No hay planes primarios con este periodo.</flux:text>
                        @else
                        {{-- Tarjetas de 4 por fila: con más planes bajan a la fila siguiente, así el
                             formulario nunca se ensancha. El radio queda oculto (sr-only) y es el que
                             lleva wire:model; la tarjeta elegida se marca desde el servidor. --}}
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2" role="radiogroup">
                            @foreach ($planes as $plan)
                                @php
                                    $elegido = (int) $plan_id === (int) $plan->id;
                                @endphp
                                <label wire:key="plan-{{ $plan->id }}" title="{{ $plan->nombre }}"
                                    @class([
                                        'flex min-h-[74px] min-w-0 cursor-pointer flex-col items-center justify-center gap-0.5 rounded-xl px-2 py-2.5 text-center transition',
                                        'border-2 border-zinc-900 bg-zinc-100 dark:border-zinc-100 dark:bg-zinc-700/60' => $elegido,
                                        'border border-zinc-200 bg-white hover:border-zinc-400 dark:border-zinc-700 dark:bg-zinc-800 dark:hover:border-zinc-500' => ! $elegido,
                                    ])>
                                    <input type="radio" class="sr-only" wire:model.live="plan_id" value="{{ $plan->id }}" />
                                    <span class="flex w-full min-w-0 items-center justify-center gap-1">
                                        <span class="truncate text-sm font-semibold">{{ $plan->nombre }}</span>
                                        @if ($elegido)
                                            <flux:icon.check class="size-4 shrink-0 text-green-600 dark:text-green-400" />
                                        @endif
                                    </span>
                                    @if ((int) $plan->cantidad_min > 1)
                                        <span class="text-xs text-amber-600 dark:text-amber-400">
                                            mín. {{ $plan->cantidad_min }} usuarios</span>
                                    @endif
                                    @if ($verPrecios)
                                        <span class="text-xs text-zinc-500">${{ number_format($plan->monto, 2) }} base</span>
                                    @endif
                                </label>
                            @endforeach
                        </div>
                        @endif

                        <flux:error name="plan_id" />
                    </flux:field>

                    {{-- Editando y con otro plan elegido: ¿recalcular o mantener los precios? --}}
                    @if ($cambioDePlan)
                        <div class="space-y-3 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <flux:switch wire:model.live="recalcular_precios" label="Recalcular precios con el plan nuevo"
                                description="Encendido: tipos y precios del plan nuevo (los que coinciden conservan su cantidad). Apagado: se mantienen el precio del plan y de los usuarios anteriores, y queda anotado en observaciones." />

                            @if (! $recalcular_precios)
                                <div
                                    class="rounded-lg bg-blue-50 dark:bg-blue-950/30 p-3 text-sm text-blue-900 dark:text-blue-200">
                                    Se mantienen los <strong>precios anteriores</strong>. Al guardar se agregará una nota al
                                    final de las observaciones con el precio del plan y de cada tipo de usuario.
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- Usuarios por tipo: stepper. El precio solo se muestra con permiso --}}
                    <flux:field>
                        <flux:label>Cantidad de Usuarios</flux:label>

                        @if (! $plan_id)
                            <flux:text class="text-sm">Elige un plan para ver sus tipos de usuario.</flux:text>
                        @elseif (count($tipos) === 0)
                            <flux:text class="text-sm">Este plan no tiene tipos de usuario activos. Créalos en
                                <strong>Tipos de usuario</strong>.</flux:text>
                        @endif

                        {{-- Tipos que el plan nuevo no tiene: quedan en 0 --}}
                        @if (count($noCoinciden) > 0)
                            <div
                                class="mb-3 rounded-lg bg-amber-50 dark:bg-amber-950/30 p-4 text-sm text-amber-900 dark:text-amber-200">
                                <strong>El plan nuevo no incluye
                                    {{ collect($noCoinciden)->sum('cantidad') }} usuario(s):</strong>
                                {{ collect($noCoinciden)->map(fn($t) => $t['cantidad'] . ' × ' . $t['codigo'] . ' ' . $t['nombre'])->implode(', ') }}.
                                Quedan en 0 al guardar.
                            </div>
                        @endif

                        @if (count($tipos) > 0)
                        <div
                            class="border border-zinc-200 dark:border-zinc-700 rounded-lg divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($tipos as $tipo)
                                <div class="flex items-center gap-4 px-4 py-3">
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="text-[11px] font-bold bg-zinc-100 dark:bg-zinc-800 text-zinc-500 rounded px-1.5 py-0.5">
                                                {{ $tipo['codigo'] }}
                                            </span>
                                            <span class="font-medium text-sm">{{ $tipo['nombre'] }}</span>
                                            @if ($tipo['fuera_plan'])
                                                <flux:badge size="sm" color="zinc">Fuera del plan</flux:badge>
                                            @endif
                                        </div>
                                        @if ($verPrecios)
                                            <div class="text-xs text-zinc-500 mt-0.5">
                                                ${{ number_format($tipo['precio'], 2) }} por usuario
                                            </div>
                                        @endif
                                    </div>

                                    <div
                                        class="flex items-center border border-zinc-200 dark:border-zinc-700 rounded-lg overflow-hidden">
                                        <flux:button icon="minus" size="sm" variant="ghost"
                                            wire:click="decrementar({{ $tipo['id'] }})" />
                                        <span class="w-10 text-center font-semibold text-sm tabular-nums">
                                            {{ $tipo['cantidad'] }}
                                        </span>
                                        <flux:button icon="plus" size="sm" variant="ghost"
                                            wire:click="incrementar({{ $tipo['id'] }})" />
                                    </div>

                                    @if ($verPrecios)
                                        <div
                                            class="w-20 text-right font-medium text-sm tabular-nums text-zinc-600 dark:text-zinc-400">
                                            ${{ number_format($tipo['cantidad'] * $tipo['precio'], 2) }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @endif

                        {{-- Plan con mínimo de usuarios (ej. "paquete 21"): avance hacia el mínimo --}}
                        @if ($calculo['minimo_usuarios'] > 1)
                            @php
                                $minimo = $calculo['minimo_usuarios'];
                                $total = $calculo['cantidad_total'];
                                $pct = min(100, (int) round(($total / $minimo) * 100));
                            @endphp

                            @if ($calculo['faltan'] === 0)
                                <div
                                    class="mt-3 rounded-lg bg-emerald-50 dark:bg-emerald-950/30 p-4 text-sm text-emerald-800 dark:text-emerald-300">
                                    <strong>Mínimo cumplido:</strong> {{ $total }} de {{ $minimo }}
                                    usuarios.
                                </div>
                            @elseif ($exigeUsuarios)
                                <div
                                    class="mt-3 rounded-lg bg-amber-50 dark:bg-amber-950/30 p-4 text-sm text-amber-900 dark:text-amber-200">
                                    <strong>Este plan necesita mínimo {{ $minimo }} usuarios.</strong>
                                    Ahora tienes {{ $total }}, te faltan
                                    <strong>{{ $calculo['faltan'] }}</strong>
                                    para poder guardar la licencia.
                                    <div class="h-2 mt-3 rounded-full bg-amber-200 dark:bg-amber-900 overflow-hidden">
                                        <div class="h-full rounded-full bg-amber-500"
                                            style="width: {{ $pct }}%"></div>
                                    </div>
                                    <div class="text-xs mt-1">{{ $total }} de {{ $minimo }}</div>
                                </div>
                            @else
                                <div
                                    class="mt-3 rounded-lg bg-blue-50 dark:bg-blue-950/30 p-4 text-sm text-blue-900 dark:text-blue-200">
                                    Este plan necesita mínimo <strong>{{ $minimo }}</strong> usuarios. Ahora tienes
                                    {{ $total }}.
                                </div>
                            @endif
                        @endif

                        @error('detalle')
                            <flux:error>{{ $message }}</flux:error>
                        @enderror
                    </flux:field>

                    {{-- Implementación: se ve con beta.licenses.precios.ver; se bloquea después del primer pago --}}
                    @if ($verPrecios)
                        <div class="space-y-4 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <flux:switch wire:model.live="implementacion" label="Implementación"
                                :disabled="$implementacionBloqueada"
                                description="Costo aparte por la puesta en marcha (configuración, carga de datos, capacitación)." />

                            @if ($implementacion)
                                <flux:input label="Precio de implementación (USD)" type="number" min="0"
                                    step="0.01" wire:model.live.debounce.500ms="implementacion_monto"
                                    wire:blur="validarCampo('implementacion_monto')" :disabled="$implementacionBloqueada" />

                                <flux:checkbox wire:model.live="implementacion_unica" label="Cobro una sola vez"
                                    :disabled="$implementacionBloqueada"
                                    description="Marcado: solo se cobra en el primer pago. Sin marcar: se cobra en cada pago (también en las renovaciones)." />
                            @endif

                            @if ($implementacionBloqueada)
                                <flux:text class="text-xs">La implementación ya no se puede cambiar: la licencia ya
                                    tuvo su primer pago.</flux:text>
                            @endif
                        </div>
                    @endif

                    {{-- Descuento: se ve con beta.licenses.descuento.ver, se edita con beta.licenses.descuento.aplicar --}}
                    @if ($verDescuento)
                        <flux:input label="Descuento (USD)" type="number" min="0" step="1"
                            wire:model.live="descuento" wire:blur="validarCampo('descuento')"
                            :disabled="!$aplicarDescuento"
                            :description="$aplicarDescuento
                                ?
                                'Único monto que edita el vendedor directamente.' :
                                'Solo lectura: no tienes permiso para aplicar descuentos.'" />
                    @endif

                    @if ($verObservaciones)
                        <flux:textarea label="Observaciones" wire:model="observaciones"
                            placeholder="Ej: descuento por pronto pago, condición especial acordada..."
                            rows="3" />
                    @endif
                </div>

                {{-- Columna derecha: resumen. Cada bloque exige su propio permiso --}}
                @if ($verResumen)
                    <div
                        class="bg-zinc-50 dark:bg-zinc-800/50 border border-zinc-200 dark:border-zinc-700 rounded-lg p-5 space-y-1 lg:sticky lg:top-4">
                        <flux:heading size="sm" class="mb-3">Resumen</flux:heading>

                        @if ($verPrecios)
                            <div class="flex justify-between text-sm text-zinc-600 dark:text-zinc-400 py-1">
                                <span>Plan {{ $calculo['plan_nombre'] ?? '—' }}
                                    @if ($cambioDePlan && ! $recalcular_precios)
                                        <span class="text-xs font-semibold text-blue-600 dark:text-blue-400">(precio anterior)</span>
                                    @endif
                                </span>
                                <span class="tabular-nums text-zinc-900 dark:text-zinc-100">
                                    ${{ number_format($calculo['plan_monto'], 2) }}
                                </span>
                            </div>

                            @foreach ($tipos as $tipo)
                                <div class="flex justify-between text-sm text-zinc-600 dark:text-zinc-400 py-1">
                                    <span>{{ $tipo['codigo'] }} × {{ $tipo['cantidad'] }}</span>
                                    <span class="tabular-nums text-zinc-900 dark:text-zinc-100">
                                        ${{ number_format($tipo['cantidad'] * $tipo['precio'], 2) }}
                                    </span>
                                </div>
                            @endforeach
                        @endif

                        @if ($verPrecios && $calculo['implementacion'] > 0)
                            <div class="flex justify-between text-sm text-zinc-600 dark:text-zinc-400 py-1">
                                <span>Implementación
                                    <span class="text-xs font-semibold text-blue-600 dark:text-blue-400">
                                        {{ $calculo['implementacion_unica'] ? '(una vez)' : '(cada pago)' }}
                                    </span>
                                </span>
                                <span class="tabular-nums text-zinc-900 dark:text-zinc-100">
                                    ${{ number_format($calculo['implementacion'], 2) }}
                                </span>
                            </div>
                        @endif

                        @if ($verDescuento)
                            <div class="flex justify-between text-sm text-zinc-600 dark:text-zinc-400 py-1">
                                <span>Descuento</span>
                                <span class="tabular-nums text-zinc-900 dark:text-zinc-100">
                                    −${{ number_format($calculo['descuento'], 2) }}
                                </span>
                            </div>
                        @endif

                        @if ($verMonto)
                            @if ($verPrecios || $verDescuento)
                                <flux:separator class="my-3" />
                            @endif

                            <div class="bg-emerald-50 dark:bg-emerald-950/40 rounded-lg p-4">
                                <div
                                    class="flex items-center gap-1.5 text-xs font-semibold text-emerald-700 dark:text-emerald-400 mb-1">
                                    <flux:icon.lock-closed class="size-3" />
                                    MONTO TOTAL{{ $calculo['implementacion'] > 0 && $calculo['implementacion_unica'] ? ' (PRIMER PAGO)' : '' }}
                                </div>
                                <div
                                    class="text-3xl font-extrabold tabular-nums text-emerald-700 dark:text-emerald-400">
                                    ${{ number_format($calculo['total'], 2) }}
                                </div>
                                <div class="text-xs text-zinc-500 mt-1">
                                    @if ($calculo['implementacion'] > 0)
                                        plan + usuarios + implementación − descuento.
                                        @if ($calculo['implementacion_unica'])
                                            <br>Renovaciones: <strong>${{ number_format($calculo['monto_periodo'], 2) }}</strong>
                                            (sin implementación).
                                        @endif
                                    @else
                                        plan + usuarios − descuento.
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-3">
                <flux:spacer />
                <flux:button type="button" wire:click="guardar" variant="primary" :disabled="! $this->puedeGuardar">
                    {{ $licencia_id ? 'Guardar cambios' : 'Guardar licencia' }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===== Dar de baja (reversible con "Reactivar") ===== --}}
    <flux:modal name="confirmar-baja" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">¿Dar de baja la licencia?</flux:heading>
                <flux:text class="mt-2">
                    Vas a dar de baja la licencia <strong>{{ $baja_codigo }}</strong>.<br>
                    Pasará a estado Cancelada y <strong>la empresa perderá el acceso al CMMS</strong>.<br>
                    Mientras no haya vencido, la podrás reactivar.
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="darDeBaja">Sí, dar de baja</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===== Reactivar (Cancelada -> Vigente) ===== --}}
    <flux:modal name="confirmar-activacion" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    ¿Reactivar la licencia?
                </flux:heading>
                <flux:text class="mt-2">
                    La licencia <strong>{{ $activar_codigo }}</strong> pasará a estado Vigente y
                    <strong>la empresa recuperará el acceso al CMMS</strong>.
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="activar">
                    Sí, reactivar
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===== Historial de pagos (desde la tabla o desde "Editar") ===== --}}
    <flux:modal name="ver-pagos" class="min-w-[28rem] max-w-[32rem]">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Historial de pagos</flux:heading>
                <flux:text class="mt-1">Licencia <strong>{{ $pagos_codigo }}</strong></flux:text>
            </div>

            @if (empty($historialPagos))
                <flux:text class="text-zinc-500">Esta licencia todavía no tiene pagos registrados.</flux:text>
            @else
                <div
                    class="border border-zinc-200 dark:border-zinc-700 rounded-lg divide-y divide-zinc-200 dark:divide-zinc-700 max-h-96 overflow-y-auto">
                    @foreach ($historialPagos as $pago)
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div>
                                <div class="flex items-center gap-2 text-sm font-medium">
                                    {{ $pago['fecha_registro'] }}
                                    <flux:badge size="sm" :color="\App\Models\Licencias\LicenciaPago::estadoColor($pago['estado'])">
                                        {{ \App\Models\Licencias\LicenciaPago::estadoTexto($pago['estado']) }}</flux:badge>
                                </div>
                                <div class="text-xs text-zinc-500">
                                    {{ $pago['tipo'] }}
                                    @if ($pago['registrado_por'])
                                        · registrado por {{ $pago['registrado_por'] }}
                                    @endif
                                </div>
                            </div>
                            <div class="font-semibold tabular-nums">${{ number_format($pago['monto'], 2) }}</div>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="flex">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">Cerrar</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>

    <flux:toast />


    <div class="tarjeta">
        <livewire:licencias.licencias-tabla />
    </div>
</div>
