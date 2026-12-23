<div>
    <x-pagina-titulo icono="banknotes" titulo="Pagos">
        @can('beta.pagos.create')
            <flux:modal.trigger name="pago-form">
                <flux:button icon="plus" variant="primary" wire:click="nuevo">Registrar pago</flux:button>
            </flux:modal.trigger>
        @endcan
    </x-pagina-titulo>

    {{-- ===== Registrar / editar pago ===== --}}
    <flux:modal name="pago-form" class="max-w-[50vw]! lg:max-w-[580px]! w-full!">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    <div class="flex gap-2">
                        <flux:icon.banknotes />
                        @if (! $pago_id)
                            Registrar pago
                        @elseif ($editando_estado === 'F')
                            Corregir fecha de facturación
                        @else
                            Editar pago
                        @endif
                    </div>
                </flux:heading>
            </div>

            <flux:separator />

            @if ($pago_id)
                <div class="flex items-center gap-2 rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 text-sm">
                    <flux:badge size="sm" :color="\App\Models\Licencias\LicenciaPago::estadoColor($editando_estado)">
                        {{ \App\Models\Licencias\LicenciaPago::estadoTexto($editando_estado) }}</flux:badge>
                    <span>{{ $editando_detalle }}</span>
                </div>
            @endif

            @if ($editando_estado === 'F')
                {{-- Facturado: solo la fecha de facturación --}}
                <flux:input label="Fecha de facturación *" type="date" wire:model.live="fecha_facturado"
                    :min="$editando_minimo"
                    description="No puede ser anterior a la fecha de registro." />

                <div
                    class="rounded-lg border border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30 p-3 text-sm text-amber-800 dark:text-amber-300">
                    Un pago Facturado solo permite corregir la <strong>fecha de facturación</strong>.
                </div>
            @else
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    @if (! $pago_id)
                        <div class="sm:col-span-2">
                            <x-select-buscador wire:model.live="licencia_id" label="Licencia *"
                                placeholder="Selecciona una licencia..." buscar-placeholder="Buscar por código o empresa..."
                                vacio="No hay licencias vigentes." :opciones="$opcionesLicencias" />
                        </div>
                    @endif

                    {{-- Sin límite: se puede registrar con fecha futura --}}
                    {{-- Solo el día: la hora la pone el servidor (la del momento) --}}
                    <flux:input label="Fecha de registro *" type="date" wire:model.live="fecha_registro" />

                    <flux:input label="Monto del período (USD) *" type="number" min="0" step="0.01"
                        wire:model.live.debounce.500ms="monto" placeholder="0.00" />

                    {{-- Implementación: se propone según la licencia; siempre se puede apagar --}}
                    <div class="sm:col-span-2 space-y-3 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                        <flux:switch wire:model.live="implementacion" label="Incluir implementación"
                            description="Se suma al monto del período en este pago." />

                        @if ($implementacion)
                            <flux:input label="Implementación (USD) *" type="number" min="0.01" step="0.01"
                                wire:model.live.debounce.500ms="implementacion_monto" placeholder="0.00" />
                        @endif
                    </div>

                    <div class="sm:col-span-2">
                        <flux:textarea label="Descripción" wire:model.blur="descripcion" rows="2"
                            placeholder="Opcional. Ej: renovación enero, OC 4512..." />
                    </div>

                    {{-- Solo al registrar: el pago puede nacer facturado o pagado --}}
                    @if (! $pago_id)
                        <div class="sm:col-span-2 space-y-3 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <flux:switch wire:model.live="facturado" label="Facturado"
                                description="Usa la fecha de registro como fecha de facturación." />
                            <flux:switch wire:model.live="pagado" label="Pagado" :disabled="! $facturado"
                                :description="$facturado ? 'Usa la misma fecha como fecha de pago.' : 'Primero marca Facturado.'" />
                            <flux:error name="pagado" />
                        </div>
                    @endif
                </div>

                @if (! $pago_id && $licenciaElegida)
                    <div
                        class="rounded-lg border border-blue-200 dark:border-blue-900 bg-blue-50 dark:bg-blue-950/30 p-3 text-sm text-blue-800 dark:text-blue-300 space-y-1">
                        @if ($esPrimerPago)
                            <div><strong>Primer pago:</strong> cubre el periodo actual de la licencia (hasta el
                                <strong>{{ $licenciaElegida->fecha_vencimiento->format('d/m/Y') }}</strong>).
                                <strong>No extiende</strong> el vencimiento.</div>
                        @else
                            <div><strong>Renovación:</strong> vence el
                                {{ $licenciaElegida->fecha_vencimiento->format('d/m/Y') }}
                                @if ($nuevoVencimiento)
                                    → pasará a vencer el <strong>{{ $nuevoVencimiento->format('d/m/Y') }}</strong>.
                                @endif
                            </div>
                        @endif
                        <div class="flex flex-wrap items-center gap-1">
                            Total del pago: <strong>${{ number_format($totalPago, 2) }}</strong> · Se guardará como
                            <flux:badge size="sm" :color="\App\Models\Licencias\LicenciaPago::estadoColor($estadoResultante)">
                                {{ \App\Models\Licencias\LicenciaPago::estadoTexto($estadoResultante) }}</flux:badge>
                        </div>
                    </div>
                @endif

                @if ($pago_id)
                    <div
                        class="rounded-lg border border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30 p-3 text-sm text-amber-800 dark:text-amber-300">
                        Total del pago: <strong>${{ number_format($totalPago, 2) }}</strong>. Cambiar la fecha de registro
                        <strong>no mueve</strong> el vencimiento de la licencia.
                    </div>
                @endif
            @endif

            <div class="flex items-center">
                <flux:text class="text-xs">* Campos obligatorios</flux:text>
                <flux:spacer />
                <flux:button type="button" wire:click="guardar" variant="primary" :disabled="! $this->puedeGuardar">
                    {{ $pago_id ? 'Guardar cambios' : 'Registrar pago' }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===== Anular pago (solo Pendiente y el último de su licencia) ===== --}}
    <flux:modal name="confirmar-eliminar-pago" class="min-w-[22rem] max-w-[30rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">¿Anular el pago?</flux:heading>
                <flux:text class="mt-2">
                    Vas a anular: <strong>{{ $eliminar_detalle }}</strong>.
                </flux:text>
                <flux:text class="mt-2">
                    {{ $eliminar_resultado }} Esta acción no se puede deshacer.
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="eliminar">Sí, anular</flux:button>
            </div>
        </div>
    </flux:modal>

    <div class="tarjeta">
        <livewire:pagos.pagos-tabla />
    </div>
</div>
