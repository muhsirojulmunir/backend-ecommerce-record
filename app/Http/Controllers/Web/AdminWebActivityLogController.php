<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DeviceDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminWebActivityLogController extends Controller
{
    /** Log module yang berasal dari interaksi toko (frontend), bukan admin. */
    private const SHOP_LOG_NAMES = ['pesanan', 'ulasan', 'pengembalian', 'checkout', 'keranjang', 'toko', 'rpay', 'rpaywithdrawal', 'produk', 'pencarian', 'evaluasi_web', 'kunjungan'];

    public function index(Request $request)
    {
        $tab = $request->get('tab', 'admin');
        if (! in_array($tab, ['admin', 'user', 'all'], true)) {
            $tab = 'admin';
        }

        $logs = $this->filtered($request, $tab)
            ->with('causer')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        // Hitung counter per tab
        $adminCount = Activity::whereHas('causer', fn ($q) => $q->whereIn('role', ['admin', 'super_admin']))->count();
        $userCount  = Activity::where(function ($q) {
            $q->whereHas('causer', fn ($q2) => $q2->where('role', 'customer'))
              ->orWhere(function ($q2) {
                  // Guest: causer_id null, log dari modul toko
                  $q2->whereNull('causer_id')->whereIn('log_name', self::SHOP_LOG_NAMES);
              });
        })->count();
        $allCount   = Activity::count();

        // Causers dropdown: disesuaikan per tab
        $causers = $this->caUsers($tab);

        // Filter periode untuk evaluasi seksi website (default: 30d)
        $dwellPeriod = $request->get('dwell_period', '30d');
        $dwellFrom   = $request->get('dwell_from');
        $dwellTo     = $request->get('dwell_to');

        if (filled($dwellFrom) || filled($dwellTo)) {
            $dwellPeriod = 'custom';
        } elseif (! in_array($dwellPeriod, ['today', '7d', '30d', 'all', 'custom'], true)) {
            $dwellPeriod = '30d';
        }

        $todayVisitors = $this->buildDailyVisitorsData(Carbon::today(), Carbon::today());
        $todayVisitorsSummary = $todayVisitors['series'][0] ?? ['total' => 0, 'users' => 0, 'guests' => 0];

        return view('admin.activity-logs', [
            'tab'          => $tab,
            'logs'         => $logs,
            'filters'      => [
                'log_name'     => $request->get('log_name', ''),
                'event'        => $request->get('event', ''),
                'causer'       => $request->get('causer', ''),
                'source'       => $request->get('source', ''),
                'from'         => $request->get('from', ''),
                'to'           => $request->get('to', ''),
                'search'       => $request->get('search', ''),
                'dwell_period' => $dwellPeriod,
                'dwell_from'   => $dwellFrom,
                'dwell_to'     => $dwellTo,
            ],
            'dwellPeriod'  => $dwellPeriod,
            'dwellFrom'    => $dwellFrom,
            'dwellTo'      => $dwellTo,
            'logNames'     => Activity::select('log_name')->distinct()->orderBy('log_name')->pluck('log_name')->filter()->values(),
            'causers'      => $causers,
            'stats'        => $this->stats(),
            'analytics'    => $this->analytics($dwellPeriod, $request, $dwellFrom, $dwellTo),
            'todayVisitors' => $todayVisitorsSummary,
            'tabCounts'    => [
                'admin' => $adminCount,
                'user'  => $userCount,
                'all'   => $allCount,
            ],
        ]);
    }

    /**
     * Endpoint JSON: Grafik kunjungan harian website (dihitung per orang unik per hari).
     * 1 orang yang membuka banyak menu/halaman tetap dihitung 1 kunjungan pada hari tersebut.
     */
    public function visitChart(Request $request)
    {
        $period = $request->get('period', '14d');
        $from   = $this->parseDate($request->get('from'));
        $to     = $this->parseDate($request->get('to'));

        $today = Carbon::today();

        if ($from || $to) {
            $start = ($from ?? $to)->copy()->startOfDay();
            $end   = ($to ?? $from)->copy()->startOfDay();
            if ($start->gt($end)) {
                [$start, $end] = [$end, $start];
            }
            if ($end->gt($today)) {
                $end = $today->copy();
            }
            // Batasi maksimal 90 hari agar grafik tetap ringan & terbaca
            if ($start->diffInDays($end) > 89) {
                $start = $end->copy()->subDays(89);
            }
            $period = 'custom';
        } else {
            $days = match ($period) {
                '7d'  => 7,
                '30d' => 30,
                '90d' => 90,
                default => 14,
            };
            if (! in_array($period, ['7d', '14d', '30d', '90d'], true)) {
                $period = '14d';
            }
            $end   = $today->copy();
            $start = $today->copy()->subDays($days - 1);
        }

        $data = $this->buildDailyVisitorsData($start, $end);
        $data['period'] = $period;
        $data['from']   = $start->toDateString();
        $data['to']     = $end->toDateString();

        return response()->json($data);
    }

    /**
     * Unduh log sesuai filter aktif sebagai CSV, termasuk kolom Perangkat.
     */
    public function export(Request $request): StreamedResponse
    {
        $tab  = $request->get('tab', 'admin');
        $logs = $this->filtered($request, $tab)->with('causer')->latest('id')->limit(5000)->get();

        return response()->streamDownload(function () use ($logs) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM supaya Excel membaca UTF-8 dengan benar
            fputcsv($out, ['Waktu', 'Tab', 'Modul', 'Aksi', 'Deskripsi', 'Pelaku', 'Peran', 'Perangkat', 'IP', 'Subjek', 'Perubahan'], escape: '');

            foreach ($logs as $log) {
                $device     = DeviceDetector::fromActivity($log);
                $actorInfo  = DeviceDetector::actorInfo($log);
                $props      = is_array($log->properties) ? $log->properties : $log->properties->toArray();

                fputcsv($out, [
                    $log->created_at?->format('d/m/Y H:i:s'),
                    $actorInfo['type'],
                    $log->log_name,
                    $log->event ?? '-',
                    $log->description,
                    $actorInfo['name'],
                    $actorInfo['role_label'],
                    $device['formatted'] ?? '-',
                    $props['ip'] ?? '-',
                    class_basename($log->subject_type ?? '') . ' #' . ($log->subject_id ?? '-'),
                    json_encode($props, JSON_UNESCAPED_UNICODE),
                ], escape: '');
            }

            fclose($out);
        }, 'log-aktivitas-' . now()->format('Y-m-d-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Hapus log yang lebih tua dari sekian hari.
     */
    public function prune(Request $request)
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:7', 'max:3650'],
        ], [
            'days.min' => 'Demi keamanan, log yang berumur kurang dari 7 hari tidak bisa dihapus.',
        ]);

        $cutoff  = now()->subDays($data['days']);
        $deleted = Activity::where('created_at', '<', $cutoff)->delete();

        return redirect()->route('admin.activity-logs')->with(
            'success',
            $deleted > 0
                ? "{$deleted} catatan log yang lebih tua dari {$data['days']} hari berhasil dihapus."
                : "Tidak ada log yang lebih tua dari {$data['days']} hari."
        );
    }

    // ─── Helper privat ────────────────────────────────────────────────────────

    /**
     * Membangun query Activity dengan filter tab + filter UI.
     */
    private function filtered(Request $request, string $tab)
    {
        $query = Activity::query();

        // Filter berdasarkan tab
        match ($tab) {
            'admin' => $query->whereHas('causer', fn ($q) => $q->whereIn('role', ['admin', 'super_admin'])),
            'user'  => $query->where(function ($q) {
                $q->whereHas('causer', fn ($q2) => $q2->where('role', 'customer'))
                  ->orWhere(function ($q2) {
                      $q2->whereNull('causer_id')->whereIn('log_name', self::SHOP_LOG_NAMES);
                  });
            }),
            default => null, // 'all' — tidak ada filter tambahan
        };

        // Filter form: modul
        if (filled($request->get('log_name'))) {
            $query->where('log_name', $request->get('log_name'));
        }

        // Filter form: aksi
        if (filled($request->get('event'))) {
            $query->where('event', $request->get('event'));
        }

        // Filter form: pelaku (tidak berlaku untuk tab user agar tidak konflik dengan filter guest)
        if (filled($request->get('causer'))) {
            $query->where('causer_id', $request->get('causer'));
        }

        // Filter form: sumber kedatangan (instagram, facebook, meta_ads, google, tiktok, whatsapp, direct, dll)
        if (filled($source = $request->get('source'))) {
            $query->where('properties->source->channel', $source);
        }

        if ($from = $this->parseDate($request->get('from'))) {
            $query->where('created_at', '>=', $from->startOfDay());
        }

        if ($to = $this->parseDate($request->get('to'))) {
            $query->where('created_at', '<=', $to->endOfDay());
        }

        if (filled($search = $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                  ->orWhere('subject_type', 'like', "%{$search}%")
                  ->orWhere('properties', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * Daftar user untuk dropdown filter Pelaku, disesuaikan per tab.
     */
    private function caUsers(string $tab)
    {
        $causerIds = Activity::when($tab === 'admin', fn ($q) =>
            $q->whereHas('causer', fn ($q2) => $q2->whereIn('role', ['admin', 'super_admin']))
        )->when($tab === 'user', fn ($q) =>
            $q->whereHas('causer', fn ($q2) => $q2->where('role', 'customer'))
        )->whereNotNull('causer_id')->distinct()->pluck('causer_id');

        return User::whereIn('id', $causerIds)->orderBy('name')->get(['id', 'name', 'email', 'role']);
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function stats(): array
    {
        return [
            'total'   => Activity::count(),
            'today'   => Activity::whereDate('created_at', today())->count(),
            'week'    => Activity::where('created_at', '>=', now()->subDays(7))->count(),
            'created' => Activity::where('event', 'created')->count(),
            'updated' => Activity::where('event', 'updated')->count(),
            'deleted' => Activity::where('event', 'deleted')->count(),
        ];
    }

    /**
     * Hitung analitik login, rasio perangkat, produk teratas, dan pencarian terpopuler.
     */
    private function analytics(?string $dwellPeriod = '30d', ?Request $request = null, ?string $dwellFrom = null, ?string $dwellTo = null): array
    {
        // 1. Statistik Login
        $loginQuery = Activity::where('log_name', 'auth')->where('event', 'login');

        $totalLogin    = (clone $loginQuery)->count();
        $todayLogin    = (clone $loginQuery)->whereDate('created_at', today())->count();
        $weekLogin     = (clone $loginQuery)->where('created_at', '>=', now()->subDays(7))->count();
        $adminLogin    = (clone $loginQuery)->whereHas('causer', fn ($q) => $q->whereIn('role', ['admin', 'super_admin']))->count();
        $customerLogin = (clone $loginQuery)->whereHas('causer', fn ($q) => $q->where('role', 'customer'))->count();

        // 2. Evaluasi Proporsi Perangkat (Sample 500 log terbaru)
        $recentLogs = Activity::latest('id')->limit(500)->get(['properties']);
        $mobile = 0;
        $desktop = 0;
        $tablet = 0;

        foreach ($recentLogs as $log) {
            $props   = is_array($log->properties) ? $log->properties : ($log->properties?->toArray() ?? []);
            $devType = $props['device']['device_type'] ?? $props['device_type'] ?? null;

            if ($devType === 'Mobile') {
                $mobile++;
            } elseif ($devType === 'Desktop') {
                $desktop++;
            } elseif ($devType === 'Tablet') {
                $tablet++;
            }
        }

        $totalDevices = $mobile + $desktop + $tablet;
        $mobilePct    = $totalDevices > 0 ? (int) round(($mobile / $totalDevices) * 100) : 0;
        $desktopPct   = $totalDevices > 0 ? (int) round(($desktop / $totalDevices) * 100) : 0;
        $tabletPct    = $totalDevices > 0 ? (int) round(($tablet / $totalDevices) * 100) : 0;

        // 3. Top 3 Produk Paling Banyak Dilihat (7 Hari Terakhir)
        $topViewedRaw = Activity::where('log_name', 'produk')
            ->where('event', 'view')
            ->where('created_at', '>=', now()->subDays(7))
            ->whereNotNull('subject_id')
            ->selectRaw('subject_id, COUNT(*) as views')
            ->groupBy('subject_id')
            ->orderByDesc('views')
            ->limit(3)
            ->get();

        $topProducts = [];
        if ($topViewedRaw->isNotEmpty()) {
            $productModels = \App\Models\Product::whereIn('id', $topViewedRaw->pluck('subject_id'))->get()->keyBy('id');
            foreach ($topViewedRaw as $row) {
                $prod = $productModels->get($row->subject_id);
                if ($prod) {
                    $topProducts[] = [
                        'id'    => $prod->id,
                        'name'  => $prod->name,
                        'views' => (int) $row->views,
                    ];
                }
            }
        }

        // 4. Top 3 Kata Kunci Pencarian (7 Hari Terakhir)
        $searchLogs = Activity::where('log_name', 'pencarian')
            ->where('created_at', '>=', now()->subDays(7))
            ->latest('id')
            ->limit(150)
            ->get(['properties']);

        $searchFreq = [];
        foreach ($searchLogs as $sLog) {
            $props = is_array($sLog->properties) ? $sLog->properties : ($sLog->properties?->toArray() ?? []);
            $kw    = strtolower(trim((string) ($props['keyword'] ?? '')));
            if ($kw !== '') {
                $searchFreq[$kw] = ($searchFreq[$kw] ?? 0) + 1;
            }
        }
        arsort($searchFreq);
        $topSearches = array_slice($searchFreq, 0, 3, true);

        // 5. Dwell Time Analytics — Evaluasi Seksi Website berdasarkan filter periode
        $dwellQuery = Activity::where('log_name', 'evaluasi_web')
            ->where('event', 'dwell')
            ->with('causer');

        // Filter rentang tanggal
        if (filled($dwellFrom) || filled($dwellTo)) {
            if (filled($dwellFrom)) {
                $dwellQuery->whereDate('created_at', '>=', $dwellFrom);
            }
            if (filled($dwellTo)) {
                $dwellQuery->whereDate('created_at', '<=', $dwellTo);
            }
        } elseif ($dwellPeriod === 'today') {
            $dwellQuery->where('created_at', '>=', now()->startOfDay());
        } elseif ($dwellPeriod === '7d') {
            $dwellQuery->where('created_at', '>=', now()->subDays(7));
        } elseif ($dwellPeriod === 'all') {
            // semua waktu tanpa batasan awal
        } elseif ($request && (filled($request->get('from')) || filled($request->get('to')))) {
            if (filled($request->get('from'))) {
                $dwellQuery->whereDate('created_at', '>=', $request->get('from'));
            }
            if (filled($request->get('to'))) {
                $dwellQuery->whereDate('created_at', '<=', $request->get('to'));
            }
        } else { // default '30d'
            $dwellQuery->where('created_at', '>=', now()->subDays(30));
        }

        $dwellLogs = $dwellQuery->latest('id')->get();

        $dwellAgg = []; // section_key => [label, total_seconds, views, pages => [...], viewers => [...]]

        foreach ($dwellLogs as $dl) {
            $props = is_array($dl->properties) ? $dl->properties : ($dl->properties?->toArray() ?? []);
            $key   = (string) ($props['section'] ?? $props['section_id'] ?? '');
            $lbl   = (string) ($props['label']   ?? $props['section_label'] ?? $key);
            $secs  = (int)    ($props['seconds'] ?? $props['duration_seconds'] ?? 0);
            $page  = (string) ($props['page']    ?? $props['page_url'] ?? $props['page_name'] ?? '');

            if ($key === '' || $secs <= 0) continue;

            if (!isset($dwellAgg[$key])) {
                $dwellAgg[$key] = [
                    'label'         => $lbl,
                    'total_seconds' => 0,
                    'views'         => 0,
                    'pages'         => [],
                    'viewers'       => [],
                ];
            }

            $dwellAgg[$key]['total_seconds'] += $secs;
            $dwellAgg[$key]['views']         += 1;

            if ($page !== '') {
                $dwellAgg[$key]['pages'][$page] = ($dwellAgg[$key]['pages'][$page] ?? 0) + 1;
            }

            // Identifikasi siapa orangnya (Pelaku)
            $actor  = DeviceDetector::actorInfo($dl);
            $device = DeviceDetector::fromActivity($dl);
            $ip     = $props['ip'] ?? '';

            if (!$actor['is_guest'] && $dl->causer) {
                $viewerKey   = 'u_' . $dl->causer_id;
                $viewerName  = $actor['name'];
                $viewerSub   = 'Customer' . ($actor['email'] ? ' · ' . $actor['email'] : '');
                $viewerType  = 'customer';
                $badgeClass  = 'bg-emerald-100 text-emerald-800 border-emerald-200';
                $icon        = 'fa-user-check';
            } else {
                $viewerKey   = 'g_' . ($ip ?: 'guest_' . $dl->id);
                $deviceShort = ($device['platform'] ?? 'Tamu') . ($device['browser'] ? ' · ' . $device['browser'] : '');
                $viewerName  = 'Pengunjung Tamu';
                $viewerSub   = $deviceShort . ($ip ? " [{$ip}]" : '');
                $viewerType  = 'guest';
                $badgeClass  = 'bg-amber-100 text-amber-800 border-amber-200';
                $icon        = 'fa-user-secret';
            }

            if (!isset($dwellAgg[$key]['viewers'][$viewerKey])) {
                $dwellAgg[$key]['viewers'][$viewerKey] = [
                    'name'        => $viewerName,
                    'sub'         => $viewerSub,
                    'type'        => $viewerType,
                    'badge_class' => $badgeClass,
                    'icon'        => $icon,
                    'count'       => 0,
                    'seconds'     => 0,
                ];
            }
            $dwellAgg[$key]['viewers'][$viewerKey]['count']   += 1;
            $dwellAgg[$key]['viewers'][$viewerKey]['seconds'] += $secs;
        }

        // Urutkan seksi berdasarkan total detik tertinggi (tanpa dibatasi 10 saja)
        uasort($dwellAgg, fn ($a, $b) => $b['total_seconds'] <=> $a['total_seconds']);

        $totalDwellSecs = array_sum(array_column($dwellAgg, 'total_seconds'));

        $dwellSections = [];
        foreach ($dwellAgg as $sectionKey => $d) {
            $avgSecs = $d['views'] > 0 ? (int) round($d['total_seconds'] / $d['views']) : 0;
            $pct     = $totalDwellSecs > 0 ? round(($d['total_seconds'] / $totalDwellSecs) * 100, 1) : 0;

            // Urutkan rincian viewers dari detik terbanyak
            uasort($d['viewers'], fn ($a, $b) => $b['seconds'] <=> $a['seconds']);

            $dwellSections[] = [
                'section'              => $sectionKey,
                'label'                => $d['label'],
                'total_seconds'        => $d['total_seconds'],
                'avg_seconds'          => $avgSecs,
                'views'                => $d['views'],
                'pct'                  => $pct,
                'pages'                => array_keys($d['pages']),
                'unique_viewers_count' => count($d['viewers']),
                'viewers'              => array_values(array_slice($d['viewers'], 0, 8)), // daftar pengunjung teratas
            ];
        }

        $popupRows = DB::table('activity_log')
            ->where('log_name', 'trust_popup')
            ->selectRaw('event, COUNT(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event');

        return [
            'login' => [
                'total'    => $totalLogin,
                'today'    => $todayLogin,
                'week'     => $weekLogin,
                'admin'    => $adminLogin,
                'customer' => $customerLogin,
            ],
            'devices' => [
                'total'       => $totalDevices,
                'mobile'      => $mobile,
                'desktop'     => $desktop,
                'tablet'      => $tablet,
                'mobile_pct'  => $mobilePct,
                'desktop_pct' => $desktopPct,
                'tablet_pct'  => $tabletPct,
            ],
            'top_products'      => $topProducts,
            'top_searches'      => $topSearches,
            'dwell_sections'    => $dwellSections,
            'dwell_total_secs'  => $totalDwellSecs,
            'dwell_comparison'  => $this->buildDwellComparison($dwellPeriod, $dwellFrom, $dwellTo, $request),
            'trust_popup'       => [
                'shopee'       => (int) ($popupRows['shopee'] ?? 0),
                'tiktok'       => (int) ($popupRows['tiktok'] ?? 0),
                'continue_web' => (int) ($popupRows['continue_web'] ?? 0),
                'product'      => (int) ($popupRows['product'] ?? 0),
            ],
        ];
    }

    /**
     * Hitung perbandingan atensi seksi website hari ke hari (Day-over-Day Dwell Comparison).
     */
    private function buildDwellComparison(?string $dwellPeriod, ?string $dwellFrom, ?string $dwellTo, ?Request $request = null): array
    {
        $dayNames   = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        $monthNames = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

        $today = Carbon::today();
        $isSingleDate = false;
        $dates = [];
        $baselineDate = null;

        // 1. Tentukan tanggal-tanggal yang akan dikomparasikan
        if (filled($dwellFrom) && filled($dwellTo) && $dwellFrom === $dwellTo) {
            $isSingleDate = true;
            $selDate      = Carbon::parse($dwellFrom);
            $baselineDate = $selDate->copy()->subDay()->toDateString();
            $dates        = [$baselineDate, $selDate->toDateString()];
        } elseif (filled($dwellFrom) && !filled($dwellTo)) {
            $isSingleDate = true;
            $selDate      = Carbon::parse($dwellFrom);
            $baselineDate = $selDate->copy()->subDay()->toDateString();
            $dates        = [$baselineDate, $selDate->toDateString()];
        } elseif (!filled($dwellFrom) && filled($dwellTo)) {
            $isSingleDate = true;
            $selDate      = Carbon::parse($dwellTo);
            $baselineDate = $selDate->copy()->subDay()->toDateString();
            $dates        = [$baselineDate, $selDate->toDateString()];
        } elseif (filled($dwellFrom) && filled($dwellTo)) {
            $start = Carbon::parse($dwellFrom)->startOfDay();
            $end   = Carbon::parse($dwellTo)->startOfDay();
            if ($start->gt($end)) {
                [$start, $end] = [$end, $start];
            }
            $diffDays = $start->diffInDays($end);
            if ($diffDays === 0) {
                $isSingleDate = true;
                $baselineDate = $start->copy()->subDay()->toDateString();
                $dates        = [$baselineDate, $start->toDateString()];
            } else {
                if ($diffDays > 14) {
                    $start = $end->copy()->subDays(13);
                }
                $baselineDate = $start->copy()->subDay()->toDateString();
                $cursor = $start->copy();
                while ($cursor->lte($end)) {
                    $dates[] = $cursor->toDateString();
                    $cursor->addDay();
                }
            }
        } elseif ($dwellPeriod === 'today') {
            $isSingleDate = true;
            $baselineDate = $today->copy()->subDay()->toDateString();
            $dates        = [$baselineDate, $today->toDateString()];
        } else {
            // Default (7d, 30d, all): Tampilkan 7 hari terakhir s/d hari ini
            $baselineDate = $today->copy()->subDays(7)->toDateString();
            for ($i = 6; $i >= 0; $i--) {
                $dates[] = $today->copy()->subDays($i)->toDateString();
            }
        }

        // Query log evaluasi_web dari baselineDate s/d tanggal terakhir
        $minDate = $baselineDate;
        $maxDate = end($dates);

        $logs = Activity::where('log_name', 'evaluasi_web')
            ->where('event', 'dwell')
            ->whereDate('created_at', '>=', $minDate)
            ->whereDate('created_at', '<=', $maxDate)
            ->get(['id', 'properties', 'created_at', 'causer_id']);

        $dailySectionSecs    = [];
        $dailySectionViews   = [];
        $dailySectionViewers = [];
        $dailyTotalViewers   = [];
        $sectionTotalViewers = [];
        $periodTotalViewers  = [];
        $sectionMeta         = [];

        foreach ($logs as $dl) {
            $props = is_array($dl->properties) ? $dl->properties : ($dl->properties?->toArray() ?? []);
            $key   = (string) ($props['section'] ?? $props['section_id'] ?? '');
            $lbl   = (string) ($props['label']   ?? $props['section_label'] ?? $key);
            $secs  = (int)    ($props['seconds'] ?? $props['duration_seconds'] ?? 0);
            $page  = (string) ($props['page']    ?? $props['page_url'] ?? $props['page_name'] ?? '');

            if ($key === '' || $secs <= 0) continue;

            $dateStr = $dl->created_at->format('Y-m-d');

            // Identifikasi visitor key unik (tanpa eager-load relasi causer)
            $ip        = (string) ($props['ip'] ?? '');
            $viewerKey = $dl->causer_id
                ? 'u_' . $dl->causer_id
                : 'g_' . ($ip ?: 'guest_' . $dl->id);

            if (!isset($sectionMeta[$key])) {
                $sectionMeta[$key] = [
                    'label' => $lbl,
                    'pages' => [],
                ];
            }
            if ($page !== '') {
                $sectionMeta[$key]['pages'][$page] = true;
            }

            $dailySectionSecs[$dateStr][$key]                = ($dailySectionSecs[$dateStr][$key] ?? 0) + $secs;
            $dailySectionViews[$dateStr][$key]               = ($dailySectionViews[$dateStr][$key] ?? 0) + 1;
            $dailySectionViewers[$dateStr][$key][$viewerKey] = true;
            $dailyTotalViewers[$dateStr][$viewerKey]         = true;
            $sectionTotalViewers[$key][$viewerKey]           = true;
            $periodTotalViewers[$viewerKey]                  = true;
        }

        // Siapkan header tanggal terformat untuk UI
        $dateHeaders = [];
        foreach ($dates as $idx => $dStr) {
            $cDate   = Carbon::parse($dStr);
            $dwIdx   = $cDate->dayOfWeek; // 0=Sunday
            $mIdx    = $cDate->month;
            $dayName = $dayNames[$dwIdx] ?? '';
            $monName = $monthNames[$mIdx] ?? '';

            $isToday = ($dStr === $today->toDateString());
            $isYesterday = ($dStr === $today->copy()->subDay()->toDateString());

            $label = "{$dayName}, {$cDate->day} {$monName}";
            $sub   = $isToday ? 'Hari Ini' : ($isYesterday ? 'Kemarin' : '');

            if ($isSingleDate && $idx === 0) {
                $sub = 'Acuan (H-1)';
            } elseif ($isSingleDate && $idx === 1) {
                $sub = 'Hari Dipilih';
            }

            $dateHeaders[$dStr] = [
                'date'        => $dStr,
                'day_name'    => $dayName,
                'formatted'   => $label,
                'badge'       => $sub,
                'is_today'    => $isToday,
                'is_baseline' => ($isSingleDate && $idx === 0),
            ];
        }

        // Urutkan seksi berdasarkan total detik sepanjang periode
        $sectionTotalSecs = [];
        foreach (array_keys($sectionMeta) as $secKey) {
            $tot = 0;
            foreach ($dates as $dStr) {
                $tot += ($dailySectionSecs[$dStr][$secKey] ?? 0);
            }
            $sectionTotalSecs[$secKey] = $tot;
        }
        arsort($sectionTotalSecs);

        // Bangun data matriks seksi
        $matrixSections = [];
        foreach ($sectionTotalSecs as $secKey => $totalPeriodSecs) {
            $meta  = $sectionMeta[$secKey];
            $days  = [];

            foreach ($dates as $idx => $dStr) {
                $curSecs     = $dailySectionSecs[$dStr][$secKey] ?? 0;
                $curViews    = $dailySectionViews[$dStr][$secKey] ?? 0;
                $curVisitors = isset($dailySectionViewers[$dStr][$secKey]) ? count($dailySectionViewers[$dStr][$secKey]) : 0;

                // Tentukan hari pembanding sebelumnya
                if ($isSingleDate) {
                    $prevDStr = ($idx === 1) ? $dates[0] : null;
                } else {
                    $prevDStr = ($idx === 0) ? $baselineDate : $dates[$idx - 1];
                }

                $prevSecs     = $prevDStr ? ($dailySectionSecs[$prevDStr][$secKey] ?? 0) : null;
                $prevVisitors = ($prevDStr && isset($dailySectionViewers[$prevDStr][$secKey]))
                    ? count($dailySectionViewers[$prevDStr][$secKey])
                    : ($prevDStr ? 0 : null);

                // Hitung delta % durasi
                $deltaPct = null;
                $trend    = 'none';

                if ($prevSecs !== null) {
                    if ($prevSecs > 0) {
                        $diff = $curSecs - $prevSecs;
                        $deltaPct = round(($diff / $prevSecs) * 100, 1);
                        if ($deltaPct > 0) {
                            $trend = 'up';
                        } elseif ($deltaPct < 0) {
                            $trend = 'down';
                        } else {
                            $trend = 'same';
                        }
                    } elseif ($prevSecs === 0 && $curSecs > 0) {
                        $deltaPct = 100.0;
                        $trend    = 'new';
                    } elseif ($prevSecs === 0 && $curSecs === 0) {
                        $deltaPct = 0.0;
                        $trend    = 'same';
                    }
                }

                // Hitung delta % pengunjung
                $vDeltaPct = null;
                $vTrend    = 'none';

                if ($prevVisitors !== null) {
                    if ($prevVisitors > 0) {
                        $vDiff = $curVisitors - $prevVisitors;
                        $vDeltaPct = round(($vDiff / $prevVisitors) * 100, 1);
                        if ($vDeltaPct > 0) {
                            $vTrend = 'up';
                        } elseif ($vDeltaPct < 0) {
                            $vTrend = 'down';
                        } else {
                            $vTrend = 'same';
                        }
                    } elseif ($prevVisitors === 0 && $curVisitors > 0) {
                        $vDeltaPct = 100.0;
                        $vTrend    = 'new';
                    } elseif ($prevVisitors === 0 && $curVisitors === 0) {
                        $vDeltaPct = 0.0;
                        $vTrend    = 'same';
                    }
                }

                // Format durasi
                $mins = intdiv($curSecs, 60);
                $secs = $curSecs % 60;
                $formatted = ($mins > 0 ? $mins . 'm ' : '') . $secs . 'd';

                $days[$dStr] = [
                    'seconds'            => $curSecs,
                    'formatted'          => $formatted,
                    'views'              => $curViews,
                    'delta_pct'          => $deltaPct,
                    'trend'              => $trend,
                    'visitors'           => $curVisitors,
                    'visitors_delta_pct' => $vDeltaPct,
                    'visitors_trend'     => $vTrend,
                ];
            }

            $matrixSections[] = [
                'key'                   => $secKey,
                'label'                 => $meta['label'],
                'pages'                 => array_keys($meta['pages']),
                'total_period_seconds'  => $totalPeriodSecs,
                'total_period_visitors' => isset($sectionTotalViewers[$secKey]) ? count($sectionTotalViewers[$secKey]) : 0,
                'days'                  => $days,
            ];
        }

        // Hitung total web per hari
        $dailyTotals = [];
        foreach ($dates as $idx => $dStr) {
            $dayTot = 0;
            foreach ($sectionMeta as $secKey => $meta) {
                $dayTot += ($dailySectionSecs[$dStr][$secKey] ?? 0);
            }
            $dayTotVisitors = isset($dailyTotalViewers[$dStr]) ? count($dailyTotalViewers[$dStr]) : 0;

            $prevDStr = ($isSingleDate && $idx === 1)
                ? $dates[0]
                : (($idx === 0) ? $baselineDate : $dates[$idx - 1]);

            $prevSecs = null;
            $prevTotVisitors = null;
            if ($prevDStr) {
                $prevSecs = 0;
                foreach ($sectionMeta as $secKey => $meta) {
                    $prevSecs += ($dailySectionSecs[$prevDStr][$secKey] ?? 0);
                }
                $prevTotVisitors = isset($dailyTotalViewers[$prevDStr]) ? count($dailyTotalViewers[$prevDStr]) : 0;
            }

            // Delta durasi total
            $deltaPct = null;
            $trend    = 'none';

            if ($prevSecs !== null) {
                if ($prevSecs > 0) {
                    $diff = $dayTot - $prevSecs;
                    $deltaPct = round(($diff / $prevSecs) * 100, 1);
                    $trend = $deltaPct > 0 ? 'up' : ($deltaPct < 0 ? 'down' : 'same');
                } elseif ($prevSecs === 0 && $dayTot > 0) {
                    $deltaPct = 100.0;
                    $trend    = 'new';
                } elseif ($prevSecs === 0 && $dayTot === 0) {
                    $deltaPct = 0.0;
                    $trend    = 'same';
                }
            }

            // Delta pengunjung total
            $vDeltaPct = null;
            $vTrend    = 'none';

            if ($prevTotVisitors !== null) {
                if ($prevTotVisitors > 0) {
                    $vDiff = $dayTotVisitors - $prevTotVisitors;
                    $vDeltaPct = round(($vDiff / $prevTotVisitors) * 100, 1);
                    $vTrend = $vDeltaPct > 0 ? 'up' : ($vDeltaPct < 0 ? 'down' : 'same');
                } elseif ($prevTotVisitors === 0 && $dayTotVisitors > 0) {
                    $vDeltaPct = 100.0;
                    $vTrend    = 'new';
                } elseif ($prevTotVisitors === 0 && $dayTotVisitors === 0) {
                    $vDeltaPct = 0.0;
                    $vTrend    = 'same';
                }
            }

            $mins = intdiv($dayTot, 60);
            $secs = $dayTot % 60;

            $dailyTotals[$dStr] = [
                'total_seconds'      => $dayTot,
                'formatted'          => ($mins > 0 ? $mins . 'm ' : '') . $secs . 'd',
                'delta_pct'          => $deltaPct,
                'trend'              => $trend,
                'total_visitors'     => $dayTotVisitors,
                'visitors_delta_pct' => $vDeltaPct,
                'visitors_trend'     => $vTrend,
            ];
        }

        $latestDate  = end($dates);
        $latestTotal = $dailyTotals[$latestDate] ?? null;

        return [
            'dates'                 => $dateHeaders,
            'sections'              => $matrixSections,
            'daily_totals'          => $dailyTotals,
            'single_date_mode'      => $isSingleDate,
            'grand_total_visitors'  => count($periodTotalViewers),
            'latest_total'          => $latestTotal,
            'latest_date'           => $latestDate,
        ];
    }

    /**
     * Hitung jumlah pengunjung unik harian (User Login + Tamu) per orang per hari.
     * 1 orang yang membuka banyak menu/halaman pada hari yang sama tetap dihitung 1 orang.
     */
    private function buildDailyVisitorsData(Carbon $startDate, Carbon $endDate): array
    {
        $dayNames   = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        $monthNames = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

        $start = $startDate->copy()->startOfDay();
        $end   = $endDate->copy()->endOfDay();

        $allowedLogNames = array_merge(self::SHOP_LOG_NAMES, ['auth']);

        $rows = DB::table('activity_log')
            ->leftJoin('users', 'users.id', '=', 'activity_log.causer_id')
            ->whereBetween('activity_log.created_at', [$start, $end])
            ->where(function ($q) use ($allowedLogNames) {
                $q->whereIn('activity_log.log_name', $allowedLogNames)
                  ->orWhere('users.role', 'customer');
            })
            ->where(function ($q) {
                $q->whereNull('users.role')
                  ->orWhereNotIn('users.role', ['admin', 'super_admin']);
            })
            ->select([
                'activity_log.created_at',
                'activity_log.causer_id',
                'activity_log.log_name',
                'activity_log.properties',
            ])
            ->cursor();

        $dailyUsers      = [];
        $dailyGuestsRaw  = [];
        $userVidOnDate   = [];
        $userIpUaOnDate  = [];

        $periodUsers     = [];
        $periodGuestsRaw = [];
        $periodUserVid   = [];
        $periodUserIpUa  = [];

        $personSource        = [];
        $guestToUserMap      = [];
        $verifiedEntities    = [];
        $botEventsFiltered   = 0;

        $humanInteractiveLogs = ['evaluasi_web', 'auth', 'keranjang', 'checkout', 'pesanan', 'ulasan', 'pengembalian', 'rpay', 'rpaywithdrawal'];

        foreach ($rows as $row) {
            $props = json_decode($row->properties ?? '{}', true);
            if (! is_array($props)) {
                $props = [];
            }

            $ua = trim((string) ($props['user_agent'] ?? ''));
            if ($ua !== '' && self::isBotUserAgent($ua)) {
                $botEventsFiltered++;
                continue;
            }

            $ip  = trim((string) ($props['ip'] ?? ''));
            $vid = trim((string) ($props['visitor_id'] ?? ''));

            if (! $row->causer_id && $ip === '' && $vid === '') {
                continue;
            }

            $dateStr = Carbon::parse($row->created_at)->format('Y-m-d');
            $uaHash  = $ua !== '' ? substr(md5($ua), 0, 10) : 'noua';
            $vidKey  = $vid !== '' ? 'v_' . $vid : null;
            $ipUaKey = $ip !== '' ? 'g_' . $ip . '_' . $uaHash : null;

            $sourceInfo = $this->extractSourceFromProps($props, $ua);
            $isHumanSignal = ! empty($props['verified_human']) || in_array((string) $row->log_name, $humanInteractiveLogs, true);

            if ($row->causer_id) {
                $uKey = 'u_' . $row->causer_id;
                $dailyUsers[$dateStr][$uKey] = true;
                $periodUsers[$uKey]          = true;

                if ($vidKey) {
                    $userVidOnDate[$dateStr][$vidKey] = true;
                    $periodUserVid[$vidKey]           = true;
                    $guestToUserMap[$vidKey]          = $uKey;
                }
                if ($ipUaKey) {
                    $userIpUaOnDate[$dateStr][$ipUaKey] = true;
                    $periodUserIpUa[$ipUaKey]           = true;
                    $guestToUserMap[$ipUaKey]           = $uKey;
                }

                $this->mergePreferredSource($personSource, $uKey, $sourceInfo);
                if ($isHumanSignal) {
                    $verifiedEntities[$uKey] = true;
                }
            } else {
                $guestKey = $vidKey ?? $ipUaKey;
                if (! $guestKey) {
                    continue;
                }
                $dailyGuestsRaw[$dateStr][$guestKey] = [
                    'vid'   => $vidKey,
                    'ip_ua' => $ipUaKey,
                ];
                $periodGuestsRaw[$guestKey] = [
                    'vid'   => $vidKey,
                    'ip_ua' => $ipUaKey,
                ];

                $this->mergePreferredSource($personSource, $guestKey, $sourceInfo);
                if ($isHumanSignal) {
                    $verifiedEntities[$guestKey] = true;
                }
            }
        }

        $series         = [];
        $sumDailyVisits = 0;
        $peakTotal      = 0;
        $peakDateLabel  = '-';

        $cursor = $start->copy();
        $endDay = $endDate->copy()->startOfDay();

        while ($cursor->lte($endDay)) {
            $dStr = $cursor->toDateString();

            $usersCount = isset($dailyUsers[$dStr]) ? count($dailyUsers[$dStr]) : 0;

            $guestsCount = 0;
            if (! empty($dailyGuestsRaw[$dStr])) {
                foreach ($dailyGuestsRaw[$dStr] as $gMeta) {
                    $alreadyLoggedInToday = ($gMeta['vid'] && isset($userVidOnDate[$dStr][$gMeta['vid']]))
                        || ($gMeta['ip_ua'] && isset($userIpUaOnDate[$dStr][$gMeta['ip_ua']]));

                    if (! $alreadyLoggedInToday) {
                        $guestsCount++;
                    }
                }
            }

            $totalCount      = $usersCount + $guestsCount;
            $sumDailyVisits += $totalCount;

            $dayName   = $dayNames[$cursor->dayOfWeek] ?? '';
            $monName   = $monthNames[$cursor->month] ?? '';
            $shortLbl  = "{$cursor->day} {$monName}";
            $fullDate  = "{$dayName}, {$cursor->day} {$monName} {$cursor->year}";

            if ($totalCount >= $peakTotal && $totalCount > 0) {
                $peakTotal     = $totalCount;
                $peakDateLabel = $fullDate;
            }

            $series[] = [
                'date'      => $dStr,
                'label'     => $shortLbl,
                'full_date' => $fullDate,
                'day_name'  => $dayName,
                'is_today'  => $cursor->isToday(),
                'users'     => $usersCount,
                'guests'    => $guestsCount,
                'total'     => $totalCount,
            ];

            $cursor->addDay();
        }

        // Gabungkan sumber & status human-verified guest yang login di periode ini ke akun user-nya
        $canonicalSources  = [];
        $canonicalVerified = [];
        foreach (array_keys($periodUsers) as $uKey) {
            if (isset($personSource[$uKey])) {
                $canonicalSources[$uKey] = $personSource[$uKey];
            }
            if (isset($verifiedEntities[$uKey])) {
                $canonicalVerified[$uKey] = true;
            }
        }

        $periodUniqueGuests = 0;
        foreach ($periodGuestsRaw as $gKey => $gMeta) {
            $mappedUser = ($gMeta['vid'] && isset($guestToUserMap[$gMeta['vid']]))
                ? $guestToUserMap[$gMeta['vid']]
                : (($gMeta['ip_ua'] && isset($guestToUserMap[$gMeta['ip_ua']])) ? $guestToUserMap[$gMeta['ip_ua']] : null);

            if ($mappedUser !== null) {
                if (isset($personSource[$gKey])) {
                    $this->mergePreferredSource($canonicalSources, $mappedUser, $personSource[$gKey]);
                }
                if (isset($verifiedEntities[$gKey])) {
                    $canonicalVerified[$mappedUser] = true;
                }
                continue;
            }

            $periodUniqueGuests++;
            if (isset($personSource[$gKey])) {
                $canonicalSources[$gKey] = $personSource[$gKey];
            }
            if (isset($verifiedEntities[$gKey])) {
                $canonicalVerified[$gKey] = true;
            }
        }

        $uniquePeoplePeriod   = count($periodUsers) + $periodUniqueGuests;
        $verifiedPeoplePeriod = count($canonicalVerified);

        // Hitung distribusi sumber kunjungan per orang unik
        $sourceCounts = [];
        foreach ($canonicalSources as $src) {
            $ch = $src['channel'];
            if (! isset($sourceCounts[$ch])) {
                $sourceCounts[$ch] = [
                    'channel' => $ch,
                    'label'   => $src['label'],
                    'is_ad'   => $src['is_ad'],
                    'count'   => 0,
                ];
            }
            $sourceCounts[$ch]['count']++;
            if ($src['is_ad']) {
                $sourceCounts[$ch]['is_ad'] = true;
            }
        }
        uasort($sourceCounts, fn ($a, $b) => $b['count'] <=> $a['count']);

        $sourcesList = [];
        foreach ($sourceCounts as $item) {
            $sourcesList[] = [
                'channel' => $item['channel'],
                'label'   => $item['label'],
                'is_ad'   => $item['is_ad'],
                'count'   => $item['count'],
                'pct'     => $uniquePeoplePeriod > 0 ? round(($item['count'] / $uniquePeoplePeriod) * 100, 1) : 0,
            ];
        }

        $totalDays  = max(1, count($series));
        $avgPerDay  = round($sumDailyVisits / $totalDays, 1);

        $todayStr   = Carbon::today()->toDateString();
        $todayEntry = collect($series)->firstWhere('date', $todayStr) ?? [
            'total'  => 0,
            'users'  => 0,
            'guests' => 0,
        ];

        $startLbl = $start->day . ' ' . ($monthNames[$start->month] ?? '') . ' ' . $start->year;
        $endLbl   = $endDay->day . ' ' . ($monthNames[$endDay->month] ?? '') . ' ' . $endDay->year;

        return [
            'series'  => $series,
            'sources' => $sourcesList,
            'summary' => [
                'today_total'            => $todayEntry['total'],
                'today_users'            => $todayEntry['users'],
                'today_guests'           => $todayEntry['guests'],
                'avg_per_day'            => $avgPerDay,
                'peak_total'             => $peakTotal,
                'peak_date_label'        => $peakDateLabel,
                'sum_daily_visits'       => $sumDailyVisits,
                'unique_people_period'   => $uniquePeoplePeriod,
                'verified_people_period' => $verifiedPeoplePeriod,
                'bot_events_filtered'    => $botEventsFiltered,
                'total_days'             => $totalDays,
                'period_label'           => "{$startLbl} — {$endLbl}",
            ],
        ];
    }

    private static function isBotUserAgent(string $ua): bool
    {
        return (bool) preg_match(
            '/(bot|crawl|spider|slurp|facebookexternalhit|meta-externalagent|meta-externalfetcher|facebookcatalog|adsbot|mediapartners-google|apis-google|whatsapp|telegrambot|discordbot|applebot|bingpreview|petalbot|yandex|bytespider|gptbot|claudebot|oai-searchbot|perplexitybot|semrush|ahrefs|mj12bot|curl\/|wget\/|python-requests|python-urllib|go-http-client|axios\/|node-fetch|scrapy|postman|insomnia|uptime|headless|phantomjs|selenium|webdriver|playwright|puppeteer|lighthouse)/i',
            $ua
        );
    }

    private function extractSourceFromProps(array $props, string $ua): array
    {
        $src = $props['source'] ?? null;
        if (is_array($src) && ! empty($src['channel'])) {
            return [
                'channel' => (string) $src['channel'],
                'label'   => (string) ($src['label'] ?? ucfirst((string) $src['channel'])),
                'is_ad'   => ! empty($src['is_ad']),
            ];
        }

        // Fallback untuk log lama sebelum fitur tracking sumber dipasang
        if ($ua !== '') {
            if (preg_match('/Instagram/i', $ua)) {
                return ['channel' => 'instagram', 'label' => 'Instagram', 'is_ad' => false];
            }
            if (preg_match('/(FBAN|FBAV|FB_IAB|FBIOS)/i', $ua)) {
                return ['channel' => 'facebook', 'label' => 'Facebook', 'is_ad' => false];
            }
            if (preg_match('/(BytedanceWebview|musical_ly|TikTok)/i', $ua)) {
                return ['channel' => 'tiktok', 'label' => 'TikTok', 'is_ad' => false];
            }
        }

        return ['channel' => 'unknown', 'label' => 'Log Lama (Sebelum Update)', 'is_ad' => false];
    }

    private function mergePreferredSource(array &$map, string $key, array $candidate): void
    {
        $priority = fn (array $s): int => match ($s['channel']) {
            'unknown' => 0,
            'direct'  => 1,
            default   => ($s['is_ad'] ? 3 : 2),
        };

        if (! isset($map[$key]) || $priority($candidate) > $priority($map[$key])) {
            $map[$key] = $candidate;
        }
    }
}
