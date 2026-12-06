@extends('layouts.app')

@section('title', 'Detail Pesanan #' . $order->order_number)
@section('page_title', 'Detail Pesanan #' . $order->order_number)

@section('content')

<div class="space-y-6">

    {{-- Back + Header --}}
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
            <a href="{{ route('admin.orders') }}" class="text-xs font-bold text-gray-500 hover:text-orange-600 transition inline-flex items-center gap-1.5 mb-2">
                <i class="fa-solid fa-arrow-left"></i> Kembali ke Daftar Pesanan
            </a>
            <h1 class="text-xl font-black text-slate-900 tracking-wide">
                Pesanan <span class="font-mono text-orange-600">#{{ $order->order_number }}</span>
            </h1>
            <p class="text-xs text-gray-400 mt-0.5">Dibuat pada {{ $order->created_at->format('d M Y, H:i:s') }} WIB</p>
        </div>

        <div class="flex items-center gap-2">
            {{-- Print Resi Button --}}
            <a href="{{ route('admin.orders.show', $order->id) }}?print=1" target="_blank"
               class="inline-flex items-center gap-2 bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold text-xs px-4 py-2 rounded-xl transition border border-gray-200">
                <i class="fa-solid fa-print"></i> Cetak Resi
            </a>
            <span class="px-3.5 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider
                @if($order->status === 'pending') bg-amber-100 text-amber-800 border border-amber-200
                @elseif($order->status === 'processing') bg-blue-100 text-blue-800 border border-blue-200
                @elseif($order->status === 'shipped') bg-indigo-100 text-indigo-800 border border-indigo-200
                @elseif($order->status === 'completed') bg-emerald-100 text-emerald-800 border border-emerald-200
                @else bg-rose-100 text-rose-800 border border-rose-200
                @endif">
                Status: {{ strtoupper($order->status) }}
            </span>
        </div>
    </div>

    {{-- Flash --}}
    @if(session('success'))
        <div class="flash-alert p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm flex items-center justify-between shadow-sm">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-circle-check text-emerald-600 text-base"></i>
                <span>{{ session('success') }}</span>
            </div>
            <button type="button" onclick="this.closest('.flash-alert').remove()" class="text-emerald-500 hover:text-emerald-700 transition p-1">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>
    @endif

    {{-- Alert Payment Pending Verification --}}
    @if($order->payment_status === 'pending_verification')
        <div class="p-4 rounded-xl bg-amber-50 border-2 border-amber-300 text-amber-900 text-sm flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-clock text-amber-500 text-lg"></i>
                <div>
                    <strong>Pembayaran Menunggu Konfirmasi!</strong><br>
                    <span class="text-xs">Customer sudah klik "Konfirmasi Saya Sudah Bayar". Cek rekening/mutasi Anda, lalu klik Konfirmasi Lunas.</span>
                </div>
            </div>
            <form action="{{ route('admin.orders.confirm-payment', $order->id) }}" method="POST" class="shrink-0">
                @csrf
                @method('PATCH')
                <button type="submit" onclick="return confirm('Konfirmasi pembayaran pesanan ini sudah masuk dan LUNAS?')"
                        class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs px-5 py-2.5 rounded-xl transition shadow-sm uppercase tracking-wider">
                    <i class="fa-solid fa-check mr-1"></i> Konfirmasi Lunas Sekarang
                </button>
            </form>
        </div>
    @elseif($order->payment_status === 'unpaid' && $order->status !== 'cancelled')
        @php
            $expiresAt = $order->created_at->copy()->addHours(24);
            $secLeft = max(0, (int) now()->diffInSeconds($expiresAt, false));
        @endphp
        <div x-data="orderCountdown({{ $secLeft }})" class="p-4 rounded-xl bg-gradient-to-r from-rose-50 to-amber-50 border-2 border-rose-200 text-slate-800 text-sm flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 shadow-xs">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-rose-500 text-white flex items-center justify-center text-lg shrink-0 shadow-sm">
                    <i class="fa-regular fa-clock animate-pulse"></i>
                </div>
                <div>
                    <strong class="text-rose-950 font-bold">Menunggu Pembayaran Customer (Batas 24 Jam)</strong><br>
                    <span class="text-xs text-gray-600">
                        Batas akhir: <strong class="text-slate-900">{{ $expiresAt->translatedFormat('d F Y, H:i') }} WIB</strong>. Jika tidak dibayar dalam batas waktu, pesanan akan otomatis dibatalkan dan stok dikembalikan.
                    </span>
                </div>
            </div>
            <div class="bg-white/90 border border-rose-200 px-3.5 py-2 rounded-xl text-right shrink-0 shadow-xs">
                <span class="text-[10px] text-rose-600 font-bold uppercase tracking-wider block">Sisa Waktu Real-Time:</span>
                <span class="font-mono font-black text-rose-700 text-sm" x-text="countdownText"></span>
            </div>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">

        {{-- Left: Items + Address --}}
        <div class="lg:col-span-2 space-y-6">

            {{-- ══════════ Ringkasan Pesanan ══════════ --}}
            @php
                $alamatKirim = (array) $order->shipping_address;

                // Koordinat tujuan: dari salinan di pesanan lebih dulu,
                // baru dari alamat pembeli sebagai cadangan untuk pesanan lama.
                $lintangTujuan = $alamatKirim['latitude']  ?? null;
                $bujurTujuan   = $alamatKirim['longitude'] ?? null;

                if (blank($lintangTujuan) && $order->user) {
                    $cadanganAlamat = $order->user->addresses()
                        ->whereNotNull('latitude')->orderByDesc('is_default')->first();

                    $lintangTujuan = $cadanganAlamat->latitude  ?? null;
                    $bujurTujuan   = $cadanganAlamat->longitude ?? null;
                }

                $tujuanTeks = trim(collect([
                    $alamatKirim['address_line'] ?? null,
                    $alamatKirim['city'] ?? null,
                    $alamatKirim['province'] ?? null,
                    $alamatKirim['postal_code'] ?? null,
                ])->filter()->implode(', '));

                // Jenis layanan dibaca dari kode kurir yang disimpan saat
                // checkout, bukan ditebak dari namanya.
                [$kodeKurirPesanan, $jenisKirim] = array_pad(
                    explode(':', (string) $order->courier_code, 2), 2, null
                );

                $adalahInstan = in_array($kodeKurirPesanan, ['gojek', 'grab', 'lalamove', 'borzo'], true)
                    || str_contains(strtolower((string) $jenisKirim), 'instant');

                $jumlahBarang = $order->items->sum('quantity');
            @endphp

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-5">

                {{-- No. Pesanan --}}
                <div class="flex items-start gap-3">
                    <span class="w-7 h-7 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-hashtag text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="text-xs font-black text-slate-900">No. Pesanan</p>
                        <p class="font-mono text-sm text-gray-600 mt-0.5 select-all">{{ $order->order_number }}</p>
                        @if($order->invoice_number)
                            <p class="text-[10px] text-gray-400 mt-0.5">Invoice {{ $order->invoice_number }}</p>
                        @endif
                    </div>
                </div>

                {{-- Alamat Pengiriman --}}
                <div class="flex items-start gap-3 border-t border-gray-50 pt-4">
                    <span class="w-7 h-7 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-location-dot text-[11px]"></i>
                    </span>
                    <div class="min-w-0 text-xs">
                        <p class="font-black text-slate-900">Alamat Pengiriman</p>
                        <p class="text-gray-700 mt-1">
                            <span class="font-bold">{{ $alamatKirim['recipient_name'] ?? $order->user->name ?? '—' }}</span>
                            <span class="text-gray-500">
                                ({{ $alamatKirim['phone'] ?? $order->user->phone ?? 'tanpa nomor' }})
                            </span>
                        </p>
                        <p class="text-gray-600 leading-relaxed mt-0.5">{{ $tujuanTeks ?: '—' }}</p>
                    </div>
                </div>

                {{-- Informasi Jasa Kirim --}}
                <div class="flex items-start gap-3 border-t border-gray-50 pt-4">
                    <span class="w-7 h-7 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-truck text-[11px]"></i>
                    </span>
                    <div class="min-w-0 flex-1 text-xs space-y-3">
                        <p class="font-black text-slate-900">Informasi Jasa Kirim</p>

                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-bold text-gray-700">Paket 1:</span>

                            <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase tracking-wider
                                {{ $adalahInstan
                                    ? 'bg-rose-50 text-rose-700 border border-rose-200'
                                    : 'bg-slate-100 text-slate-600 border border-slate-200' }}">
                                {{ $adalahInstan ? 'Instant' : 'Reguler' }}
                            </span>

                            <span class="text-gray-600">{{ $order->courier ?: '—' }}</span>

                            @if($order->tracking_number)
                                <span class="font-mono text-gray-500 select-all">({{ $order->tracking_number }})</span>
                            @else
                                <span class="text-gray-400 italic">belum ada resi</span>
                            @endif
                        </div>

                        {{-- Penerima + jumlah barang --}}
                        <div class="flex items-center gap-3 flex-wrap">
                            @php $barangPertama = $order->items->first(); @endphp
                            @if($barangPertama)
                                <img src="{{ $barangPertama->product?->image_url ?? 'https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=120&q=80' }}"
                                     alt="{{ $barangPertama->product_name }}"
                                     class="w-10 h-10 rounded-lg object-cover bg-gray-100 border border-gray-200 shrink-0"
                                     onerror="this.onerror=null;this.src='https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=120&q=80';">
                            @endif
                            <span class="text-gray-600">
                                Total {{ $jumlahBarang }} produk
                                @if($order->items->count() > 1)
                                    <span class="text-gray-400">({{ $order->items->count() }} jenis)</span>
                                @endif
                            </span>
                        </div>

                        {{-- Posisi paket. --}}
                        <x-lacak-paket
                            :alamat="route('admin.pelacakan.pesanan', $order->id)"
                            :resi="$order->tracking_number"
                            :kurir="$order->courier"
                            :lintang="$lintangTujuan"
                            :bujur="$bujurTujuan"
                            :tujuan="$tujuanTeks"
                            judul="Posisi Paket ke Pembeli"
                            nada="slate" />
                    </div>
                </div>
            </div>


            {{-- ══════════ Informasi Pembayaran ══════════ --}}
            @php
                $lunas      = $order->payment_status === 'paid';
                $jasaBiaya  = app(\App\Services\TransactionFeeService::class);

                $barang     = (int) round((float) $order->total_price);
                $ongkirBeli = (int) round((float) $order->shipping_cost);
                $diskon     = (int) round((float) ($order->referral_discount ?? 0));
                $dibayar    = (int) round((float) $order->grand_total);
                $komisi     = (int) round((float) ($order->referral_commission ?? 0));

                // Angka dianggap TERCATAT hanya bila biayanya benar-benar pernah dihitung.
                $tercatat = $lunas
                    && $order->net_revenue !== null
                    && (float) $order->midtrans_fee > 0;

                // Premi asuransi pengiriman. Nol berarti pengiriman ini memang
                // tidak diasuransikan — barisnya disembunyikan, bukan
                // ditampilkan sebagai "-Rp 0" yang membingungkan.
                $premiAsuransi   = (int) round((float) ($order->shipping_insurance_fee ?? 0));
                $nilaiDiasuransi = (int) round((float) ($order->shipping_insurance_value ?? 0));

                if ($tercatat) {
                    $biayaBayar = (int) round((float) $order->midtrans_fee);
                    $ongkirAsli = (int) round((float) ($order->shipping_actual_cost ?: 0));
                    $bersih     = (int) round((float) $order->net_revenue);
                } else {
                    // Pesanan yang belum lunas belum punya angka tercatat, jadi dihitung sebagai perkiraan.
                    $biayaBayar = $jasaBiaya->hitungBiayaMidtrans((string) $order->payment_method, $dibayar);
                    // Dibandingkan sebagai ANGKA, bukan lewat "?:".
                    $ongkirTercatat = (float) $order->shipping_actual_cost;
                    $ongkirAsli = (int) round($ongkirTercatat > 0
                        ? $ongkirTercatat
                        : (float) $order->shipping_cost);
                    $bersih     = $dibayar - $biayaBayar - $ongkirAsli - $komisi - $premiAsuransi;
                }

                $markup = max(0, $ongkirBeli - $ongkirAsli);
            @endphp

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
                    <h3 class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                        <i class="fa-solid fa-receipt text-orange-500"></i>
                        Informasi Pembayaran
                    </h3>
                    @if(! $tercatat)
                        <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 uppercase tracking-wider">
                            {{ $lunas ? 'Perkiraan — biaya belum tercatat' : 'Perkiraan — belum lunas' }}
                        </span>
                    @endif
                </div>

                {{-- Daftar barang --}}
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-gray-50/70 text-[10px] uppercase tracking-wider text-gray-400">
                            <tr>
                                <th class="px-4 py-2.5 w-10">No.</th>
                                <th class="px-4 py-2.5">Produk</th>
                                <th class="px-4 py-2.5 text-right whitespace-nowrap">Harga Satuan</th>
                                <th class="px-4 py-2.5 text-center">Jumlah</th>
                                <th class="px-4 py-2.5 text-right">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse($order->items as $i => $item)
                                <tr>
                                    <td class="px-4 py-3 text-gray-400 align-top">{{ $i + 1 }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-start gap-3">
                                            <img src="{{ $item->product?->image_url ?? 'https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=120&q=80' }}"
                                                 alt="{{ $item->product_name }}"
                                                 class="w-11 h-11 rounded-lg object-cover bg-gray-100 border border-gray-200 shrink-0"
                                                 onerror="this.onerror=null;this.src='https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=120&q=80';">
                                            <div class="min-w-0">
                                                <p class="text-gray-800 leading-snug line-clamp-2">{{ $item->product_name }}</p>
                                                @if($item->variant_info)
                                                    <p class="text-[10px] text-gray-400 mt-0.5">Variasi: {{ $item->variant_info }}</p>
                                                @endif
                                                @php $sku = $item->productVariant->sku ?? null; @endphp
                                                @if($sku)
                                                    <p class="text-[10px] text-gray-400 font-mono">Kode Variasi: {{ $sku }}</p>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-600 whitespace-nowrap align-top">
                                        {{ number_format($item->price, 0, ',', '.') }}
                                    </td>
                                    <td class="px-4 py-3 text-center text-gray-600 align-top">{{ $item->quantity }}</td>
                                    <td class="px-4 py-3 text-right font-bold text-gray-800 whitespace-nowrap align-top">
                                        {{ number_format($item->price * $item->quantity, 0, ',', '.') }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-gray-400 italic">
                                        Tidak ada rincian barang pada pesanan ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- Rincian sampai penghasilan bersih --}}
                <div class="px-6 py-5 border-t border-gray-100">
                    <div class="ml-auto w-full sm:max-w-md space-y-2 text-xs">

                        <div class="flex justify-between text-gray-600">
                            <span>Subtotal Pesanan</span>
                            <span>Rp {{ number_format($barang, 0, ',', '.') }}</span>
                        </div>

                        <div class="flex justify-between text-gray-600">
                            <span>
                                Ongkos Kirim Ditagih
                                @if($markup > 0)
                                    <span class="block text-[10px] text-gray-400">
                                        termasuk markup Rp {{ number_format($markup, 0, ',', '.') }}
                                    </span>
                                @endif
                            </span>
                            <span>Rp {{ number_format($ongkirBeli, 0, ',', '.') }}</span>
                        </div>

                        @if($diskon > 0)
                            <div class="flex justify-between text-gray-600">
                                <span>
                                    Diskon Referal
                                    @if($order->referral_code_used)
                                        <span class="block text-[10px] text-gray-400 font-mono">{{ $order->referral_code_used }}</span>
                                    @endif
                                </span>
                                <span class="text-rose-600">−Rp {{ number_format($diskon, 0, ',', '.') }}</span>
                            </div>
                        @endif
                        @if(($order->voucher_discount ?? 0) > 0)
                            <div class="flex justify-between text-gray-600">
                                <span>
                                    {{ $order->voucher?->isFreeShipping() ? 'Subsidi Ongkir (Voucher)' : 'Potongan Voucher' }}
                                    @if($order->voucher)
                                        <span class="block text-[10px] text-emerald-600 font-mono font-bold">{{ $order->voucher->code }}</span>
                                    @endif
                                </span>
                                <span class="text-emerald-600 font-semibold">&#8722;Rp {{ number_format($order->voucher_discount, 0, ',', '.') }}</span>
                            </div>
                        @endif

                        <div class="flex justify-between font-black text-sm text-slate-900 border-t border-gray-200 pt-2">
                            <span>Dibayar Pembeli</span>
                            <span class="text-orange-600">Rp {{ number_format($dibayar, 0, ',', '.') }}</span>
                        </div>

                        {{-- Potongan: uang yang masuk rekening tapi harus
                             diteruskan ke pihak lain. --}}
                        <div class="pt-2 space-y-2">
                            <div class="flex justify-between text-rose-600">
                                <span>
                                    Biaya Payment Gateway
                                    <span class="block text-[10px] text-gray-400 font-normal">
                                        {{ $jasaBiaya->labelBiaya((string) $order->payment_method) }}
                                    </span>
                                </span>
                                <span class="shrink-0">−Rp {{ number_format($biayaBayar, 0, ',', '.') }}</span>
                            </div>

                            <div class="flex justify-between text-rose-600">
                                <span>
                                    Ongkir ke Kurir
                                    <span class="block text-[10px] text-gray-400 font-normal">
                                        {{ $order->courier ?: 'kurir' }} lewat Biteship
                                    </span>
                                </span>
                                <span class="shrink-0">−Rp {{ number_format($ongkirAsli, 0, ',', '.') }}</span>
                            </div>

                            @if($premiAsuransi > 0)
                                <div class="flex justify-between text-rose-600">
                                    <span>
                                        Asuransi Pengiriman
                                        <span class="block text-[10px] text-gray-400 font-normal">
                                            barang dijamin sampai Rp {{ number_format($nilaiDiasuransi, 0, ',', '.') }}
                                        </span>
                                    </span>
                                    <span class="shrink-0">−Rp {{ number_format($premiAsuransi, 0, ',', '.') }}</span>
                                </div>
                            @endif

                            @if($komisi > 0)
                                <div class="flex justify-between text-rose-600">
                                    <span>Komisi Referal</span>
                                    <span>−Rp {{ number_format($komisi, 0, ',', '.') }}</span>
                                </div>
                            @endif
                        </div>

                        <div class="flex justify-between items-center border-t-2 border-gray-200 pt-3 mt-1">
                            <span class="font-black text-slate-900 text-sm">
                                {{ $tercatat ? 'Penghasilan Bersih' : 'Estimasi Penghasilan Bersih' }}
                            </span>
                            <span class="font-black text-lg {{ $tercatat ? 'text-emerald-600' : 'text-amber-600' }}">
                                Rp {{ number_format($bersih, 0, ',', '.') }}
                            </span>
                        </div>

                        {{-- Perlu disebut terang-terangan: modal barang tidak --}}
                        <p class="text-[10px] text-gray-400 leading-relaxed pt-1">
                            Belum dikurangi modal barang — sistem belum menyimpan harga pokok per produk.
                            Angka ini uang yang tinggal di rekening toko setelah Midtrans dan kurir dibayar.
                        </p>
                    </div>
                </div>
            </div>

        </div>

                {{-- Right: Actions & Automation Dashboard --}}
        <div class="space-y-6">

            {{-- Alasan pembatalan dari pembeli --}}
            @if($order->status === 'cancelled' && $order->cancellation_reason)
                <div class="bg-rose-50 rounded-2xl border-2 border-rose-200 shadow-sm p-6 space-y-3">
                    <h3 class="text-xs font-black text-rose-800 uppercase tracking-wider border-b border-rose-200 pb-3 flex items-center gap-2">
                        <i class="fa-solid fa-circle-xmark text-rose-500"></i>
                        Alasan Pembatalan
                    </h3>

                    <p class="text-sm font-bold text-rose-900">{{ $order->cancellation_reason }}</p>

                    @if($order->cancellation_note)
                        <div class="bg-white/70 border border-rose-200 rounded-xl p-3">
                            <p class="text-[10px] font-black uppercase tracking-wider text-rose-500 mb-1">Catatan Pembeli</p>
                            <p class="text-xs text-rose-800 leading-relaxed">"{{ $order->cancellation_note }}"</p>
                        </div>
                    @endif

                    @if($order->cancelled_at)
                        <p class="text-[11px] text-rose-500 font-semibold">
                            <i class="fa-solid fa-clock mr-1"></i>
                            Dibatalkan {{ $order->cancelled_at->translatedFormat('d F Y, H:i') }} WIB
                            ({{ $order->cancelled_at->diffForHumans() }})
                        </p>
                    @endif
                </div>
            @endif

            {{-- 1. Status Otomatis & Aksi Utama (Automated Flow) --}}
            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-4">
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h3 class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                        <i class="fa-solid fa-bolt text-amber-500"></i>
                        <span>Proses Otomatis Sistem</span>
                    </h3>
                    <span class="text-[10px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-full flex items-center gap-1">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span> Terintegrasi
                    </span>
                </div>

                {{-- Status & Verifikasi Pembayaran --}}
                @if($order->payment_method === 'MANUAL_BCA')
                    {{-- KARTU VERIFIKASI PEMBAYARAN MANUAL BCA --}}
                    <div class="p-4 rounded-xl bg-gradient-to-br from-blue-50/80 to-indigo-50/80 border-2 border-blue-200 space-y-4" x-data="{ showRejectModal: false }">
                        <div class="flex justify-between items-center text-xs border-b border-blue-200/80 pb-2.5">
                            <div class="flex items-center gap-2">
                                <span class="w-7 h-7 rounded-lg bg-blue-600 text-white font-black text-[10px] flex items-center justify-center shadow-xs">BCA</span>
                                <div>
                                    <span class="text-blue-950 font-black text-xs block">Transfer Bank BCA</span>
                                    <span class="text-[10px] text-blue-700 font-medium">Pembayaran Manual</span>
                                </div>
                            </div>
                            @if($order->payment_status === 'paid')
                                <span class="px-2.5 py-1 rounded-md text-[10px] font-black uppercase bg-emerald-100 text-emerald-800 border border-emerald-300">
                                    ✓ Lunas Terverifikasi
                                </span>
                            @elseif($order->payment_status === 'pending_verification')
                                <span class="px-2.5 py-1 rounded-md text-[10px] font-black uppercase bg-amber-100 text-amber-900 border border-amber-300 animate-pulse">
                                    ⏳ Menunggu Verifikasi
                                </span>
                            @else
                                <span class="px-2.5 py-1 rounded-md text-[10px] font-bold uppercase bg-rose-50 text-rose-700 border border-rose-200">
                                    Belum Bayar
                                </span>
                            @endif
                        </div>

                        {{-- Detail Rekening & Tagihan --}}
                        <div class="space-y-2 text-xs bg-white/80 p-3 rounded-lg border border-blue-100">
                            <div class="flex justify-between items-center">
                                <span class="text-gray-500">Rekening Tujuan:</span>
                                <span class="font-mono font-bold text-blue-900">BCA 1000028122</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-gray-500">Atas Nama:</span>
                                <span class="font-bold text-slate-800">Lily Minawati Prajogo</span>
                            </div>
                            <div class="flex justify-between items-center border-t border-gray-100 pt-1.5">
                                <span class="text-gray-500 font-semibold">Total Tagihan:</span>
                                <span class="font-black text-emerald-700 font-mono text-sm">Rp {{ number_format($order->grand_total, 0, ',', '.') }}</span>
                            </div>
                            @if($order->payment_proof_uploaded_at)
                                <div class="flex justify-between items-center border-t border-gray-100 pt-1.5">
                                    <span class="text-gray-500">Bukti Diunggah:</span>
                                    <span class="font-semibold text-slate-800">{{ $order->payment_proof_uploaded_at->translatedFormat('d M Y, H:i') }} WIB</span>
                                </div>
                            @endif
                            @if($order->payment_status === 'unpaid' && $order->status !== 'cancelled')
                                @php
                                    $expBca = $order->created_at->copy()->addHours(24);
                                    $secLeftBca = max(0, (int) now()->diffInSeconds($expBca, false));
                                @endphp
                                <div x-data="orderCountdown({{ $secLeftBca }})" class="flex justify-between items-center border-t border-gray-100 pt-2 bg-rose-50/70 -mx-1 px-2.5 py-1.5 rounded-lg">
                                    <span class="font-bold flex items-center gap-1.5 text-[11px] text-rose-700">
                                        <i class="fa-regular fa-clock animate-pulse"></i> Batas Waktu Bayar:
                                    </span>
                                    <span class="font-mono font-black text-rose-700 text-xs" x-text="countdownText"></span>
                                </div>
                            @endif
                        </div>

                        {{-- Foto Bukti Transfer --}}
                        <div class="space-y-2">
                            <label class="text-[11px] font-bold text-slate-800 flex items-center justify-between uppercase tracking-wide">
                                <span>Foto Bukti Transfer:</span>
                                @if($order->payment_proof)
                                    <a href="{{ $order->payment_proof_url }}" target="_blank" class="text-[11px] font-bold text-blue-700 hover:text-blue-900 hover:underline inline-flex items-center gap-1 normal-case">
                                        <i class="fa-solid fa-up-right-from-square text-[10px]"></i> Buka Tab Baru
                                    </a>
                                @endif
                            </label>

                            @if($order->payment_proof)
                                <div class="relative rounded-xl overflow-hidden border-2 border-blue-200 bg-white shadow-xs group">
                                    <a href="{{ $order->payment_proof_url }}" target="_blank" class="block">
                                        <img src="{{ $order->payment_proof_url }}" alt="Bukti Transfer" class="w-full h-48 object-contain bg-slate-900/5 group-hover:scale-105 transition duration-200">
                                        <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 transition flex items-center justify-center text-white text-xs font-bold gap-1.5">
                                            <i class="fa-solid fa-magnifying-glass-plus"></i> Klik untuk Buka Gambar Penuh
                                        </div>
                                    </a>
                                </div>
                            @else
                                <div class="p-4 rounded-xl bg-white border border-dashed border-gray-300 text-center text-xs text-gray-500 space-y-1">
                                    <i class="fa-solid fa-receipt text-gray-400 text-xl block mb-1"></i>
                                    <p class="font-bold text-slate-700">Bukti transfer belum diunggah</p>
                                    <p class="text-[11px] text-gray-400">Pembeli belum mengirimkan struk transfer di halaman pesanan.</p>
                                </div>
                            @endif
                        </div>

                        {{-- Catatan Penolakan Jika Ada --}}
                        @if($order->payment_rejection_note)
                            <div class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-[11px] text-rose-800 space-y-0.5">
                                <span class="font-bold block text-rose-900">Catatan Penolakan Sebelumnya:</span>
                                <p>{{ $order->payment_rejection_note }}</p>
                            </div>
                        @endif

                        {{-- Tombol Aksi Verifikasi Admin --}}
                        @if($order->payment_status !== 'paid' && $order->status !== 'cancelled')
                            <div class="pt-2 border-t border-blue-200/80 space-y-2">
                                <form action="{{ route('admin.orders.confirm-payment', $order->id) }}" method="POST">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit"
                                            onclick="return confirm('Apakah Anda sudah mengecek mutasi rekening BCA dan memastikan dana Rp {{ number_format($order->grand_total, 0, ',', '.') }} SUDAH MASUK?')"
                                            class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs py-3 rounded-xl transition uppercase tracking-wider shadow-sm flex items-center justify-center gap-2">
                                        <i class="fa-solid fa-circle-check text-sm"></i>
                                        <span>Konfirmasi Dana Masuk (Tandai Lunas)</span>
                                    </button>
                                </form>

                                <button type="button"
                                        @click="showRejectModal = true"
                                        class="w-full bg-white hover:bg-rose-50 text-rose-600 hover:text-rose-700 font-bold text-xs py-2.5 rounded-xl border border-rose-200 transition uppercase tracking-wider flex items-center justify-center gap-1.5">
                                    <i class="fa-solid fa-circle-xmark text-sm"></i>
                                    <span>Tolak Bukti / Minta Unggah Ulang</span>
                                </button>
                            </div>

                            {{-- Modal Alasan Penolakan --}}
                            <div x-show="showRejectModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                                <div @click.away="showRejectModal = false" class="bg-white rounded-2xl max-w-sm w-full p-5 shadow-2xl border border-gray-100 space-y-4 text-left">
                                    <div class="flex items-center justify-between border-b border-gray-100 pb-2">
                                        <h4 class="font-black text-slate-900 text-xs uppercase tracking-wide flex items-center gap-1.5 text-rose-600">
                                            <i class="fa-solid fa-circle-exclamation"></i>
                                            <span>Tolak Bukti Pembayaran</span>
                                        </h4>
                                        <button type="button" @click="showRejectModal = false" class="text-gray-400 hover:text-gray-600 text-lg leading-none">&times;</button>
                                    </div>
                                    <form action="{{ route('admin.orders.reject-payment', $order->id) }}" method="POST" class="space-y-3">
                                        @csrf
                                        @method('PATCH')
                                        <div>
                                            <label class="text-[11px] font-bold text-slate-700 block mb-1">Alasan Penolakan:</label>
                                            <textarea name="payment_rejection_note" rows="3" required
                                                      placeholder="Misal: Dana belum masuk di mutasi BCA, atau bukti transfer buram/terpotong..."
                                                      class="w-full text-xs border border-gray-300 rounded-lg p-2.5 focus:ring-2 focus:ring-rose-500/20 focus:border-rose-500"></textarea>
                                        </div>
                                        <div class="flex items-center justify-end gap-2 pt-1">
                                            <button type="button" @click="showRejectModal = false" class="px-3 py-1.5 text-xs font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-lg">
                                                Batal
                                            </button>
                                            <button type="submit" class="px-4 py-1.5 text-xs font-black text-white bg-rose-600 hover:bg-rose-700 rounded-lg shadow-sm">
                                                Kirim Penolakan
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        @endif
                    </div>
                @else
                    {{-- Status Pembayaran Otomatis (Duitku / Gateway) --}}
                    @php
                        $viaDuitku = filled($order->duitku_reference) || filled($order->duitku_va_number) || filled($order->duitku_payment_url);
                        $gatewayLabel = $viaDuitku ? 'Duitku' : 'Payment Gateway';
                    @endphp
                    <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100 space-y-2">
                        <div class="flex justify-between items-center text-xs">
                            <span class="text-gray-500 font-medium">Pembayaran ({{ $gatewayLabel }})</span>
                            @if($order->payment_status === 'paid')
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase bg-emerald-100 text-emerald-800 border border-emerald-200">
                                    ✓ Lunas Otomatis
                                </span>
                            @elseif($order->payment_status === 'pending_verification')
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase bg-amber-100 text-amber-800 border border-amber-200">
                                    ⏳ Menunggu Verifikasi
                                </span>
                            @else
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase bg-rose-50 text-rose-700 border border-rose-200">
                                    ⏳ Menunggu Pembayaran
                                </span>
                            @endif
                        </div>
                        @if($order->payment_status === 'unpaid' && $order->status !== 'cancelled')
                            @php
                                $expMidtrans = $order->created_at->copy()->addHours(24);
                                $secLeftMidtrans = max(0, (int) now()->diffInSeconds($expMidtrans, false));
                            @endphp
                            <div x-data="orderCountdown({{ $secLeftMidtrans }})" class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 flex items-center justify-between text-xs">
                                <span class="text-rose-700 font-bold flex items-center gap-1.5 text-[11px]">
                                    <i class="fa-regular fa-clock animate-pulse"></i> Sisa Waktu Pembayaran:
                                </span>
                                <span class="font-mono font-black text-rose-700 text-xs" x-text="countdownText"></span>
                            </div>
                        @endif
                        <p class="text-[10px] text-gray-400 leading-tight">
                            @if($order->payment_status === 'paid')
                                Pembayaran telah diverifikasi otomatis via {{ $gatewayLabel }} ({{ strtoupper($order->payment_method) }}).
                            @else
                                Sistem secara otomatis menunggu konfirmasi pembayaran dari gateway {{ $gatewayLabel }}.
                            @endif
                        </p>
                    </div>
                @endif

                {{-- Tombol Aksi Utama Pengiriman Otomatis Biteship --}}
                @if($order->payment_status === 'paid' && in_array($order->status, ['pending', 'processing']))
                    <form action="{{ route('admin.orders.bulk-ship') }}" method="POST">
                        @csrf
                        <input type="hidden" name="order_ids[]" value="{{ $order->id }}">
                        <button type="submit"
                                onclick="return confirm('Panggil kurir BiteShip ({{ $order->courier ?: 'Ekspedisi' }}) dan terbitkan nomor resi resmi otomatis?')"
                                class="w-full bg-[#EE4D2D] hover:bg-[#D73211] text-white font-bold text-xs py-3 rounded-xl transition shadow-lg shadow-orange-600/20 flex items-center justify-center gap-2 uppercase tracking-wider">
                            <i class="fa-solid fa-truck-fast"></i>
                            <span>Panggil Kurir & Buat Resi</span>
                        </button>
                    </form>
                    <p class="text-[10px] text-center text-gray-400">
                        Klik 1 tombol di atas untuk request pickup kurir & generate resi AWB resmi otomatis.
                    </p>
                @elseif($order->status === 'shipped')
                    @if($order->delivered_at)
                        <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 space-y-1.5">
                            <div class="flex items-center gap-2 text-emerald-900 font-bold text-xs">
                                <i class="fa-solid fa-box-open text-emerald-600"></i>
                                <span>Paket Sudah Tiba Menurut Kurir</span>
                            </div>
                            <p class="text-[10px] text-emerald-800 leading-relaxed">
                                Resi <strong>{{ $order->tracking_number }}</strong> tercatat sampai pada
                                <strong>{{ $order->delivered_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</strong>.
                                Klik <strong>Lacak Paket</strong> di sebelah kiri untuk melihat foto bukti serah terima (POD) kurir. Status menunggu konfirmasi penerimaan dari pembeli.
                            </p>
                        </div>
                    @else
                        <div class="p-3.5 rounded-xl bg-sky-50 border border-sky-200 space-y-1">
                            <div class="flex items-center gap-2 text-sky-900 font-bold text-xs">
                                <i class="fa-solid fa-truck text-sky-600"></i>
                                <span>Paket Dalam Pengiriman</span>
                            </div>
                            <p class="text-[10px] text-sky-800 leading-tight">
                                Resi resmi <strong>{{ $order->tracking_number }}</strong> aktif. Klik <strong>Lacak Paket</strong> di sebelah kiri untuk melihat posisi terbaru &amp; foto bukti sampai dari kurir.
                            </p>
                        </div>
                    @endif
                @elseif($order->status === 'completed')
                    <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 space-y-1">
                        <div class="flex items-center gap-2 text-emerald-900 font-bold text-xs">
                            <i class="fa-solid fa-circle-check text-emerald-600"></i>
                            <span>Pesanan Telah Selesai</span>
                        </div>
                        <p class="text-[10px] text-emerald-800 leading-tight">
                            Paket telah sampai di rumah pembeli dan status pesanan otomatis diselesaikan oleh sistem.
                        </p>
                    </div>
                @endif
            </div>

            {{-- 2. Opsi Penyesuaian Manual / Darurat (Super Admin Accordion) --}}
            <div x-data="{ openManual: false }" class="bg-white rounded-2xl border border-gray-200 shadow-xs overflow-hidden">
                <button type="button" @click="openManual = !openManual"
                        class="w-full px-5 py-3.5 flex items-center justify-between text-xs font-bold text-gray-500 hover:text-slate-800 transition bg-gray-50/70">
                    <span class="flex items-center gap-2">
                        <i class="fa-solid fa-sliders text-gray-400"></i>
                        <span>Penyesuaian Manual (Darurat)</span>
                    </span>
                    <i class="fa-solid fa-chevron-down text-[10px] transition-transform duration-200" :class="openManual && 'rotate-180'"></i>
                </button>

                <div x-show="openManual" x-cloak class="p-5 space-y-5 border-t border-gray-100 text-xs">
                    <p class="text-[10px] text-amber-700 bg-amber-50 border border-amber-200 p-2.5 rounded-lg leading-relaxed">
                        <i class="fa-solid fa-circle-info mr-1"></i>
                        Gunakan form manual ini hanya jika terjadi kendala pada API otomatis Midtrans / BiteShip.
                    </p>

                    {{-- Ubah Status Manual --}}
                    <form action="{{ route('admin.orders.update-status', $order->id) }}" method="POST" class="space-y-2.5">
                        @csrf
                        @method('PUT')
                        <label class="text-[11px] font-bold text-gray-700 block">Override Status Pesanan</label>
                        <select name="status" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-orange-500/20 focus:border-orange-500">
                            <option value="pending" {{ $order->status === 'pending' ? 'selected' : '' }}>Pending (Menunggu Pembayaran)</option>
                            <option value="processing" {{ $order->status === 'processing' ? 'selected' : '' }}>Processing (Sedang Diproses)</option>
                            <option value="shipped" {{ $order->status === 'shipped' ? 'selected' : '' }}>Shipped (Dalam Pengiriman)</option>
                            <option value="completed" {{ $order->status === 'completed' ? 'selected' : '' }}>Completed (Pesanan Selesai)</option>
                            <option value="cancelled" {{ $order->status === 'cancelled' ? 'selected' : '' }}>Cancelled (Dibatalkan)</option>
                        </select>
                        <button type="submit" class="w-full bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs py-2 rounded-xl transition uppercase tracking-wider">
                            Simpan Status Manual
                        </button>
                    </form>

                    {{-- Input Resi Manual --}}
                    <form action="{{ route('admin.orders.update-tracking', $order->id) }}" method="POST" class="space-y-2.5 pt-3 border-t border-gray-100">
                        @csrf
                        @method('PUT')
                        <label class="text-[11px] font-bold text-gray-700 block">Input Resi Ekspedisi Manual</label>
                        <input type="text" name="courier" value="{{ old('courier', $order->courier) }}"
                               placeholder="Nama Kurir (Contoh: JNE / J&T / AnterAja)"
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs">
                        <input type="text" name="tracking_number" value="{{ old('tracking_number', $order->tracking_number) }}"
                               placeholder="Nomor Resi (AWB)" required
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs font-mono font-bold">
                        <button type="submit" class="w-full bg-orange-600 hover:bg-orange-700 text-white font-bold text-xs py-2 rounded-xl transition uppercase tracking-wider">
                            Simpan Resi Manual
                        </button>
                    </form>

                    {{-- Konfirmasi Lunas Manual --}}
                    @if($order->payment_status !== 'paid')
                        <form action="{{ route('admin.orders.confirm-payment', $order->id) }}" method="POST" class="pt-3 border-t border-gray-100">
                            @csrf
                            @method('PATCH')
                            <button type="submit" onclick="return confirm('Tandai pembayaran pesanan ini sebagai LUNAS secara manual?')"
                                    class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs py-2 rounded-xl transition uppercase tracking-wider">
                                <i class="fa-solid fa-check mr-1"></i> Override Tandai Lunas
                            </button>
                        </form>
                    @endif
                </div>
            </div>

        </div>
    </div>
</div>

<script>
function orderCountdown(initialSeconds) {
    return {
        seconds: initialSeconds,
        countdownText: '',
        timer: null,
        init() {
            this.render();
            if (this.seconds > 0) {
                this.timer = setInterval(() => {
                    if (this.seconds > 0) {
                        this.seconds--;
                        this.render();
                    } else {
                        clearInterval(this.timer);
                        this.countdownText = 'Waktu Habis';
                        setTimeout(() => window.location.reload(), 1500);
                    }
                }, 1000);
            }
        },
        render() {
            if (this.seconds <= 0) {
                this.countdownText = 'Waktu Habis';
                return;
            }
            const h = Math.floor(this.seconds / 3600);
            const m = Math.floor((this.seconds % 3600) / 60);
            const s = this.seconds % 60;
            const pad = (n) => String(n).padStart(2, '0');
            this.countdownText = `${pad(h)} jam ${pad(m)} mnt ${pad(s)} dtk`;
        }
    };
}
</script>
@endsection

