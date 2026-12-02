<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Apartado;
use App\Models\Cliente;
use App\Models\ImagenPrenda;
use App\Models\Prenda;
use App\Models\ProductoTienda;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Stripe;
use App\Services\ImpulsaPayService;
use Illuminate\Support\Facades\DB;

class OpheliaTiendaController extends Controller
{
    /**
     * Listado de productos de la tienda con búsqueda y filtro por categoría
     * GET /api/tienda/productos
     */
    public function getProductos(Request $request)
    {
        try {
            $user = $request->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Usuario no autenticado'], 401);
            }

            $cliente = Cliente::where('id_usuario', $user->id_usuario)->first();
            if (!$cliente) {
                return response()->json(['success' => false, 'message' => 'Cliente no encontrado'], 404);
            }

            $idEmpresa = $cliente->id_empresa;

            $query = ProductoTienda::with('prenda')
                ->where('visible', 1)
                ->whereNull('deleted_at')
                ->where('id_empresa', $idEmpresa);

            if ($request->filled('buscar')) {
                $buscar = $request->buscar;
                $query->where(function ($q) use ($buscar) {
                    $q->where('nombre', 'like', "%{$buscar}%")
                      ->orWhere('descripcion', 'like', "%{$buscar}%")
                      ->orWhereHas('prenda', function ($p) use ($buscar) {
                          $p->where('tipo', 'like', "%{$buscar}%")
                            ->orWhere('descripcion', 'like', "%{$buscar}%")
                            ->orWhere('material', 'like', "%{$buscar}%");
                      });
                });
            }

            if ($request->filled('categoria') && $request->categoria !== 'todas') {
                switch ($request->categoria) {
                    case 'exclusivo':
                        $query->where('destacado', 1);
                        break;
                    case 'electronicos':
                        $query->whereHas('prenda', function ($p) {
                            $p->where('tipo', 'Electrónica');
                        });
                        break;
                    case 'oro':
                    case 'plata':
                        $query->whereHas('prenda', function ($p) use ($request) {
                            $p->where('material', $request->categoria);
                        });
                        break;
                }
            }

            $productos = $query->orderBy('fecha_publicacion', 'desc')->get();

            $imagenesPorPrenda = $this->cargarImagenes(
                $productos->pluck('id_prenda')->filter()->unique()->values()
            );

            $data = $productos->map(function (ProductoTienda $p) use ($imagenesPorPrenda) {
                $precio = (float) $p->precio;
                $descuento = (float) ($p->descuento ?? 0);
                $precioConDescuento = $descuento > 0
                    ? $precio * (1 - $descuento / 100)
                    : $precio;

                return [
                    'id' => $p->id_producto,
                    'nombre' => $p->nombre,
                    'descripcion' => $p->descripcion,
                    'precio' => '$' . number_format($precioConDescuento, 2),
                    'precioOriginal' => '$' . number_format($precio, 2),
                    'precioNumerico' => $precioConDescuento,
                    'descuento' => $descuento,
                    'anticipo' => '$' . number_format($precioConDescuento * 0.5, 2),
                    'anticipoNumerico' => round($precioConDescuento * 0.5, 2),
                    'imagen' => $this->resolverImagenDesdeColeccion($p->id_prenda, $imagenesPorPrenda),
                    'categoria' => $this->obtenerCategoria($p->prenda),
                    'material' => $p->prenda->material ?? null,
                    'exclusivo' => (bool) $p->destacado,
                    'estado_producto' => $p->estado_producto,
                    'stock' => $p->stock,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                'empresa_id' => $idEmpresa
            ]);

        } catch (\Throwable $e) {
            Log::error('Error en OpheliaTiendaController@getProductos: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al cargar productos',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function cargarImagenes($idsPrendas)
    {
        if ($idsPrendas->isEmpty()) {
            return collect();
        }

        return ImagenPrenda::whereIn('id_prenda', $idsPrendas)
            ->orderByDesc('es_principal')
            ->orderBy('orden')
            ->get()
            ->groupBy('id_prenda');
    }

    private function resolverImagenDesdeColeccion($idPrenda, $imagenesPorPrenda)
    {
        if (empty($idPrenda) || !isset($imagenesPorPrenda[$idPrenda])) {
            return null;
        }

        foreach ($imagenesPorPrenda[$idPrenda] as $imagen) {
            $url = $imagen->url_publica;
            if ($url) {
                return $url;
            }
        }

        return null;
    }

    private function agregarParametro(string $urlBase, string $clave, string $valor): string
    {
        $separador = (strpos($urlBase, '?') !== false) ? '&' : '?';
        return $urlBase . $separador . $clave . '=' . urlencode($valor);
    }

    /**
     * Iniciar el apartado de un producto.
     * POST /api/tienda/productos/{id}/apartar
     */
    public function apartar(Request $request, $id)
    {
        try {
            $user = $request->user();

            $cliente = Cliente::where('id_usuario', $user->id_usuario)->first();

            if (!$cliente) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cliente no encontrado',
                ], 404);
            }

            $clienteId = $cliente->id_cliente;

            $producto = ProductoTienda::where('id_producto', $id)
                ->where('visible', 1)
                ->whereNull('deleted_at')
                ->where('id_empresa', $cliente->id_empresa)
                ->first();

            if (!$producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este producto ya no está disponible',
                ], 404);
            }

            $yaApartado = Apartado::where('id_producto', $id)
                ->where('estado', 'activo')
                ->whereIn('stripe_payment_status', ['pendiente', 'pagado'])
                ->exists();

            if ($yaApartado) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este producto ya está apartado',
                ], 409);
            }

            $descuento = (float) ($producto->descuento ?? 0);
            $precioFinal = $descuento > 0
                ? $producto->precio * (1 - $descuento / 100)
                : (float) $producto->precio;

            $montoAnticipo = round($precioFinal * 0.5, 2);

            if (config('services.impulsapay.activo')) {
                return $this->apartarConImpulsaPay($cliente, $producto, $montoAnticipo);
            }

            $successBase = env('STRIPE_TIENDA_SUCCESS_URL', env('STRIPE_SUCCESS_URL'));
            $cancelBase = env('STRIPE_TIENDA_CANCEL_URL', env('STRIPE_CANCEL_URL'));

            if (empty($successBase) || empty($cancelBase)) {
                Log::error('❌ STRIPE_TIENDA_SUCCESS_URL o STRIPE_TIENDA_CANCEL_URL no están configuradas (revisa las env vars en Render y haz un redeploy).');
                return response()->json([
                    'success' => false,
                    'message' => 'Configuración de pago incompleta en el servidor (faltan URLs de Stripe). Contacta al administrador.',
                ], 500);
            }

            $apartado = Apartado::create([
                'id_cliente' => $clienteId,
                'id_producto' => $producto->id_producto,
                'fecha_apartado' => now(),
                'fecha_expiracion' => now()->addDays(3),
                'estado' => 'activo',
                'monto_anticipo' => $montoAnticipo,
                'stripe_payment_status' => 'pendiente',
                'codigo_entrega' => $this->generarCodigoEntrega(),
                'notas' => 'Anticipo del 50% para apartar el producto',
            ]);

            Stripe::setApiKey(env('STRIPE_SECRET'));

            $successUrl = $this->agregarParametro($successBase, 'tipo', 'apartado');
            $cancelUrl = $this->agregarParametro($cancelBase, 'tipo', 'apartado');

            $session = Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'mxn',
                        'product_data' => [
                            'name' => 'Anticipo (50%) - ' . $producto->nombre,
                        ],
                        'unit_amount' => intval(round($montoAnticipo * 100)),
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => [
                    'id_apartado' => $apartado->id_apartado,
                ],
                'customer_email' => $user->correo,
            ]);

            $apartado->stripe_session_id = $session->id;
            $apartado->save();

            $producto->visible = 0;
            $producto->save();

            if ($producto->id_prenda) {
                Prenda::where('id_prenda', $producto->id_prenda)->update([
                    'estado' => 'Apartado',
                ]);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'checkout_url' => $session->url,
                    'id_apartado' => $apartado->id_apartado,
                    'anticipo' => '$' . number_format($montoAnticipo, 2),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Error en OpheliaTiendaController@apartar: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al iniciar el apartado',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Apartado con ImpulsaPay: un solo concepto (anticipo) para que
     * monto == cantidad x precio_centavos.
     */
    private function apartarConImpulsaPay(Cliente $cliente, ProductoTienda $producto, float $montoAnticipo)
    {
        $apartado = Apartado::create([
            'id_cliente'            => $cliente->id_cliente,
            'id_producto'           => $producto->id_producto,
            'fecha_apartado'        => now(),
            'fecha_expiracion'      => now()->addDays(3),
            'estado'                => 'activo',
            'monto_anticipo'        => $montoAnticipo,
            'stripe_payment_status' => 'pendiente',
            'codigo_entrega'        => $this->generarCodigoEntrega(),
            'notas'                 => 'Anticipo del 50% para apartar el producto (ImpulsaPay)',
            'metodo_pago'           => 'impulsapay',
        ]);

        try {
            $ip = app(ImpulsaPayService::class);

            $productos = [[
                'id'              => $producto->id_producto,
                'referencia'      => 'producto-' . $producto->id_producto,
                'nombre'          => 'Anticipo 50% - ' . $producto->nombre,
                'cantidad'        => 1,
                'precio_centavos' => (int) round($montoAnticipo * 100),
            ]];

            $pedido = $ip->crearPedido($montoAnticipo, 'apartado-' . $apartado->id_apartado, $productos);

            $pedidoId = (int) ($pedido['pedido_id'] ?? 0);
            if (!$pedidoId) {
                throw new \RuntimeException('ImpulsaPay no devolvió pedido_id');
            }

            $apartado->update(['impulsapay_pedido_id' => $pedidoId]);

            $pago = $ip->crearPago($pedidoId, config('services.impulsapay.return_url'));
            $checkoutUrl = $pago['checkout_url']
                ?? ('https://fluxpay-frontend-dun.vercel.app/pagar-pedido-externo?pedido_id=' . $pedidoId);
        } catch (\Throwable $e) {
            Log::error('Error ImpulsaPay en apartar: ' . $e->getMessage());
            $apartado->update(['stripe_payment_status' => 'fallido', 'estado' => 'cancelado']);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo iniciar el pago. Intenta de nuevo en unos minutos.',
            ], 502);
        }

        // Solo si el cobro se creó bien, se oculta el producto
        $producto->visible = 0;
        $producto->save();

        if ($producto->id_prenda) {
            Prenda::where('id_prenda', $producto->id_prenda)->update(['estado' => 'Apartado']);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'checkout_url' => $checkoutUrl,
                'id_apartado'  => $apartado->id_apartado,
                'anticipo'     => '$' . number_format($montoAnticipo, 2),
            ],
        ]);
    }

    /**
     * Consulta a ImpulsaPay y, si el pago está confirmado y coincide con lo
     * esperado, marca el apartado como pagado. Seguro de llamar varias veces.
     */
    public function sincronizarPagoImpulsaPay(Apartado $apartado): void
    {
        if ($apartado->metodo_pago !== 'impulsapay'
            || !$apartado->impulsapay_pedido_id
            || $apartado->stripe_payment_status !== 'pendiente') {
            return;
        }

        try {
            $estado = app(ImpulsaPayService::class)->estado((int) $apartado->impulsapay_pedido_id);
        } catch (\Throwable $e) {
            Log::warning('No se pudo consultar ImpulsaPay: ' . $e->getMessage());
            return;
        }

        if (($estado['status'] ?? null) !== 'pagado') {
            return;
        }

        $refEsperada = 'apartado-' . $apartado->id_apartado;
        $montoOk = abs((float) ($estado['monto'] ?? 0) - (float) $apartado->monto_anticipo) < 0.01;

        if (($estado['referencia_externa'] ?? null) !== $refEsperada || !$montoOk) {
            Log::error('ImpulsaPay: pago no coincide con el apartado', [
                'id_apartado' => $apartado->id_apartado,
                'respuesta'   => $estado,
            ]);
            return;
        }

        DB::transaction(function () use ($apartado) {
            $a = Apartado::where('id_apartado', $apartado->id_apartado)->lockForUpdate()->first();
            if ($a && $a->stripe_payment_status === 'pendiente') {
                $a->update(['stripe_payment_status' => 'pagado']);
                Log::info('Apartado pagado vía ImpulsaPay: id_apartado=' . $a->id_apartado);
            }
        });
    }

    /**
     * GET /api/tienda/apartados/{id}/verificar-pago
     */
    public function verificarPago(Request $request, $id)
    {
        $cliente = Cliente::where('id_usuario', $request->user()->id_usuario)->first();

        $apartado = $cliente
            ? Apartado::where('id_apartado', $id)->where('id_cliente', $cliente->id_cliente)->first()
            : null;

        if (!$apartado) {
            return response()->json(['success' => false, 'message' => 'Apartado no encontrado'], 404);
        }

        $this->sincronizarPagoImpulsaPay($apartado);
        $apartado->refresh();

        return response()->json([
            'success' => true,
            'data' => ['estadoPago' => $apartado->stripe_payment_status],
        ]);
    }

    /**
     * Apartados del cliente autenticado
     * GET /api/tienda/apartados
     */
    public function misApartados(Request $request)
    {
        try {
            $user = $request->user();
            $cliente = Cliente::where('id_usuario', $user->id_usuario)->first();

            if (!$cliente) {
                return response()->json(['success' => true, 'data' => []]);
            }

            $apartados = Apartado::where('id_cliente', $cliente->id_cliente)
                ->whereIn('estado', ['activo', 'completado'])
                ->with('producto.prenda')
                ->orderBy('fecha_apartado', 'desc')
                ->get();

            foreach ($apartados as $a) {
                $this->sincronizarPagoImpulsaPay($a);
            }

            $imagenesPorPrenda = $this->cargarImagenes(
                $apartados->map(fn ($a) => $a->producto?->id_prenda)->filter()->unique()->values()
            );

            $data = $apartados->map(function (Apartado $a) use ($imagenesPorPrenda) {
                $producto = $a->producto;
                $precio = $producto ? (float) $producto->precio : 0;
                $descuento = $producto ? (float) ($producto->descuento ?? 0) : 0;
                $precioConDescuento = $descuento > 0 ? $precio * (1 - $descuento / 100) : $precio;

                return [
                    'id' => $producto->id_producto ?? null,
                    'id_apartado' => $a->id_apartado,
                    'nombre' => $producto->nombre ?? 'Producto no disponible',
                    'descripcion' => $producto->descripcion ?? '',
                    'precio' => '$' . number_format($precioConDescuento, 2),
                    'precioOriginal' => '$' . number_format($precio, 2),
                    'descuento' => $descuento,
                    'anticipo' => '$' . number_format((float) $a->monto_anticipo, 2),
                    'imagen' => $producto ? $this->resolverImagenDesdeColeccion($producto->id_prenda, $imagenesPorPrenda) : null,
                    'categoria' => $this->obtenerCategoria($producto->prenda ?? null),
                    'material' => $producto->prenda->material ?? null,
                    'exclusivo' => $producto ? (bool) $producto->destacado : false,
                    'estadoPago' => $a->stripe_payment_status,
                    'fechaApartado' => optional($a->fecha_apartado)->format('d/m/Y'),
                    'fechaExpiracion' => optional($a->fecha_expiracion)->format('d/m/Y'),
                    'codigoEntrega' => $a->stripe_payment_status === 'pagado' ? $a->codigo_entrega : null,
                    'entregado' => (bool) $a->entregado,
                    'fechaEntrega' => optional($a->fecha_entrega)->format('d/m/Y H:i'),
                ];
            });

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            Log::error('Error en OpheliaTiendaController@misApartados: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener tus apartados',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function obtenerCategoria($prenda)
    {
        if (!$prenda) {
            return 'otros';
        }

        $material = $prenda->material ?? '';
        $tipo = $prenda->tipo ?? '';

        if ($material === 'oro') {
            return 'oro';
        }
        if ($material === 'plata') {
            return 'plata';
        }
        if ($tipo === 'Electrónica') {
            return 'electronicos';
        }
        return 'otros';
    }

    private function generarCodigoEntrega(): string
    {
        $caracteres = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codigo = '';
        for ($i = 0; $i < 6; $i++) {
            $codigo .= $caracteres[random_int(0, strlen($caracteres) - 1)];
        }
        return $codigo;
    }
}