<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminWebVoucherController extends Controller
{
    /**
     * Halaman utama kelola voucher.
     */
    public function index(Request $request)
    {
        $query = Voucher::with(['usedByUser', 'creator', 'reservedByUser', 'order'])
            ->withCount('usages');

        // Filter tipe (single / promo)
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Eager load category & excludedCategory jika kolom tersedia di database
        if (Schema::hasColumn('vouchers', 'category_id')) {
            $query->with('category');

            // Filter kategori
            if ($request->filled('category_id')) {
                if ($request->category_id === 'all') {
                    $query->whereNull('category_id');
                } else {
                    $query->where('category_id', $request->category_id);
                }
            }
        }
        if (Schema::hasColumn('vouchers', 'excluded_category_id')) {
            $query->with('excludedCategory');
        }

        // Filter status
        if ($request->filled('status')) {
            match ($request->status) {
                'available' => $query->where('is_used', false)->whereNull('used_by')->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                }),
                'claimed'   => $query->where('is_used', false)->whereNotNull('used_by'),
                'used'      => $query->used(),
                'expired'   => $query->expired(),
                default     => null,
            };
        }

        // Filter batch
        if ($request->filled('batch')) {
            $query->where('batch_label', $request->batch);
        }

        // Pencarian kode
        if ($request->filled('search')) {
            $query->where('code', 'like', '%' . strtoupper($request->search) . '%');
        }

        $vouchers = $query->latest()->paginate(50)->withQueryString();

        // Statistik
        $stats = [
            'total'     => Voucher::count(),
            'promo'     => Voucher::where('type', 'promo')->count(),
            'available' => Voucher::where('is_used', false)->whereNull('used_by')->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
            })->count(),
            'claimed'   => Voucher::where('is_used', false)->whereNotNull('used_by')->count(),
            'used'      => Voucher::used()->count(),
            'expired'   => Voucher::expired()->count(),
        ];

        // Daftar batch unik
        $batches = Voucher::whereNotNull('batch_label')
            ->distinct()
            ->pluck('batch_label')
            ->sort()
            ->values();

        // Ambil kategori secara aman
        $categoryQuery = Category::query();
        if (Schema::hasColumn('categories', 'is_active')) {
            $categoryQuery->where('is_active', true);
        }
        if (Schema::hasColumn('categories', 'sort_order')) {
            $categoryQuery->orderBy('sort_order');
        } else {
            $categoryQuery->orderBy('name');
        }
        $categories = $categoryQuery->get();

        return view('admin.vouchers', compact('vouchers', 'stats', 'batches', 'categories'));
    }

    /**
     * Generate voucher acak secara massal.
     */
    public function generate(Request $request)
    {
        // Sanitasi amount jika ada format titik/ribuan
        if ($request->has('amount')) {
            $cleaned = preg_replace('/\D/', '', (string) $request->input('amount'));
            $request->merge(['amount' => $cleaned !== '' ? (int) $cleaned : null]);
        }
        $validated = $request->validate([
            'quantity'    => 'required|integer|min:1|max:500',
            'amount'      => 'required|integer|min:1000',
            'expires_at'  => 'nullable|date|after:today',
            'batch_label' => 'nullable|string|max:100',
            'category_id' => 'nullable|exists:categories,id',
        ], [
            'quantity.required' => 'Jumlah voucher wajib diisi.',
            'quantity.max'      => 'Maksimal 500 voucher per batch.',
            'amount.required'   => 'Nominal voucher wajib diisi.',
            'amount.min'        => 'Nominal minimal Rp 1.000.',
            'expires_at.after'  => 'Tanggal kadaluarsa harus setelah hari ini.',
        ]);

        $expiresAt = $validated['expires_at']
            ? \Carbon\Carbon::parse($validated['expires_at'])->endOfDay()
            : null;

        $batchLabel = $validated['batch_label']
            ?: 'Batch ' . now()->format('d M Y H:i');

        $hasCategoryCol = Schema::hasColumn('vouchers', 'category_id');

        $codes = [];
        DB::transaction(function () use ($validated, $expiresAt, $batchLabel, $hasCategoryCol, $request, &$codes) {
            for ($i = 0; $i < $validated['quantity']; $i++) {
                $voucherData = [
                    'code'        => Voucher::generateUniqueCode(),
                    'type'        => 'single',
                    'amount'      => $validated['amount'],
                    'expires_at'  => $expiresAt,
                    'batch_label' => $batchLabel,
                    'created_by'  => Auth::id(),
                ];

                if ($hasCategoryCol && $request->filled('category_id')) {
                    $voucherData['category_id'] = $request->category_id;
                }

                $voucher = Voucher::create($voucherData);
                $codes[] = $voucher->code;
            }
        });

        return redirect()
            ->route('admin.vouchers', ['batch' => $batchLabel])
            ->with('success', count($codes) . ' voucher berhasil di-generate dengan batch "' . $batchLabel . '".');
    }

    /**
     * Buat voucher promo khusus / bersama (seperti kode "RECORD" atau Voucher Free Ongkir).
     */
    public function storePromo(Request $request)
    {
        // Sanitasi amount & total_quota
        if ($request->has('amount')) {
            $cleaned = preg_replace('/\D/', '', (string) $request->input('amount'));
            $request->merge(['amount' => $cleaned !== '' ? (int) $cleaned : null]);
        }
        if ($request->has('total_quota') && $request->filled('total_quota')) {
            $cleanedQuota = preg_replace('/\D/', '', (string) $request->input('total_quota'));
            $request->merge(['total_quota' => $cleanedQuota !== '' ? (int) $cleanedQuota : null]);
        }

        $validated = $request->validate([
            'code'                 => 'required|string|max:20|unique:vouchers,code',
            'discount_type'        => 'nullable|in:fixed,shipping',
            'is_campaign'          => 'nullable|boolean',
            'amount'               => 'required|integer|min:1000',
            'total_quota'          => 'nullable|integer|min:1',
            'expires_at'           => 'nullable|date|after:today',
            'category_rule'        => 'nullable|in:all,only,exclude',
            'category_id'          => 'nullable|exists:categories,id',
            'excluded_category_id' => 'nullable|exists:categories,id',
            'usage_limit_mode'     => 'nullable|in:once,unlimited',
        ], [
            'code.required'      => 'Kode voucher promo wajib diisi.',
            'code.unique'        => 'Kode voucher tersebut sudah digunakan. Silakan gunakan kode lain.',
            'amount.required'    => 'Nominal diskon wajib diisi.',
            'amount.min'         => 'Nominal minimal Rp 1.000.',
            'expires_at.after'   => 'Tanggal kadaluarsa harus setelah hari ini.',
        ]);

        $code         = strtoupper(trim($validated['code']));
        $discountType = $validated['discount_type'] ?? 'fixed';
        $categoryRule = $validated['category_rule'] ?? ($request->filled('excluded_category_id') ? 'exclude' : ($request->filled('category_id') ? 'only' : 'all'));
        $isUnlimited  = ($validated['usage_limit_mode'] ?? 'once') === 'unlimited';

        $expiresAt = $validated['expires_at']
            ? \Carbon\Carbon::parse($validated['expires_at'])->endOfDay()
            : null;

        $hasCategoryCol         = Schema::hasColumn('vouchers', 'category_id');
        $hasDiscountTypeCol     = Schema::hasColumn('vouchers', 'discount_type');
        $hasExcludedCategoryCol = Schema::hasColumn('vouchers', 'excluded_category_id');
        $hasCampaignCol         = Schema::hasColumn('vouchers', 'is_campaign');
        $isCampaign             = $hasCampaignCol && $request->boolean('is_campaign');

        $batchPrefix = $discountType === 'shipping' ? 'FREE ONGKIR ' : 'PROMO ';

        $voucherData = [
            'code'             => $code,
            'type'             => 'promo',
            'amount'           => $validated['amount'],
            'total_quota'      => $validated['total_quota'] ?? null,
            'used_count'       => 0,
            'limit_per_user'   => $isUnlimited ? 0 : 1,
            'limit_per_device' => $isUnlimited ? 0 : 1,
            'expires_at'       => $expiresAt,
            'batch_label'      => $batchPrefix . $code,
            'created_by'       => Auth::id(),
            'is_used'          => false,
        ];

        if ($hasDiscountTypeCol) {
            $voucherData['discount_type'] = $discountType;
        }
        if ($hasCampaignCol) {
            if ($isCampaign) {
                Voucher::where('is_campaign', true)->update(['is_campaign' => false]);
            }
            $voucherData['is_campaign'] = $isCampaign;
        }
        if ($hasCategoryCol) {
            $voucherData['category_id'] = ($categoryRule === 'only' && $request->filled('category_id'))
                ? $request->category_id
                : null;
        }
        if ($hasExcludedCategoryCol) {
            $voucherData['excluded_category_id'] = ($categoryRule === 'exclude' && $request->filled('excluded_category_id'))
                ? $request->excluded_category_id
                : null;
        }

        Voucher::create($voucherData);

        $jenisLabel = $discountType === 'shipping'
            ? 'Voucher Gratis Ongkir "' . $code . '" (maks. Rp ' . number_format($validated['amount'], 0, ',', '.') . ')'
            : 'Voucher Promo "' . $code . '"';
        $limitLabel = $isUnlimited
            ? 'tanpa batas pemakaian akun (maks. 1 voucher per checkout)'
            : 'aturan 1x per Akun & 1x per Perangkat';

        return redirect()
            ->route('admin.vouchers')
            ->with('success', $jenisLabel . ' berhasil dibuat dengan ' . $limitLabel . '!');
    }

    /**
     * Ambil data riwayat pemakaian voucher (JSON untuk modal), termasuk rekap asal sumber (IG/FB/Web).
     */
    public function usages(Voucher $voucher)
    {
        $rawUsages = $voucher->usages()
            ->with(['user', 'order'])
            ->latest()
            ->get();

        $sourceSummaryMap = [];

        $usages = $rawUsages->map(function ($u) use (&$sourceSummaryMap) {
            $srcKey   = $u->traffic_source ?: 'unknown';
            $srcLabel = $u->traffic_label ?: match ($srcKey) {
                'instagram' => 'Instagram',
                'facebook'  => 'Facebook',
                'meta_ads'  => 'Meta Ads (IG/FB)',
                'google'    => 'Google',
                'tiktok'    => 'TikTok',
                'whatsapp'  => 'WhatsApp',
                'direct'    => 'Website Sendiri (Direct)',
                default     => 'Belum Tercatat',
            };

            if (! isset($sourceSummaryMap[$srcKey])) {
                $sourceSummaryMap[$srcKey] = [
                    'source'          => $srcKey,
                    'label'           => $srcLabel,
                    'count'           => 0,
                    'total_discount'  => 0,
                ];
            }
            $sourceSummaryMap[$srcKey]['count']++;
            $sourceSummaryMap[$srcKey]['total_discount'] += (int) $u->discount_amount;

            return [
                'id'               => $u->id,
                'order_id'         => $u->order_id,
                'order_number'     => $u->order?->order_number ?? ('#' . $u->order_id),
                'user_id'          => $u->user_id,
                'user_name'        => $u->user?->name ?? 'Pengguna Dihapus',
                'user_email'       => $u->user?->email ?? '—',
                'device_id'        => $u->device_id,
                'device_label'     => $u->device_label ?: 'Browser / Perangkat',
                'ip_address'       => $u->ip_address ?: '—',
                'traffic_source'   => $srcKey,
                'traffic_label'    => $srcLabel,
                'traffic_campaign' => $u->traffic_campaign,
                'discount_amount'  => $u->discount_amount,
                'formatted_amount' => 'Rp ' . number_format($u->discount_amount, 0, ',', '.'),
                'created_at_human' => $u->created_at?->translatedFormat('d M Y, H:i') ?? '—',
            ];
        });

        uasort($sourceSummaryMap, fn ($a, $b) => $b['count'] <=> $a['count']);
        $sourceSummary = array_values(array_map(function ($s) {
            $s['formatted_total'] = 'Rp ' . number_format($s['total_discount'], 0, ',', '.');
            return $s;
        }, $sourceSummaryMap));

        return response()->json([
            'success' => true,
            'voucher' => [
                'id'               => $voucher->id,
                'code'             => $voucher->code,
                'discount_type'    => $voucher->discount_type ?? 'fixed',
                'is_free_shipping' => $voucher->isFreeShipping(),
                'is_unlimited'     => $voucher->hasUnlimitedPerUser() && $voucher->hasUnlimitedPerDevice(),
                'amount'           => $voucher->amount,
                'formatted_amount' => $voucher->formatted_amount,
                'used_count'       => $voucher->used_count,
                'total_quota'      => $voucher->total_quota,
                'quota_label'      => $voucher->total_quota ? ($voucher->used_count . ' / ' . $voucher->total_quota) : ($voucher->used_count . ' / Tanpa Batas'),
            ],
            'source_summary' => $sourceSummary,
            'usages'         => $usages,
        ]);
    }

    /**
     * Halaman cetak voucher (format F4).
     */
    public function print(Request $request)
    {
        $query = Voucher::query();

        if ($request->filled('batch')) {
            $query->where('batch_label', $request->batch);
        }

        if ($request->filled('ids')) {
            $ids = explode(',', $request->ids);
            $query->whereIn('id', $ids);
        }

        // Hanya cetak voucher yang belum dipakai
        $vouchers = $query->where('is_used', false)->orderBy('id')->get();

        if ($vouchers->isEmpty()) {
            return back()->with('error', 'Tidak ada voucher yang bisa dicetak.');
        }

        return view('admin.vouchers-print', compact('vouchers'));
    }

    /**
     * Hapus voucher yang belum digunakan (satu atau batch).
     */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'voucher_ids'   => 'nullable|array',
            'voucher_ids.*' => 'integer|exists:vouchers,id',
            'batch_label'   => 'nullable|string',
        ]);

        if (!empty($validated['voucher_ids'])) {
            $count = Voucher::whereIn('id', $validated['voucher_ids'])->delete();

            return back()->with('success', $count . ' voucher berhasil dihapus.');
        }

        if (!empty($validated['batch_label'])) {
            $count = Voucher::where('batch_label', $validated['batch_label'])->delete();

            return redirect()
                ->route('admin.vouchers')
                ->with('success', $count . ' voucher pada batch "' . $validated['batch_label'] . '" berhasil dihapus.');
        }

        return back()->with('error', 'Pilih voucher atau batch yang ingin dihapus.');
    }

    /**
     * Aktifkan / nonaktifkan tampilan kampanye klaim di halaman produk & katalog.
     */
    public function toggleCampaign(Voucher $voucher)
    {
        if (! Schema::hasColumn('vouchers', 'is_campaign')) {
            return back()->with('error', 'Kolom kampanye belum dimigrasi. Jalankan php artisan migrate.');
        }

        if (! $voucher->isPromo()) {
            return back()->with('error', 'Hanya voucher promo yang bisa ditampilkan sebagai kampanye klaim di toko.');
        }

        $aktifkan = ! (bool) $voucher->is_campaign;

        DB::transaction(function () use ($voucher, $aktifkan) {
            if ($aktifkan) {
                Voucher::where('id', '!=', $voucher->id)->where('is_campaign', true)->update(['is_campaign' => false]);
            }
            $voucher->update(['is_campaign' => $aktifkan]);
        });

        return back()->with('success', $aktifkan
            ? "Voucher {$voucher->code} sekarang tampil sebagai Promo Klaim di halaman toko!"
            : "Kampanye klaim untuk voucher {$voucher->code} dinonaktifkan.");
    }
}