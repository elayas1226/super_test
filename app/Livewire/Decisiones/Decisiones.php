<?php

namespace App\Livewire\Decisiones;

use App\Exports\DecisionesExport;
use App\Models\Licencias\Licencias;
use App\Services\PdfEjecutivo;
use App\Support\Paises;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reportes para TOMAR DECISIONES (a diferencia de "Reportes", que solo lista
 * lo facturado).
 *
 * Todos los reportes devuelven la MISMA estructura (armarReporte), así que una
 * sola vista pinta KPIs + gráfico + tabla, y el mismo arreglo alimenta el
 * Excel y el PDF. Ningún resultado es propiedad pública: se calcula en
 * render() y no viaja al navegador (solo viajan los filtros).
 *
 * Reglas de negocio usadas (también se muestran en pantalla como "nota"):
 *  - Sin reporte de vendedores: hoy todas las licencias las registra una sola persona.
 *  - Ingresos: por licencia_pagos.fecha_pendiente (fecha de registro). Los anulados no cuentan.
 *  - Renovación: pago con fecha_vencimiento_anterior; venta inicial: sin ella.
 *  - Retenida: renovada por pago, o reemplazada por otra licencia
 *    (reemplaza_a_licencia_id). Perdida: Vencida/Cancelada sin ninguna de las dos.
 */
class Decisiones extends Component
{
    public const TABS = [
        'riesgo' => ['Renovaciones en riesgo', 'exclamation-triangle', false],
        'retencion' => ['Retención', 'arrow-path', false],
        'mensual' => ['Ingresos por mes', 'banknotes', true],
    ];

    private const COLORES = ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#f43f5e', '#14b8a6', '#64748b', '#ec4899'];

    #[Url(as: 'tab')]
    public string $tab = 'riesgo';

    public string $desde = '';

    public string $hasta = '';

    /** Solo para "Ingresos por mes": mes inicial y final en formato Y-m. */
    public string $mesDesde = '';

    public string $mesHasta = '';

    /** Solo para "Renovaciones en riesgo": cuántos días hacia adelante mirar. */
    public int $horizonte = 30;

    public function mount(): void
    {
        Gate::authorize('beta.decisiones.index');

        $this->desde = now()->startOfMonth()->subMonths(5)->format('Y-m-d');
        $this->hasta = now()->format('Y-m-d');
        $this->mesHasta = now()->format('Y-m');
        $this->mesDesde = now()->startOfMonth()->subMonthsNoOverflow(6)->format('Y-m');
    }

    protected function rules(): array
    {
        return [
            'tab' => ['required', 'in:'.implode(',', array_keys(self::TABS))],
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
            'horizonte' => ['required', 'in:15,30,60,90'],
            'mesDesde' => ['required', 'date_format:Y-m'],
            'mesHasta' => ['required', 'date_format:Y-m', 'after_or_equal:mesDesde'],
        ];
    }

    public function updated($property): void
    {
        $this->validateOnly($property);
    }

    public function cambiarTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabsPermitidos())) {
            $this->tab = $tab;
        }
    }

    /** Pestañas visibles para este usuario (las de dinero exigen beta.reportes.montos). */
    private function tabsPermitidos(): array
    {
        $montos = Gate::allows('beta.reportes.montos');

        return array_filter(self::TABS, fn ($t) => ! $t[2] || $montos);
    }

    /**
     * Rango efectivo. Si el usuario escribió algo inválido, se usa el valor por
     * defecto para no romper las consultas (el error se muestra en el campo).
     * Máximo 36 meses.
     *
     * @return array{0:CarbonInterface,1:CarbonInterface}
     */
    private function rango(): array
    {
        try {
            $d = Carbon::parse($this->desde)->startOfDay();
            $h = Carbon::parse($this->hasta)->endOfDay();
        } catch (\Throwable) {
            $d = now()->startOfMonth()->subMonths(5)->startOfDay();
            $h = now()->endOfDay();
        }

        if ($h->lt($d)) {
            $h = $d->copy()->endOfDay();
        }

        if ($d->diffInMonths($h) > 36) {
            $d = $h->copy()->subMonths(36)->startOfMonth()->startOfDay();
        }

        return [$d, $h];
    }

    /** @return array<int, string> claves 'Y-m' de cada mes del rango */
    private function meses(CarbonInterface $d, CarbonInterface $h): array
    {
        $meses = [];
        $m = $d->copy()->startOfMonth();

        while ($m->lte($h)) {
            $meses[] = $m->format('Y-m');
            $m = $m->addMonth(); // ojo: con fechas inmutables addMonth() devuelve una copia
        }

        return $meses;
    }

    private function etiquetaMes(string $ym): string
    {
        return Carbon::createFromFormat('Y-m-d', $ym.'-01')->translatedFormat('M Y');
    }

    // =====================================================================
    // Formato (lo usan la vista, el PDF y los KPIs)
    // =====================================================================

    public static function fmt(mixed $valor, string $tipo): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }

        return match ($tipo) {
            'dinero' => '$'.number_format((float) $valor, 2),
            'pct' => number_format((float) $valor, 1).' %',
            'num' => number_format((float) $valor, 0),
            'badge' => (string) ($valor['texto'] ?? ''),
            default => (string) $valor,
        };
    }

    // =====================================================================
    // Armado general
    // =====================================================================

    /**
     * @return array{
     *   titulo:string, nota:string,
     *   kpis:array<int, array{etiqueta:string, valor:string, tono:string, icono:string, dinero:bool}>,
     *   grafico:?array, columnas:array<int, array{k:string, etiqueta:string, tipo:string, dinero:bool}>,
     *   filas:array<int, array<string, mixed>>
     * }
     */
    private function armarReporte(): array
    {
        $tabs = $this->tabsPermitidos();
        $tab = array_key_exists($this->tab, $tabs) ? $this->tab : array_key_first($tabs);
        $m = Gate::allows('beta.reportes.montos');
        [$d, $h] = $this->rango();

        $rep = match ($tab) {
            'riesgo' => $this->repRiesgo($m),
            'retencion' => $this->repRetencion($m, $d, $h),
            'mensual' => $this->repMensual(),
        };

        // Lo que es dinero se quita por completo si no tiene beta.reportes.montos.
        if (! $m) {
            $rep['kpis'] = array_values(array_filter($rep['kpis'], fn ($k) => ! $k['dinero']));
            $rep['columnas'] = array_values(array_filter($rep['columnas'], fn ($c) => ! $c['dinero']));
        }

        $rep['tab'] = $tab;

        return $rep;
    }

    private function kpi(string $etiqueta, mixed $valor, string $tipo, string $tono, string $icono, bool $dinero = false): array
    {
        return [
            'etiqueta' => $etiqueta,
            'valor' => self::fmt($valor, $tipo),
            'tono' => $tono,
            'icono' => $icono,
            'dinero' => $dinero,
        ];
    }

    /**
     * @param  bool  $movil  false = la columna se oculta en pantallas chicas (solo en pantalla; Excel y PDF la traen)
     * @return array{k:string, etiqueta:string, tipo:string, dinero:bool, movil:bool}
     */
    private function col(string $k, string $etiqueta, string $tipo = 'texto', bool $dinero = false, bool $movil = true): array
    {
        return ['k' => $k, 'etiqueta' => $etiqueta, 'tipo' => $tipo, 'dinero' => $dinero, 'movil' => $movil];
    }

    private function pct(float|int $parte, float|int $total): ?float
    {
        return $total > 0 ? round($parte / $total * 100, 1) : null;
    }

    private function diasHasta(CarbonInterface $fecha): int
    {
        return (int) now()->startOfDay()->diff($fecha->copy()->startOfDay())->format('%r%a');
    }

    // =====================================================================
    // 1. Renovaciones en riesgo
    // =====================================================================

    private function repRiesgo(bool $m): array
    {
        $hoy = now()->startOfDay();

        $reemplazadas = Licencias::query()
            ->whereNotNull('reemplaza_a_licencia_id')
            ->select('reemplaza_a_licencia_id');

        $licencias = Licencias::with(['empresa:id,nombre_comercial,pais', 'plan:id,nombre'])
            ->withCount(['pagos as renovaciones' => fn ($q) => $q->whereNotNull('fecha_vencimiento_anterior')])
            ->withSum('detalleUsuarios as usuarios', 'cantidad')
            ->where(function ($q) use ($hoy, $reemplazadas) {
                // Vigentes / por vencer que vencen dentro del horizonte...
                $q->where(fn ($w) => $w->whereIn('estado', ['V', 'X'])
                    ->whereDate('fecha_vencimiento', '<=', $hoy->copy()->addDays($this->horizonte)))
                    // ...y vencidas en los últimos 30 días que nadie renovó ni reemplazó.
                    ->orWhere(fn ($w) => $w->where('estado', 'N')
                        ->whereDate('fecha_vencimiento', '>=', $hoy->copy()->subDays(30))
                        ->whereNotIn('id', $reemplazadas));
            })
            ->orderBy('fecha_vencimiento')
            ->get();

        $cubos = ['Vencidas' => 0, '0–7 días' => 0, '8–15 días' => 0, '16–30 días' => 0, '31–60 días' => 0, '61–90 días' => 0];
        $alto = 0;
        $vencidas = 0;
        $monto = 0.0;
        $filas = [];

        foreach ($licencias as $l) {
            $dias = $this->diasHasta($l->fecha_vencimiento);
            $nunca = (int) $l->renovaciones === 0;

            [$nivel, $color] = match (true) {
                $l->estado === 'N' => ['Alto', 'red'],
                $dias <= 7 && $nunca => ['Alto', 'red'],
                $dias <= 15 || $nunca => ['Medio', 'amber'],
                default => ['Bajo', 'green'],
            };

            $cubo = match (true) {
                $dias < 0 => 'Vencidas',
                $dias <= 7 => '0–7 días',
                $dias <= 15 => '8–15 días',
                $dias <= 30 => '16–30 días',
                $dias <= 60 => '31–60 días',
                default => '61–90 días',
            };
            $cubos[$cubo]++;

            $alto += $nivel === 'Alto' ? 1 : 0;
            $vencidas += $l->estado === 'N' ? 1 : 0;
            $monto += (float) $l->monto;

            $filas[] = [
                'empresa' => $l->empresa?->nombre_comercial ?? '—',
                'pais' => Paises::nombre($l->empresa?->pais),
                'codigo' => (string) $l->codigo_licencia,
                'plan' => $l->plan?->nombre ?? '—',
                'vence' => $l->fecha_vencimiento->format('d/m/Y'),
                'dias' => $dias,
                'usuarios' => (int) $l->usuarios,
                'renovaciones' => (int) $l->renovaciones,
                'monto' => (float) $l->monto,
                'riesgo' => ['texto' => $nivel, 'color' => $color],
            ];
        }

        // Más urgentes primero: Alto, Medio, Bajo y, dentro de cada nivel, por días.
        $orden = ['Alto' => 0, 'Medio' => 1, 'Bajo' => 2];
        usort($filas, fn ($a, $b) => [$orden[$a['riesgo']['texto']], $a['dias']] <=> [$orden[$b['riesgo']['texto']], $b['dias']]);

        return [
            'titulo' => 'Renovaciones en riesgo',
            'nota' => 'Riesgo ALTO: ya venció, o vence en 7 días o menos y nunca renovó. MEDIO: vence en 15 días o menos, o nunca renovó. BAJO: el resto. Se incluyen vencidas de los últimos 30 días que nadie renovó ni reemplazó.',
            'kpis' => [
                $this->kpi('Riesgo alto', $alto, 'num', 'rosa', 'exclamation-triangle'),
                $this->kpi("Vencen en {$this->horizonte} días", count($filas) - $vencidas, 'num', 'ambar', 'clock'),
                $this->kpi('Vencidas sin renovar', $vencidas, 'num', 'rosa', 'x-circle'),
                $this->kpi('Monto en juego', $monto, 'dinero', 'neutro', 'banknotes', true),
            ],
            'grafico' => [
                'tipo' => 'bar',
                'titulo' => 'Licencias por tiempo restante',
                'etiquetas' => array_keys($cubos),
                'series' => [['nombre' => 'Licencias', 'valores' => array_values($cubos), 'color' => ['#f43f5e', '#f59e0b', '#f59e0b', '#3b82f6', '#3b82f6', '#10b981']]],
                'formato' => 'num',
                'apilado' => false,
            ],
            'columnas' => [
                $this->col('empresa', 'Empresa'),
                $this->col('pais', 'País', movil: false),
                $this->col('codigo', 'Licencia'),
                $this->col('plan', 'Plan'),
                $this->col('vence', 'Vence'),
                $this->col('dias', 'Días', 'num'),
                $this->col('usuarios', 'Usuarios', 'num', movil: false),
                $this->col('renovaciones', 'Renov. previas', 'num', movil: false),
                $this->col('monto', 'Monto', 'dinero', true),
                $this->col('riesgo', 'Riesgo', 'badge'),
            ],
            'filas' => $filas,
        ];
    }

    // =====================================================================
    // 2. Retención y renovaciones
    // =====================================================================

    private function repRetencion(bool $m, CarbonInterface $d, CarbonInterface $h): array
    {
        $ini = $d->format('Y-m-d');
        $fin = $h->format('Y-m-d');

        // Renovadas: pagos cuyo vencimiento anterior cayó en el rango (la fecha en que "tocaba" renovar).
        $renovadas = DB::table('licencia_pagos')
            ->where('estado', '!=', 'X') // los anulados no cuentan
            ->whereNotNull('fecha_vencimiento_anterior')
            ->whereBetween('fecha_vencimiento_anterior', [$ini, $fin])
            ->selectRaw("DATE_FORMAT(fecha_vencimiento_anterior, '%Y-%m') as mes, COUNT(*) as n")
            ->groupBy('mes')->pluck('n', 'mes');

        // Reemplazadas: la licencia vieja se cambió por otra (cambio de plan, por ejemplo).
        $reemplazadas = DB::table('licencias as nueva')
            ->join('licencias as vieja', 'vieja.id', '=', 'nueva.reemplaza_a_licencia_id')
            ->whereBetween('vieja.fecha_vencimiento', [$ini, $fin])
            ->selectRaw("DATE_FORMAT(vieja.fecha_vencimiento, '%Y-%m') as mes, COUNT(*) as n")
            ->groupBy('mes')->pluck('n', 'mes');

        // Perdidas: Vencida o Cancelada, sin reemplazo.
        $perdidas = DB::table('licencias')
            ->whereIn('estado', ['N', 'C'])
            ->whereBetween('fecha_vencimiento', [$ini, $fin])
            ->whereNotIn('id', fn ($q) => $q->from('licencias')->whereNotNull('reemplaza_a_licencia_id')->select('reemplaza_a_licencia_id'))
            ->selectRaw("DATE_FORMAT(fecha_vencimiento, '%Y-%m') as mes, COUNT(*) as n")
            ->groupBy('mes')->pluck('n', 'mes');

        $ingresoRenov = (float) DB::table('licencia_pagos')
            ->where('estado', '!=', 'X') // los anulados no cuentan
            ->whereNotNull('fecha_vencimiento_anterior')
            ->whereBetween('fecha_pendiente', [$d->format('Y-m-d H:i:s'), $h->format('Y-m-d H:i:s')])
            ->sum('monto');

        $filas = [];
        $etq = [];
        $serieOk = [];
        $seriePerd = [];
        $tRen = $tRep = $tPer = 0;

        foreach ($this->meses($d, $h) as $ym) {
            $r = (int) ($renovadas[$ym] ?? 0);
            $e = (int) ($reemplazadas[$ym] ?? 0);
            $p = (int) ($perdidas[$ym] ?? 0);
            $tot = $r + $e + $p;

            $tRen += $r;
            $tRep += $e;
            $tPer += $p;

            $etq[] = $this->etiquetaMes($ym);
            $serieOk[] = $r + $e;
            $seriePerd[] = $p;

            $filas[] = [
                'mes' => $this->etiquetaMes($ym),
                'resueltas' => $tot,
                'renovadas' => $r,
                'reemplazadas' => $e,
                'perdidas' => $p,
                'retencion' => $this->pct($r + $e, $tot),
            ];
        }

        $total = $tRen + $tRep + $tPer;

        return [
            'titulo' => 'Retención y renovaciones',
            'nota' => 'Cada mes cuenta las licencias cuyo vencimiento cayó en ese mes. Retenida = renovada con pago o reemplazada por otra licencia. Perdida = Vencida o Cancelada sin renovar ni reemplazar. Retención = retenidas ÷ (retenidas + perdidas).',
            'kpis' => [
                $this->kpi('Retención del periodo', $this->pct($tRen + $tRep, $total), 'pct', 'neutro', 'arrow-path'),
                $this->kpi('Renovadas', $tRen, 'num', 'neutro', 'check-circle'),
                $this->kpi('Reemplazadas', $tRep, 'num', 'neutro', 'arrows-right-left'),
                $this->kpi('Perdidas', $tPer, 'num', 'rosa', 'x-circle'),
                $this->kpi('Cobrado por renovaciones', $ingresoRenov, 'dinero', 'neutro', 'banknotes', true),
            ],
            'grafico' => [
                'tipo' => 'bar',
                'titulo' => 'Retenidas vs perdidas por mes',
                'etiquetas' => $etq,
                'series' => [
                    ['nombre' => 'Retenidas', 'valores' => $serieOk, 'color' => '#10b981'],
                    ['nombre' => 'Perdidas', 'valores' => $seriePerd, 'color' => '#f43f5e'],
                ],
                'formato' => 'num',
                'apilado' => true,
            ],
            'columnas' => [
                $this->col('mes', 'Mes'),
                $this->col('resueltas', 'Vencían', 'num'),
                $this->col('renovadas', 'Renovadas', 'num'),
                $this->col('reemplazadas', 'Reemplazadas', 'num'),
                $this->col('perdidas', 'Perdidas', 'num'),
                $this->col('retencion', 'Retención', 'pct'),
            ],
            'filas' => $filas,
        ];
    }

    // =====================================================================
    // 3. Ingresos por mes (solo con beta.reportes.montos)
    // =====================================================================

    /**
     * Rango de meses del reporte mensual. Si el valor es inválido se usan los
     * valores por defecto (mes actual y 6 meses atrás). Máximo 36 meses.
     *
     * @return array{0:CarbonInterface,1:CarbonInterface}
     */
    private function rangoMeses(): array
    {
        try {
            $d = Carbon::createFromFormat('Y-m-d', $this->mesDesde.'-01')->startOfMonth()->startOfDay();
            $h = Carbon::createFromFormat('Y-m-d', $this->mesHasta.'-01')->endOfMonth()->endOfDay();
        } catch (\Throwable) {
            $h = now()->endOfMonth()->endOfDay();
            $d = now()->startOfMonth()->subMonthsNoOverflow(6)->startOfDay();
        }

        if ($h->lt($d)) {
            $h = $d->copy()->endOfMonth()->endOfDay();
        }

        if ($d->diffInMonths($h) > 36) {
            $d = $h->copy()->startOfMonth()->subMonthsNoOverflow(35)->startOfDay();
        }

        return [$d, $h];
    }

    /**
     * Meses que se pueden elegir en los filtros: desde el primer pago registrado (o 12 meses atrás si no hay
     * pagos) hasta el mes actual, del más reciente al más antiguo.
     *
     * @return array<string, string> 'Y-m' => 'Noviembre 2026'
     */
    private function opcionesMes(): array
    {
        $primerPago = DB::table('licencia_pagos')->where('estado', '!=', 'X')->min('fecha_pendiente');
        $inicio = $primerPago ? Carbon::parse($primerPago)->startOfMonth() : now()->startOfMonth()->subMonthsNoOverflow(12);
        $inicio = $inicio->min(now()->startOfMonth()->subMonthsNoOverflow(6));

        $opciones = [];
        for ($m = now()->startOfMonth(); $m->gte($inicio); $m = $m->subMonthNoOverflow()) {
            $opciones[$m->format('Y-m')] = Str::ucfirst($m->translatedFormat('F Y'));
        }

        return $opciones;
    }

    private function repMensual(): array
    {
        [$d, $h] = $this->rangoMeses();

        $datos = DB::table('licencia_pagos')
            ->where('estado', '!=', 'X') // los anulados no cuentan
            ->whereBetween('fecha_pendiente', [$d->format('Y-m-d H:i:s'), $h->format('Y-m-d H:i:s')])
            ->selectRaw("DATE_FORMAT(fecha_pendiente, '%Y-%m') as mes, SUM(monto) as total, COUNT(*) as pagos")
            ->groupBy('mes')
            ->get()
            ->keyBy('mes');

        $filas = [];
        $etiquetas = [];
        $valores = [];
        $total = 0.0;
        $pagos = 0;
        $colores = [];
        $anterior = null;
        $mejor = null;
        $totalCerrados = 0.0;
        $mesesCerrados = 0;
        $mesActual = now()->format('Y-m');

        foreach ($this->meses($d, $h) as $ym) {
            $monto = round((float) ($datos[$ym]->total ?? 0), 2);
            $n = (int) ($datos[$ym]->pagos ?? 0);
            // El mes actual todavía no termina: compararlo con un mes completo parecería una caída.
            $enCurso = $ym === $mesActual;

            $total += $monto;
            $pagos += $n;

            if (! $enCurso) {
                $totalCerrados += $monto;
                $mesesCerrados++;
            }

            if ($mejor === null || $monto > $mejor[1]) {
                $mejor = [$ym, $monto];
            }

            $etiquetas[] = $this->etiquetaMes($ym).($enCurso ? ' (en curso)' : '');
            $valores[] = $monto;
            $colores[] = $enCurso ? 'marca-suave' : 'marca';

            $filas[] = [
                'mes' => $this->etiquetaMes($ym).($enCurso ? ' (en curso)' : ''),
                'pagos' => $n,
                'total' => $monto,
                'variacion' => ! $enCurso && $anterior !== null && $anterior > 0 ? round(($monto - $anterior) / $anterior * 100, 1) : null,
            ];

            $anterior = $monto;
        }

        // Promedio solo de meses cerrados; si el rango es únicamente el mes en curso, se usa ese.
        $promedio = $mesesCerrados > 0 ? $totalCerrados / $mesesCerrados : $total;

        return [
            'titulo' => 'Ingresos por mes',
            'nota' => 'Dinero cobrado según la fecha de pago (ventas iniciales y renovaciones). La variación compara cada mes contra el mes anterior. El mes en curso todavía no termina: no tiene variación y no cuenta para el promedio mensual.',
            'kpis' => [
                $this->kpi('Ingresos del periodo', $total, 'dinero', 'neutro', 'banknotes', true),
                $this->kpi('Promedio mensual', $promedio, 'dinero', 'neutro', 'calculator', true),
                $this->kpi('Mejor mes', $mejor && $mejor[1] > 0 ? $this->etiquetaMes($mejor[0]) : null, 'texto', 'neutro', 'trophy', true),
                $this->kpi('Pagos registrados', $pagos, 'num', 'neutro', 'receipt-percent'),
            ],
            'grafico' => [
                'tipo' => 'bar',
                'titulo' => 'Ingresos por mes',
                'etiquetas' => $etiquetas,
                'series' => [['nombre' => 'Ingresos', 'valores' => $valores, 'color' => $colores]],
                'formato' => 'dinero',
                'apilado' => false,
            ],
            'columnas' => [
                $this->col('mes', 'Mes'),
                $this->col('pagos', 'Pagos', 'num'),
                $this->col('total', 'Ingresos', 'dinero', true),
                $this->col('variacion', 'Vs mes anterior', 'pct', true),
            ],
            'filas' => $filas,
        ];
    }

    // =====================================================================
    // Exportar la pestaña actual
    // =====================================================================

    /** @return array{0: array<int,string>, 1: array<int, array<int, mixed>>} */
    private function tablaPlana(array $rep): array
    {
        $headings = array_column($rep['columnas'], 'etiqueta');
        $rows = [];

        foreach ($rep['filas'] as $fila) {
            $rows[] = array_map(function ($c) use ($fila) {
                $v = $fila[$c['k']] ?? null;

                return $c['tipo'] === 'badge' ? ($v['texto'] ?? '') : $v;
            }, $rep['columnas']);
        }

        return [$headings, $rows];
    }

    private function nombreArchivo(array $rep, string $ext): string
    {
        return 'decisiones-'.$rep['tab'].'-'.now()->format('Ymd-His').'.'.$ext;
    }

    public function exportarExcel()
    {
        if (! Gate::allows('beta.reportes.export')) {
            return;
        }

        $rep = $this->armarReporte();
        [$headings, $rows] = $this->tablaPlana($rep);

        return Excel::download(new DecisionesExport($rep['titulo'], $headings, $rows), $this->nombreArchivo($rep, 'xlsx'));
    }

    public function exportarPdf()
    {
        if (! Gate::allows('beta.reportes.export')) {
            return;
        }

        $rep = $this->armarReporte();
        [$d, $h] = $rep['tab'] === 'mensual' ? $this->rangoMeses() : $this->rango();

        $pdf = Pdf::loadView('pdf.decisiones', [
            'rep' => $rep,
            'desde' => $d->format('Y-m-d'),
            'hasta' => $h->format('Y-m-d'),
            'usaRango' => $rep['tab'] === 'retencion',
            'horizonte' => $this->horizonte,
        ])->setPaper('a4', count($rep['columnas']) > 7 ? 'landscape' : 'portrait');

        return PdfEjecutivo::descargar($pdf, $this->nombreArchivo($rep, 'pdf'));
    }

    public function render()
    {
        $tabs = $this->tabsPermitidos();

        return view('livewire.decisiones.decisiones', [
            'tabs' => $tabs,
            'rep' => $this->armarReporte(),
            'usaRango' => $this->tab === 'retencion',
            'opcionesMes' => $this->opcionesMes(),
        ]);
    }
}
