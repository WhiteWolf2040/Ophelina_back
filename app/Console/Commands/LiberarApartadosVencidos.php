<?php

namespace App\Console\Commands;

use App\Models\Apartado;
use App\Models\Prenda;
use App\Models\ProductoTienda;
use App\Services\ImpulsaPayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LiberarApartadosVencidos extends Command
{
    protected $signature = 'apartados:liberar-vencidos {--minutos=30}';
    protected $description = 'Cancela apartados de ImpulsaPay sin pagar y vuelve a mostrar el producto';

    public function handle(): int
    {
        $limite = now()->subMinutes((int) $this->option('minutos'));

        $pendientes = Apartado::where('estado', 'activo')
            ->where('stripe_payment_status', 'pendiente')
            ->where('metodo_pago', 'impulsapay')
            ->where('fecha_apartado', '<', $limite)
            ->get();

        $liberados = 0;

        foreach ($pendientes as $a) {
            // Si ImpulsaPay dice que ya se pagó, no se cancela
            // (se marcará pagado cuando el cliente abra "Mis apartados")
            if ($a->impulsapay_pedido_id) {
                try {
                    $estado = app(ImpulsaPayService::class)->estado((int) $a->impulsapay_pedido_id);
                    if (($estado['status'] ?? null) === 'pagado') {
                        continue;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Liberar apartados: no se pudo consultar ImpulsaPay: ' . $e->getMessage());
                    continue; // ante la duda, no cancelar
                }
            }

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

        $this->info("Apartados liberados: {$liberados}");
        return self::SUCCESS;
    }
}