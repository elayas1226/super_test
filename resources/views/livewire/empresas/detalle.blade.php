{{--
    Detalle desplegable de cada fila de la tabla de empresas (PowerGrid::detail()).
    PowerGrid le pasa $row como un objeto plano (stdClass) con los campos de la fila,
    no el modelo: por eso aquí se carga la empresa con sus licencias activas. Tres tarjetas:
      1. Datos de la empresa
      2. Licencia actual
      3. Usuarios: contratados por tipo y el total registrados / contratados
    (El CMMS no guarda el tipo GT-n de cada usuario, por eso los registrados van en total.)
--}}
@php
    $empresa = \App\Models\Empresa\Empresa::with(['licenciasActivas.plan'])->find($row->id);
    $licencia = $empresa?->licenciasActivas->first();

    // Usuarios registrados: activos del CMMS de esta empresa, sin el usuario soporte.* (misma regla que la tabla).
    $registrados = (int) (\Illuminate\Support\Facades\DB::table('users')
        ->where('empresa_id', $row->id)
        ->where('active', 1)
        ->where('username', 'not like', 'soporte.%')
        ->count());

    $datos = [
        'Razón social' => $empresa->razon_social ?: '—',
        'Número de identificación' => $empresa->nit ?: '—',
        'Correo' => $empresa->email ?: '—',
        'Teléfono' => $empresa->telefono ?: '—',
        'Página web' => filled($empresa->pagina_web) ? $empresa->pagina_web : '—',
        'Registrada el' => $empresa->created_at ? \Illuminate\Support\Carbon::parse($empresa->created_at)->format('d/m/Y') : '—',
    ];

    if ($empresa->trial_ends_at) {
        $datos['Fin de la demo'] = $empresa->trial_ends_at->format('d/m/Y');
    }

    // Usuarios contratados por tipo, sumando todas sus licencias activas.
    $porTipo = \App\Models\Licencias\LicenciaDetalleUsuario::query()
        ->whereIn('licencia_id', ($empresa?->licenciasActivas->pluck('id') ?? collect()))
        ->where('cantidad', '>', 0)
        ->with('tipoUsuario')
        ->get()
        ->groupBy('tipo_usuario_id')
        ->map(fn($grupo) => [
            'codigo' => $grupo->first()->tipoUsuario?->codigo ?? '—',
            'nombre' => $grupo->first()->tipoUsuario?->nombre ?? 'Tipo eliminado',
            'cantidad' => (int) $grupo->sum('cantidad'),
        ])
        ->sortBy('codigo')
        ->values();

    $contratados = (int) $porTipo->sum('cantidad');

    $verMonto = \Illuminate\Support\Facades\Gate::allows('beta.licenses.monto.ver');
@endphp

<div class="grid grid-cols-1 gap-3 bg-zinc-50 px-1 py-3 lg:grid-cols-3 dark:bg-zinc-800/40">

    {{-- 1. Datos de la empresa --}}
    <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Datos de la empresa</span>
        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            @foreach ($datos as $etiqueta => $valor)
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $etiqueta }}</span>
                    <span class="break-words text-sm font-medium whitespace-normal">{{ $valor }}</span>
                </div>
            @endforeach
            <div class="col-span-2 flex min-w-0 flex-col gap-0.5">
                <span class="text-xs text-zinc-500 dark:text-zinc-400">Dirección</span>
                <span class="text-sm font-medium whitespace-pre-line">{{ filled($empresa->direccion) ? $empresa->direccion : '—' }}</span>
            </div>
        </div>
    </div>

    {{-- 2. Licencia actual --}}
    <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">
            Licencia actual{{ $licencia ? ' · ' . $licencia->codigo_licencia : '' }}
        </span>

        @if ($licencia)
            <div class="grid grid-cols-2 gap-x-4 gap-y-3">
                <div class="flex min-w-0 flex-col items-start gap-1">
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">Plan</span>
                    <span class="flex flex-wrap items-center gap-1.5 text-sm font-medium">
                        {{ $licencia->plan?->nombre ?? '—' }}
                        <x-badge-periodo :lapso="$licencia->plan?->lapso" />
                    </span>
                </div>
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">Vigencia</span>
                    <span class="text-sm font-medium whitespace-normal tabular-nums">
                        {{ $licencia->fecha_inicio->format('d/m/Y') }} → {{ $licencia->fecha_vencimiento->format('d/m/Y') }}
                    </span>
                </div>
                @if ($verMonto)
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Monto por periodo</span>
                        <span class="text-sm font-medium tabular-nums">${{ number_format((float) $licencia->monto, 2) }}</span>
                    </div>
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Implementación</span>
                        <span class="text-sm font-medium tabular-nums">
                            @if ((float) $licencia->implementacion > 0)
                                ${{ number_format((float) $licencia->implementacion, 2) }}
                                ({{ $licencia->implementacion_unica ? 'una vez' : 'cada pago' }})
                            @else
                                —
                            @endif
                        </span>
                    </div>
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Descuento</span>
                        <span class="text-sm font-medium tabular-nums">${{ number_format((float) $licencia->descuento, 2) }}</span>
                    </div>
                @endif
                <div class="flex min-w-0 flex-col items-start gap-1">
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">Estado</span>
                    @if ($licencia->estado === 'X')
                        <flux:badge size="sm" color="amber">Por vencer</flux:badge>
                    @else
                        <flux:badge size="sm" color="green">Vigente</flux:badge>
                    @endif
                </div>
            </div>
        @else
            <span class="text-sm text-zinc-500 dark:text-zinc-400">La empresa no tiene una licencia vigente.</span>
        @endif
    </div>

    {{-- 3. Usuarios: contratados por tipo + total registrados / contratados --}}
    <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Usuarios</span>

        @if ($porTipo->isEmpty())
            <span class="text-sm text-zinc-500 dark:text-zinc-400">Sin usuarios contratados.</span>
        @else
            <div class="flex flex-col gap-2">
                <span class="text-xs text-zinc-500 dark:text-zinc-400">Contratados por tipo</span>
                @foreach ($porTipo as $tipo)
                    <div class="flex items-center gap-2 text-sm">
                        <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-[11px] font-bold text-zinc-500 dark:bg-zinc-800">{{ $tipo['codigo'] }}</span>
                        <span class="min-w-0 flex-1 truncate">{{ $tipo['nombre'] }}</span>
                        <span class="font-semibold tabular-nums">{{ $tipo['cantidad'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="mt-auto flex items-center justify-between gap-3 border-t border-zinc-100 pt-3 dark:border-zinc-700">
            <span class="text-sm font-semibold">Registrados / contratados</span>
            <x-empresas.usuarios :registrados="$registrados" :contratados="$contratados" />
        </div>
    </div>
</div>
