<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\PelacakanService;

/**
 * Pelacakan paket untuk panel admin.
 */
class AdminWebPelacakanController extends Controller
{
    public function __construct(private PelacakanService $pelacakan)
    {
    }

    /** Paket keluar: dari toko menuju pembeli. */
        public function pesanan(int $id)
    {
        $order = Order::findOrFail($id);
        $result = $this->pelacakan->lacak($order->tracking_number, $order->courier);

        // Catat waktu tiba saat kurir menyatakan delivered, namun pertahankan status 'shipped'
        // agar pembeli tetap memiliki waktu memeriksa barang & mengajukan retur sebelum konfirmasi.
        if (!empty($result['status']) && $result['status'] === 'delivered' && $order->delivered_at === null) {
            $order->delivered_at = now();
            $order->save();
        }

        return response()->json(
            $result + [
                'arah'         => 'keluar',
                'delivered_at' => $order->delivered_at?->toIso8601String(),
            ]
        );
    }

    /**
 * Paket kembali: dari pembeli menuju toko.
 */
    public function pengembalian(int $id)
    {
        $retur = OrderReturn::findOrFail($id);

        return response()->json(
            $this->pelacakan->lacak($retur->return_tracking_number, $retur->return_courier)
                + ['arah' => 'kembali']
        );
    }
}
