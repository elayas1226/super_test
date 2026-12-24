<?php

namespace App\Livewire\Dashboard;

use App\Models\Empresa\Empresa;
use App\Models\Licencias\LicenciaPago;
use App\Models\Licencias\Licencias as ModelsLicencias;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Panel de monitoreo. No tiene un permiso propio: cualquier usuario con
 * sesión puede abrirlo, y cada bloque aparece solo si tiene el permiso del
 * módulo que muestra (beta.licenses.index, beta.empresas.index). Todo lo
 * que sea dinero exige además beta.reportes.montos.
 *
 * Los datos se calculan en render() y se pasan a la vista; no son
 * propiedades públicas, así que nunca viajan al navegador. Las únicas
 * propiedades públicas son los filtros (periodo y meses del gráfico).
 *
 * Bloques:
 *   1. Saludo + filtro de periodo + acciones rápidas.
 *   2. 5 indicadores (ingresos, por cobrar, licencias activas, por vencer, uso de usuarios).
 *   3. "Requiere atención" (cada caso con su botón) + licencias por estado y por plan.
 *   4. Facturación apilada por estado del pago + top empresas.
 *   5. Agenda de los próximos 30 días + actividad reciente.
 */
class Dashboard extends Component
{
    /** Periodo de los indicadores de dinero: mes | trimestre | anio. */
    #[Url]
    public string $periodo = 'mes';

    /** Meses del gráfico de facturación: 6 o 12. */
    #[Url]
    public int $meses = 6;

    public function updatedPeriodo(): void
    {
        if (! in_array($this->periodo, ['mes', 'trimestre', 'anio'], true)) {
            $this->periodo = 'mes';
        }
    }

    public function updatedMeses(): void
    {
        $this->meses = $this->meses === 12 ? 12 : 6;
    }

    public function render()
    {
        $this->updatedPeriodo();
        $this->updatedMeses();

        $verLicencias = Gate::allows('beta.licenses.index');
        $verEmpresas = Gate::allows('beta.empresas.index');
        $verMontos = Gate::allows('beta.reportes.montos');
        $verPagos = Gate::allows('beta.pagos.index');

        $estados = $verLicencias ? $this->conteoPorEstado() : [];
        $usoLicencias = $verLicencias ? $this->usoPorLicencia() : collect();
        $mrr = $verMontos ? $this->ingresoRecurrenteMensual() : 0.0;
        $facturacion = $verMontos ? $this->facturacionPorMes($this->meses) : [];

        return view('livewire.dashboard.dashboard', [
            'verLicencias' => $verLicencias,
            'verEmpresas' => $verEmpresas,
            'verMontos' => $verMontos,
            'verPagos' => $verPagos,
            'hayAlgo' => $verLicencias || $verEmpresas || $verMontos,

            'puedeCrearPago' => Gate::allows('beta.pagos.create'),
            'puedeCrearLicencia' => Gate::allows('beta.licenses.create'),
            'saludo' => $this->saludo(),
            'fechaHoy' => Str::ucfirst(now()->locale('es')->translatedFormat('l j \d\e F \d\e Y')),
            'textoPeriodo' => ['mes' => 'este mes', 'trimestre' => 'este trimestre', 'anio' => 'este año'][$this->periodo],

            'kpiIngresos' => $verMontos ? $this->kpiIngresos($facturacion) : null,
            'kpiCobrar' => $verMontos ? $this->kpiPorCobrar() : null,
            'kpiLicencias' => $verLicencias ? $this->kpiLicencias($estados, $verEmpresas) : null,
            'kpiVencer' => $verLicencias ? $this->kpiPorVencer($estados) : null,
            'kpiUsuarios' => $verLicencias ? $this->kpiUsuarios($usoLicencias) : null,

            'atencion' => $this->requiereAtencion($verLicencias, $verEmpresas, $verPagos, $verMontos, $usoLicencias),
            'estados' => $estados,
            'porPlan' => $verLicencias ? $this->licenciasPorPlan() : [],

            'facturacion' => $facturacion,
            'resumenFacturacion' => $verMontos ? $this->resumenFacturacion($mrr) : null,
            'topEmpresas' => $verMontos ? $this->topEmpresas() : [],
            'metricasTop' => $verMontos ? $this->metricasTop($mrr, $usoLicencias) : null,

            'agenda' => $this->agenda($verLicencias, $verEmpresas, $verMontos),
            'actividad' => $this->actividad($verLicencias, $verPagos, $verMontos),
        ]);
    }

    // ==================================================================
    //  Encabezado
    // ==================================================================

    private function saludo(): string
    {
        $hora = (int) now()->format('G');
        $texto = $hora < 12 ? 'Buenos días' : ($hora < 19 ? 'Buenas tardes' : 'Buenas noches');
        $nombre = trim(strtok((string) Auth::user()?->name, ' ') ?: '');

        return $nombre !== '' ? "{$texto}, {$nombre}" : $texto;
    }

    /**
     * [inicio, fin] del periodo elegido y del periodo anterior del mismo largo
     * (para la variación). El periodo actual va hasta hoy.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface, 2: CarbonInterface, 3: CarbonInterface}
     */
    private function rangos(): array
    {
        $hoy = now();

        [$inicio, $anteriorInicio] = match ($this->periodo) {
            'trimestre' => [$hoy->copy()->firstOfQuarter()->startOfDay(), $hoy->copy()->firstOfQuarter()->subQuarterNoOverflow()->startOfDay()],
            'anio' => [$hoy->copy()->startOfYear(), $hoy->copy()->startOfYear()->subYear()],
            default => [$hoy->copy()->startOfMonth(), $hoy->copy()->startOfMonth()->subMonthNoOverflow()],
        };

        return [$inicio, $hoy, $anteriorInicio, $inicio->copy()->subSecond()];
    }

    // ==================================================================
    //  Indicadores
    // ==================================================================

    /**
     * Ingresos del periodo: pagos registrados en él (sin anulados, como en
     * Reportes). Variación contra el periodo anterior del mismo largo.
     */
    private function kpiIngresos(array $facturacion): array
    {
        [$ini, $fin, $antIni, $antFin] = $this->rangos();

        $actual = LicenciaPago::whereBetween('fecha_pendiente', [$ini, $fin]);
        $total = (float) (clone $actual)->sum('monto');
        $cantidad = (clone $actual)->count();
        $cobrados = (clone $actual)->where('estado', LicenciaPago::PAGADO)->count();
        $anterior = (float) LicenciaPago::whereBetween('fecha_pendiente', [$antIni, $antFin])->sum('monto');

        $variacion = null;
        if ($anterior > 0) {
            $variacion = (int) round(($total - $anterior) / $anterior * 100);
        } elseif ($total > 0) {
            $variacion = 100;
        }

        $etiquetaAnterior = match ($this->periodo) {
            'trimestre' => 'trim. anterior',
            'anio' => 'año anterior',
            default => Str::ucfirst(now()->subMonthNoOverflow()->locale('es')->translatedFormat('M')),
        };

        return [
            'total' => $total,
            'nota' => $cantidad . ' ' . ($cantidad === 1 ? 'pago' : 'pagos') . ' · ' . $cobrados . ' ' . ($cobrados === 1 ? 'cobrado' : 'cobrados'),
            'variacion' => $variacion,
            'vs' => 'vs ' . mb_strtolower($etiquetaAnterior),
            // Mini gráfico: total de cada mes del gráfico de facturación.
            'serie' => collect($facturacion)->map(fn($m) => $m['pagado'] + $m['facturado'] + $m['pendiente'])->take(-6)->values()->all(),
        ];
    }

    /** Lo que falta entrar: pagos pendientes + facturados (sin fecha: todo lo abierto). */
    private function kpiPorCobrar(): array
    {
        $fila = LicenciaPago::query()
            ->whereIn('estado', [LicenciaPago::PENDIENTE, LicenciaPago::FACTURADO])
            ->selectRaw('SUM(monto) as total')
            ->selectRaw("SUM(estado = 'P') as pendientes")
            ->selectRaw("SUM(estado = 'F') as facturados")
            ->first();

        $p = (int) ($fila->pendientes ?? 0);
        $f = (int) ($fila->facturados ?? 0);

        return [
            'total' => (float) ($fila->total ?? 0),
            'pendientes' => $p,
            'facturados' => $f,
            'nota' => $p . ' ' . ($p === 1 ? 'pendiente' : 'pendientes') . ' · ' . $f . ' ' . ($f === 1 ? 'facturado' : 'facturados'),
        ];
    }

    private function kpiLicencias(array $estados, bool $verEmpresas): array
    {
        $activas = $estados['V'] + $estados['X'];
        $nota = 'Vigentes y por vencer';

        if ($verEmpresas) {
            $empresas = Empresa::where('active', 1)->count();
            $conLicencia = Empresa::where('active', 1)
                ->whereHas('licencias', fn($q) => $q->whereIn('estado', ['V', 'X']))
                ->count();
            $porcentaje = $empresas > 0 ? (int) round($conLicencia * 100 / $empresas) : 0;
            $nota = "de {$empresas} empresas · {$porcentaje}% con licencia";
        }

        // Mini gráfico: licencias creadas por mes (últimos 6), acumuladas.
        $desde = now()->startOfMonth()->subMonths(5);
        $previas = ModelsLicencias::where('created_at', '<', $desde)->count();
        $porMes = ModelsLicencias::where('created_at', '>=', $desde)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as mes, COUNT(*) as n")
            ->groupBy('mes')
            ->pluck('n', 'mes');

        $acumulado = $previas;
        $serie = collect(range(5, 0))->map(function ($atras) use ($porMes, &$acumulado) {
            $acumulado += (int) ($porMes[now()->startOfMonth()->subMonths($atras)->format('Y-m')] ?? 0);

            return $acumulado;
        })->all();

        return ['total' => $activas, 'nota' => $nota, 'serie' => $serie];
    }

    /** Vigentes que vencen en 15 días o menos (MySQL decide qué día es hoy, igual que el cron). */
    private function kpiPorVencer(array $estados): array
    {
        $total = ModelsLicencias::whereIn('estado', ['V', 'X'])
            ->whereRaw('DATEDIFF(fecha_vencimiento, CURDATE()) BETWEEN 0 AND 15')
            ->count();
        $urgentes = ModelsLicencias::whereIn('estado', ['V', 'X'])
            ->whereRaw('DATEDIFF(fecha_vencimiento, CURDATE()) BETWEEN 0 AND 7')
            ->count();

        $vencidas = $estados['N'];

        $nota = match (true) {
            $total === 0 && $vencidas === 0 => 'Ninguna en riesgo',
            $total === 0 => "{$vencidas} " . ($vencidas === 1 ? 'vencida' : 'vencidas'),
            default => "{$urgentes} en 7 días o menos" . ($vencidas ? " · {$vencidas} vencidas" : ''),
        };

        return ['total' => $total, 'urgentes' => $urgentes, 'vencidas' => $vencidas, 'nota' => $nota];
    }

    /**
     * Por cada licencia activa: usuarios registrados de su empresa y
     * contratados en la licencia. Registrados = usuarios activos de la
     * empresa, sin las cuentas de soporte (mismo criterio que las tablas).
     */
    private function usoPorLicencia()
    {
        return ModelsLicencias::query()
            ->with('empresa:id,nombre_comercial,cod')
            ->with('plan:id,nombre')
            ->whereIn('estado', ['V', 'X'])
            ->select('licencias.*')
            ->selectSub(
                DB::table('users')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('users.empresa_id', 'licencias.empresa_id')
                    ->where('users.active', 1)
                    ->where('users.username', 'not like', 'soporte.%'),
                'usuarios_registrados'
            )
            ->withSum('detalleUsuarios as usuarios_contratados', 'cantidad')
            ->get();
    }

    private function kpiUsuarios($uso): array
    {
        $registrados = (int) $uso->sum('usuarios_registrados');
        $contratados = (int) $uso->sum('usuarios_contratados');
        $porcentaje = $contratados > 0 ? (int) round($registrados * 100 / $contratados) : 0;

        return [
            'registrados' => $registrados,
            'contratados' => $contratados,
            'porcentaje' => $porcentaje,
            // Mismos colores que la barra de la tabla: verde < 80%, ámbar hasta 100%, rojo si se pasa.
            'color' => $porcentaje > 100 ? '#ef4444' : ($porcentaje >= 80 ? '#f59e0b' : '#22c55e'),
            'nota' => $contratados > 0 ? "{$porcentaje}% de lo contratado" : 'Sin usuarios contratados',
        ];
    }

    // ==================================================================
    //  Requiere atención
    // ==================================================================

    /**
     * Casos que piden una acción, del más urgente al menos urgente. Cada uno
     * lleva su botón (un enlace a la pantalla donde se resuelve).
     *
     * @return array<int, array{tono:string, icono:string, titulo:string, detalle:string, accion:string, url:string}>
     */
    private function requiereAtencion(bool $verLicencias, bool $verEmpresas, bool $verPagos, bool $verMontos, $uso): array
    {
        $items = [];
        $dinero = fn($n) => '$' . number_format((float) $n, 2);

        if ($verLicencias) {
            // Vencidas (sin acceso al CMMS)
            ModelsLicencias::with('empresa:id,nombre_comercial')
                ->where('estado', 'N')
                ->orderByDesc('fecha_vencimiento')
                ->limit(3)
                ->get()
                ->each(function ($l) use (&$items) {
                    $items[] = [
                        'orden' => 0, 'tono' => 'rojo', 'icono' => 'exclamation-triangle',
                        'titulo' => ($l->empresa?->nombre_comercial ?? '—') . ' tiene la licencia vencida',
                        'detalle' => "Licencia {$l->codigo_licencia} · venció el {$l->fecha_vencimiento->format('d/m/Y')} · sin acceso al CMMS",
                        'accion' => 'Ver licencias', 'url' => route('licencias'),
                    ];
                });

            // Por vencer en 15 días o menos
            ModelsLicencias::with('empresa:id,nombre_comercial')
                ->whereIn('estado', ['V', 'X'])
                ->whereRaw('DATEDIFF(fecha_vencimiento, CURDATE()) BETWEEN 0 AND 15')
                ->orderBy('fecha_vencimiento')
                ->limit(4)
                ->get()
                ->each(function ($l) use (&$items, $verPagos) {
                    $dias = $this->diasHasta($l->fecha_vencimiento);
                    $items[] = [
                        'orden' => $dias <= 7 ? 1 : 3, 'tono' => $dias <= 7 ? 'naranja' : 'azul', 'icono' => 'clock',
                        'titulo' => ($l->empresa?->nombre_comercial ?? '—') . ' ' . $this->textoDias($dias, 'vence'),
                        'detalle' => "Licencia {$l->codigo_licencia} · vence el {$l->fecha_vencimiento->format('d/m/Y')}",
                        'accion' => 'Renovar', 'url' => $verPagos ? route('pagos') : route('licencias'),
                    ];
                });

            // Empresas en el límite (o pasadas) de usuarios
            $uso->filter(fn($l) => (int) $l->usuarios_contratados > 0 && (int) $l->usuarios_registrados >= (int) $l->usuarios_contratados)
                ->sortByDesc(fn($l) => $l->usuarios_registrados - $l->usuarios_contratados)
                ->take(3)
                ->each(function ($l) use (&$items, $verEmpresas) {
                    $reg = (int) $l->usuarios_registrados;
                    $con = (int) $l->usuarios_contratados;
                    $pasado = $reg > $con;
                    $items[] = [
                        'orden' => $pasado ? 1 : 2, 'tono' => $pasado ? 'rojo' : 'naranja', 'icono' => 'users',
                        'titulo' => ($l->empresa?->nombre_comercial ?? '—') . ($pasado ? ' superó el límite de usuarios' : ' llegó al límite de usuarios'),
                        'detalle' => "{$reg} de {$con} usuarios registrados · plan " . ($l->plan?->nombre ?? '—'),
                        'accion' => 'Ofrecer ampliación', 'url' => $verEmpresas ? route('empresas') : route('licencias'),
                    ];
                });
        }

        if ($verPagos) {
            // Pagos pendientes de facturar (los más antiguos primero)
            LicenciaPago::with('licencia.empresa:id,nombre_comercial')
                ->where('estado', LicenciaPago::PENDIENTE)
                ->orderBy('fecha_pendiente')
                ->limit(3)
                ->get()
                ->each(function ($p) use (&$items, $verMontos, $dinero) {
                    $hace = $p->fecha_pendiente?->locale('es')->diffForHumans() ?? '';
                    $items[] = [
                        'orden' => 2, 'tono' => 'ambar', 'icono' => 'banknotes',
                        'titulo' => "Pago {$p->codigo} pendiente · " . ($p->licencia?->empresa?->nombre_comercial ?? '—'),
                        'detalle' => ($verMontos ? $dinero($p->monto) . ' · ' : '') . "registrado {$hace}",
                        'accion' => 'Ir a pagos', 'url' => route('pagos'),
                    ];
                });
        }

        if ($verEmpresas) {
            // Demos que terminan en 3 días o menos (o ya terminaron hace poco)
            Empresa::whereNotNull('trial_ends_at')
                ->whereBetween('trial_ends_at', [now()->subDays(7)->startOfDay(), now()->addDays(3)->endOfDay()])
                ->orderBy('trial_ends_at')
                ->limit(3)
                ->get()
                ->each(function ($e) use (&$items) {
                    $dias = $this->diasHasta($e->trial_ends_at);
                    $items[] = [
                        'orden' => $dias < 0 ? 1 : 2, 'tono' => 'violeta', 'icono' => 'beaker',
                        'titulo' => "Demo de {$e->nombre_comercial} " . ($dias < 0 ? 'terminó' : 'termina') . ' ' . $this->textoDias($dias, ''),
                        'detalle' => "Prueba hasta el {$e->trial_ends_at->format('d/m/Y')} · darle seguimiento",
                        'accion' => 'Ver empresa', 'url' => route('empresas'),
                    ];
                });

            // Empresas activas sin licencia: oportunidad de venta
            $activas = Empresa::where('active', 1)->count();
            $sinLicencia = Empresa::where('active', 1)
                ->whereDoesntHave('licencias', fn($q) => $q->whereIn('estado', ['V', 'X', 'P']))
                ->count();

            if ($sinLicencia > 0) {
                $pct = $activas > 0 ? (int) round($sinLicencia * 100 / $activas) : 0;
                $items[] = [
                    'orden' => 4, 'tono' => 'verde', 'icono' => 'plus',
                    'titulo' => "{$sinLicencia} " . ($sinLicencia === 1 ? 'empresa sin licencia' : 'empresas sin licencia'),
                    'detalle' => "Oportunidad de venta: el {$pct}% de las empresas activas",
                    'accion' => 'Ver empresas', 'url' => route('empresas'),
                ];
            }
        }

        return collect($items)->sortBy('orden')->values()->all();
    }

    // ==================================================================
    //  Licencias por estado y por plan
    // ==================================================================

    /** @return array<string, int> los 5 estados siempre presentes */
    private function conteoPorEstado(): array
    {
        $porEstado = ModelsLicencias::selectRaw('estado, COUNT(*) as cantidad')
            ->groupBy('estado')
            ->pluck('cantidad', 'estado');

        $conteo = [];
        foreach (['V', 'X', 'N', 'P', 'C'] as $codigo) {
            $conteo[$codigo] = (int) ($porEstado[$codigo] ?? 0);
        }

        return $conteo;
    }

    /** Licencias activas (V, X) por plan. @return array<int, array{nombre:string, lapso:?string, total:int}> */
    private function licenciasPorPlan(): array
    {
        return ModelsLicencias::query()
            ->join('plans', 'plans.id', '=', 'licencias.plan_id')
            ->whereIn('licencias.estado', ['V', 'X'])
            ->selectRaw('plans.nombre, plans.lapso, COUNT(*) as total')
            ->groupBy('plans.id', 'plans.nombre', 'plans.lapso')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn($p) => ['nombre' => (string) $p->nombre, 'lapso' => $p->lapso, 'total' => (int) $p->total])
            ->all();
    }

    // ==================================================================
    //  Facturación
    // ==================================================================

    /**
     * Facturación por mes, apilada por estado del pago (sin anulados), con los
     * meses sin pagos en 0. Se agrupa por la fecha de registro del pago.
     *
     * @return array<int, array{etiqueta:string, pagado:float, facturado:float, pendiente:float}>
     */
    private function facturacionPorMes(int $meses): array
    {
        $desde = now()->startOfMonth()->subMonths($meses - 1);

        $filas = LicenciaPago::query()
            ->selectRaw("DATE_FORMAT(fecha_pendiente, '%Y-%m') as mes, estado, SUM(monto) as total")
            ->where('fecha_pendiente', '>=', $desde)
            ->groupBy('mes', 'estado')
            ->get()
            ->groupBy('mes');

        return collect(range($meses - 1, 0))->map(function (int $atras) use ($filas) {
            $mes = now()->startOfMonth()->subMonths($atras);
            $grupo = ($filas[$mes->format('Y-m')] ?? collect())->pluck('total', 'estado');

            return [
                'etiqueta' => Str::ucfirst($mes->locale('es')->translatedFormat('M')),
                'pagado' => (float) ($grupo[LicenciaPago::PAGADO] ?? 0),
                'facturado' => (float) ($grupo[LicenciaPago::FACTURADO] ?? 0),
                'pendiente' => (float) ($grupo[LicenciaPago::PENDIENTE] ?? 0),
            ];
        })->all();
    }

    /**
     * Ingreso recurrente mensual (MRR): lo que las licencias vigentes cobran
     * por mes. Mensual = su monto; anual = monto / 12; personalizada = monto
     * repartido en los días de su periodo, llevado a 30 días.
     */
    private function ingresoRecurrenteMensual(): float
    {
        return (float) ModelsLicencias::whereIn('estado', ['V', 'X'])->get()->sum(function ($l) {
            $monto = (float) $l->monto;

            return match ($l->periodicidad) {
                'M' => $monto,
                'A' => $monto / 12,
                default => $monto * 30 / max(1, (int) $l->fecha_inicio?->diffInDays($l->fecha_vencimiento)),
            };
        });
    }

    private function resumenFacturacion(float $mrr): array
    {
        $anio = now()->startOfYear();

        return [
            'cobrado' => (float) LicenciaPago::where('estado', LicenciaPago::PAGADO)->where('fecha_pendiente', '>=', $anio)->sum('monto'),
            'porCobrar' => (float) LicenciaPago::whereIn('estado', [LicenciaPago::PENDIENTE, LicenciaPago::FACTURADO])->where('fecha_pendiente', '>=', $anio)->sum('monto'),
            'anio' => now()->year,
            'mrr' => $mrr,
        ];
    }

    /**
     * Las 5 empresas que más ingresos han generado (suma histórica de sus pagos).
     *
     * @return array<int, array{empresa:string, total:float, porcentaje:int, ancho:int}>
     */
    private function topEmpresas(): array
    {
        $porEmpresa = LicenciaPago::query()
            ->join('licencias', 'licencias.id', '=', 'licencia_pagos.licencia_id')
            ->join('empresas', 'empresas.id', '=', 'licencias.empresa_id')
            ->selectRaw('empresas.id, empresas.nombre_comercial as empresa, SUM(licencia_pagos.monto) as total')
            ->groupBy('empresas.id', 'empresas.nombre_comercial')
            ->orderByDesc('total')
            ->get();

        if ($porEmpresa->isEmpty()) {
            return [];
        }

        $granTotal = max(1.0, (float) $porEmpresa->sum('total'));
        $maximo = max(1.0, (float) $porEmpresa->max('total'));

        return $porEmpresa->take(5)->map(fn($e) => [
            'empresa' => (string) $e->empresa,
            'total' => (float) $e->total,
            'porcentaje' => (int) round($e->total / $granTotal * 100),
            'ancho' => max(3, (int) round($e->total / $maximo * 100)),
        ])->all();
    }

    /** Ingreso promedio por empresa, ingreso por usuario/mes y aviso de concentración. */
    private function metricasTop(float $mrr, $uso): array
    {
        $porEmpresa = LicenciaPago::query()
            ->join('licencias', 'licencias.id', '=', 'licencia_pagos.licencia_id')
            ->selectRaw('licencias.empresa_id, SUM(licencia_pagos.monto) as total')
            ->groupBy('licencias.empresa_id')
            ->orderByDesc('total')
            ->pluck('total');

        $empresas = $porEmpresa->count();
        $total = (float) $porEmpresa->sum();
        $contratados = (int) $uso->sum('usuarios_contratados');

        // Aviso si las 3 primeras (o menos) suman el 80% o más de lo facturado.
        $top = min(3, $empresas);
        $parteTop = $total > 0 ? (int) round($porEmpresa->take($top)->sum() * 100 / $total) : 0;

        return [
            'promedio' => $empresas > 0 ? $total / $empresas : 0.0,
            'porUsuario' => $contratados > 0 ? $mrr / $contratados : 0.0,
            'concentracion' => $empresas > 0 && $parteTop >= 80
                ? ($top === 1 ? '1 empresa genera' : "{$top} empresas generan") . " el {$parteTop}% de los ingresos"
                : null,
        ];
    }

    // ==================================================================
    //  Agenda y actividad
    // ==================================================================

    /**
     * Próximos 30 días: vencimientos de licencias (con el monto de la
     * renovación) y fin de prueba de las demos, por fecha.
     *
     * @return array<int, array{fecha:CarbonInterface, titulo:string, detalle:string, chip:string, tono:string}>
     */
    private function agenda(bool $verLicencias, bool $verEmpresas, bool $verMontos): array
    {
        $items = collect();
        $periodos = ['M' => 'mensual', 'A' => 'anual'];

        if ($verLicencias) {
            ModelsLicencias::with('empresa:id,nombre_comercial')
                ->whereIn('estado', ['V', 'X'])
                ->whereRaw('DATEDIFF(fecha_vencimiento, CURDATE()) BETWEEN 0 AND 30')
                ->orderBy('fecha_vencimiento')
                ->limit(8)
                ->get()
                ->each(function ($l) use ($items, $verMontos, $periodos) {
                    $dias = $this->diasHasta($l->fecha_vencimiento);
                    $items->push([
                        'fecha' => $l->fecha_vencimiento,
                        'titulo' => ($l->empresa?->nombre_comercial ?? '—') . " · {$l->codigo_licencia} vence",
                        'detalle' => 'Renovación ' . ($periodos[$l->periodicidad] ?? 'personalizada')
                            . ($verMontos ? ' · $' . number_format((float) $l->monto, 2) : ''),
                        'chip' => $this->textoDias($dias, ''),
                        'tono' => $dias <= 7 ? 'rojo' : ($dias <= 15 ? 'ambar' : 'verde'),
                    ]);
                });
        }

        if ($verEmpresas) {
            Empresa::whereNotNull('trial_ends_at')
                ->whereBetween('trial_ends_at', [now()->startOfDay(), now()->addDays(30)->endOfDay()])
                ->orderBy('trial_ends_at')
                ->limit(5)
                ->get()
                ->each(function ($e) use ($items) {
                    $dias = $this->diasHasta($e->trial_ends_at);
                    $items->push([
                        'fecha' => $e->trial_ends_at,
                        'titulo' => "{$e->nombre_comercial} · fin de la demo",
                        'detalle' => "Cuenta demo {$e->cod}",
                        'chip' => $this->textoDias($dias, ''),
                        'tono' => 'violeta',
                    ]);
                });
        }

        return $items->sortBy(fn($i) => $i['fecha']->timestamp)->take(8)->values()->all();
    }

    /**
     * Últimos movimientos: pagos registrados, facturados y cobrados, y
     * licencias creadas. Se toman los 6 más recientes de todo.
     *
     * @return array<int, array{fecha:CarbonInterface, color:string, html:string, detalle:string}>
     */
    private function actividad(bool $verLicencias, bool $verPagos, bool $verMontos): array
    {
        $items = collect();
        $e = fn($t) => e((string) $t);
        $dinero = fn($n) => $verMontos ? ' · $' . number_format((float) $n, 2) : '';

        if ($verPagos) {
            $pagos = LicenciaPago::with(['licencia.empresa:id,nombre_comercial', 'registradoPor:id,name', 'facturadoPor:id,name', 'pagadoPor:id,name'])
                ->orderByDesc(DB::raw('GREATEST(COALESCE(fecha_pagado, fecha_pendiente), COALESCE(fecha_facturado, fecha_pendiente), fecha_pendiente)'))
                ->limit(6)
                ->get();

            foreach ($pagos as $p) {
                $empresa = $p->licencia?->empresa?->nombre_comercial ?? '—';
                $eventos = [
                    [$p->fecha_pendiente, '#fbbf24', 'registrado', $p->registradoPor?->name],
                    [$p->fecha_facturado, '#60a5fa', 'facturado', $p->facturadoPor?->name],
                    [$p->fecha_pagado, '#22c55e', 'marcado como pagado', $p->pagadoPor?->name],
                ];
                foreach ($eventos as [$fecha, $color, $verbo, $quien]) {
                    if ($fecha) {
                        $items->push([
                            'fecha' => $fecha,
                            'color' => $color,
                            'html' => "Pago <b>{$e($p->codigo)}</b> {$verbo}",
                            'detalle' => $empresa . $dinero($p->monto) . ($quien ? " · por {$quien}" : ''),
                        ]);
                    }
                }
            }
        }

        if ($verLicencias) {
            ModelsLicencias::with(['empresa:id,nombre_comercial', 'plan:id,nombre'])
                ->withSum('detalleUsuarios as usuarios_contratados', 'cantidad')
                ->latest('created_at')
                ->limit(6)
                ->get()
                ->each(function ($l) use ($items, $e) {
                    if (! $l->created_at) {
                        return;
                    }
                    $usuarios = (int) $l->usuarios_contratados;
                    $items->push([
                        'fecha' => $l->created_at,
                        'color' => '#1e2f5c',
                        'html' => "Licencia <b>{$e($l->codigo_licencia)}</b> creada",
                        'detalle' => ($l->empresa?->nombre_comercial ?? '—') . ' · plan ' . ($l->plan?->nombre ?? '—')
                            . " · {$usuarios} " . ($usuarios === 1 ? 'usuario' : 'usuarios'),
                    ]);
                });
        }

        return $items->sortByDesc(fn($i) => $i['fecha']->timestamp)->take(6)->values()->all();
    }

    // ==================================================================
    //  Ayudas
    // ==================================================================

    private function diasHasta(CarbonInterface $fecha): int
    {
        return (int) now()->startOfDay()->diff($fecha->copy()->startOfDay())->format('%r%a');
    }

    /** "vence hoy", "vence mañana", "vence en 5 días", "hace 3 días"... */
    private function textoDias(int $dias, string $verbo): string
    {
        $v = $verbo !== '' ? "{$verbo} " : '';

        return match (true) {
            $dias < -1 => 'hace ' . abs($dias) . ' días',
            $dias === -1 => 'ayer',
            $dias === 0 => "{$v}hoy",
            $dias === 1 => "{$v}mañana",
            default => "{$v}en {$dias} días",
        };
    }
}

