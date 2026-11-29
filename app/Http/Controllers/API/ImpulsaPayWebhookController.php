<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Apartado;
use Illuminate\Http\Request;

class ImpulsaPayWebhookController extends Controller
{
    public function handle(Request $r)
    {
        $secret = (string) config('services.impulsapay.webhook_secret');
        $esperada = hash_hmac('sha256', $r->getContent(), $secret);

        if ($secret === '' || !hash_equals($esperada, (string) $r->header('X-Signature'))) {
            abort(401);
        }

        $apartado = Apartado::where('impulsapay_pedido_id', (int) $r->input('pedido_id'))->first();
        if ($apartado) {
            app(OpheliaTiendaController::class)->sincronizarPagoImpulsaPay($apartado);
        }

        return response()->json(['success' => true]);
    }
}