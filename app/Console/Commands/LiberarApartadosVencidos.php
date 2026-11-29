<?php

namespace App\Console\Commands;

use App\Http\Controllers\API\OpheliaTiendaController;
use App\Models\Apartado;
use App\Models\Prenda;
use App\Models\ProductoTienda;
use App\Services\ImpulsaPayService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LiberarApartadosVencidos extends Command
{
    protected $signature = 'apartados:liberar-vencidos {--minutos=30}';
    protected $description = 'Confirma pagos de ImpulsaPay y libera apartados sin pagar';

    public function handle(): int
    {
        $limite = now()->subMinutes((int) $this->option('minutos'));

        $pendientes = Apartado::where('estado', 'activo')
            ->where('stripe_payment_status', 'pendiente')
            ->where('metodo_pago', 'impulsapay')
            ->get();

        $confirmados = 0;
        $liberados = 0;

        foreach ($pendientes as $a) {
            // 1) Preguntar a ImpulsaPay
            if ($a->impulsapay_pedido_id) {
                try {
                    $estado = app(ImpulsaPayService::class)->estado((int) $a->impulsapay_pedido_id);
                } catch (\Throwable $e) {
                    Log::warning('Apartados: no se pudo consultar ImpulsaPay: ' . $e->getMessage());
                    continue; // ante la duda, no tocar
                }

                if (($estado['status'] ?? null) === 'pagado') {
                    app(OpheliaTiendaController::class)->sincronizarPagoImpulsaPay($a);
                    $confirmados++;
                    continue;
                }
            }

            // 2) Si es reciente, esperar
            if (Carbon::parse($a->fecha_apartado)->gt($limite)) {
                continue;
            }

            // 3) Viejo y sin pagar: cancelar y liberar
            DB::transaction(function () use ($a, &$liberados) {
                $fresco = Apartado::where('id_apartado', $a->id_apartado)->lockForUpdate()->first();
                if (!$fresco || $fresco->stripe_payment_status !== 'pendiente') {
                    return;
                }

                $fresco->update(['stripe_payment_status' => 'fallido', 'estado' => 'cancelado']);

                $hayOtro = Apartado::where('id_producto', $fresco->id_producto)
                    ->where('estado', 'activo')
                    ->whereIn('stripe_payment_status', ['pendiente', 'pagado'])
                    ->exists();

                if (!$hayOtro) {
                    $producto = ProductoTienda::where('id_producto', $fresco->id_producto)->first();
                    if ($producto) {
                        $producto->visible = 1;
                        $producto->save();
                        if ($producto->id_prenda) {
                            Prenda::where('id_prenda', $producto->id_prenda)->update(['estado' => 'Disponible']);
                        }
                    }
                }
                $liberados++;
            });
        }

        $this->info("Confirmados: {$confirmados} | Liberados: {$liberados}");
        return self::SUCCESS;
    }
}