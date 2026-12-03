<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OpheliaHomeController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $empresaId = $user->id_empresa;

            // Cliente vinculado a este usuario
            $cliente = DB::table('clientes')
                ->where('id_usuario', $user->id_usuario)
                ->where('id_empresa', $empresaId)
                ->first();

            if (!$cliente) {
                return response()->json(['success' => false, 'message' => 'Cliente no encontrado'], 404);
            }

            $clienteId = $cliente->id_cliente;

            // Empeños del cliente con el nombre de la prenda (un solo query, sin N+1)
            $empenos = DB::table('empeno')
                ->leftJoin('prendas', 'prendas.id_prenda', '=', 'empeno.id_prenda')
                ->where('empeno.id_cliente', $clienteId)
                ->where('empeno.id_empresa', $empresaId)
                ->select('empeno.*', 'prendas.descripcion as prenda_nombre')
                ->get();

            $hoy = now()->startOfDay();

            // Solo cuentan los empeños que todavía tienen deuda
            $vigentes = $empenos->whereIn('estado', ['activo', 'vencido']);

            $activos  = $empenos->where('estado', 'activo')->count();
            $vencidos = $empenos->where('estado', 'vencido')->count();

            // Pagos de los empeños vigentes
            $pagos = DB::table('pagos')
                ->whereIn('id_empeno', $vigentes->pluck('id_empeno'))
                ->select('id_empeno', DB::raw('SUM(monto_total) as total_pagado'))
                ->groupBy('id_empeno')
                ->get()
                ->keyBy('id_empeno');

            $capitalTotal   = 0;
            $interesesTotal = 0;
            $pagadoTotal    = 0;
            $proximosVencer = [];

            foreach ($vigentes as $empeno) {
                $capitalTotal   += $empeno->monto_prestado;
                $interesesTotal += $empeno->intereses ?? 0;
                $pagadoTotal    += $pagos->get($empeno->id_empeno)->total_pagado ?? 0;

                // Próximos a vencer: activos que vencen en los próximos 7 días (incluye hoy)
                if ($empeno->estado === 'activo' && $empeno->fecha_vencimiento) {
                    $dias = (int) $hoy->diffInDays(
                        Carbon::parse($empeno->fecha_vencimiento)->startOfDay(),
                        false
                    );

                    if ($dias >= 0 && $dias <= 7) {
                        $proximosVencer[] = [
                            'id'               => $empeno->id_empeno,
                            'nombre'           => $empeno->prenda_nombre ?? 'Sin nombre',
                            'fechaVencimiento' => date('d/m/Y', strtotime($empeno->fecha_vencimiento)),
                            'diasRestantes'    => $dias, // número; el front lo formatea
                        ];
                    }
                }
            }

            // Una sola definición de saldo para todo el dashboard
            $totalPendiente = max(0, $capitalTotal + $interesesTotal - $pagadoTotal);

            // Texto del próximo vencimiento (se calcula con números)
            $menorDias = count($proximosVencer)
                ? min(array_column($proximosVencer, 'diasRestantes'))
                : null;

            $proximoVencimiento = $menorDias === null
                ? 'Sin vencimientos'
                : ($menorDias === 0 ? 'Hoy' : ($menorDias === 1 ? 'Mañana' : "En $menorDias días"));

            // Actividad reciente (con fecha cruda para ordenar bien)
            $actividadReciente = [];

            $pagosRecientes = DB::table('pagos')
                ->join('empeno', 'empeno.id_empeno', '=', 'pagos.id_empeno')
                ->leftJoin('prendas', 'prendas.id_prenda', '=', 'empeno.id_prenda')
                ->where('empeno.id_cliente', $clienteId)
                ->where('empeno.id_empresa', $empresaId)
                ->orderBy('pagos.fecha_pago', 'desc')
                ->limit(5)
                ->select('pagos.*', 'prendas.descripcion as prenda_nombre')
                ->get();

            foreach ($pagosRecientes as $pago) {
                $actividadReciente[] = [
                    'id'      => 'pago_' . $pago->id_pago,
                    'tipo'    => 'pago',
                    'titulo'  => 'Pago realizado',
                    'detalle' => ($pago->prenda_nombre ?? 'Sin nombre') . ' - $'
                        . number_format($pago->monto_total, 2) . ' • '
                        . date('d/m/Y', strtotime($pago->fecha_pago)),
                    'fecha'   => $pago->fecha_pago,
                ];
            }

            foreach ($empenos->sortByDesc('fecha_empeno')->take(3) as $e) {
                $actividadReciente[] = [
                    'id'      => 'nuevo_' . $e->id_empeno,
                    'tipo'    => 'nuevo',
                    'titulo'  => 'Nuevo empeño',
                    'detalle' => ($e->prenda_nombre ?? 'Sin nombre') . ' - $'
                        . number_format($e->monto_prestado, 2) . ' • '
                        . date('d/m/Y', strtotime($e->fecha_empeno)),
                    'fecha'   => $e->fecha_empeno,
                ];
            }

            usort($actividadReciente, fn($a, $b) => strtotime($b['fecha']) <=> strtotime($a['fecha']));
            $actividadReciente = array_slice($actividadReciente, 0, 5);

            return response()->json([
                'success' => true,
                'data' => [
                    'resumen' => [
                        'activos'            => (string) $activos,
                        'vencidos'           => (string) $vencidos,
                        'totalPendiente'     => '$' . number_format($totalPendiente, 2),
                        'proximoVencimiento' => $proximoVencimiento,
                    ],
                    'proximosVencer' => $proximosVencer,
                    'deuda' => [
                        'capital'   => '$' . number_format($capitalTotal, 2),
                        'intereses' => '$' . number_format($interesesTotal, 2),
                        'total'     => '$' . number_format($totalPendiente, 2), // ya descuenta pagos
                    ],
                    'actividadReciente' => $actividadReciente,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al cargar dashboard del cliente',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}