<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminWebBannerController extends Controller
{
    /**
     * Tampilkan daftar banner.
     */
    public function index(Request $request)
    {
        $banners = Banner::orderBy('sort_order')->orderByDesc('created_at')->get();
        $categories = \App\Models\Category::where('is_active', true)->orderBy('name')->get();
        $products = \App\Models\Product::where('status', 'active')->orderBy('name')->get(['id', 'name', 'slug']);
        $heroBannerMode = \App\Models\WebsiteSetting::where('key', 'hero_banner_mode')->value('value') ?: 'slider';
        $hero3dSlides = json_decode(
            \App\Models\WebsiteSetting::where('key', 'hero_3d_slides')->value('value') ?: '[]',
            true
        ) ?: [];

        return view('admin.banners', compact('banners', 'categories', 'products', 'heroBannerMode', 'hero3dSlides'));
    }

    /**
     * Aturan berkas banner: batasnya berbeda untuk video dan gambar.
     */
    private function aturanBerkas(bool $wajib): array
    {
        $maksVideo  = (int) config('banner.maks_video_mb', 100);
        $maksGambar = (int) config('banner.maks_gambar_mb', 10);

        return [
            $wajib ? 'required' : 'nullable',
            'file',
            'mimes:jpeg,png,jpg,webp,mp4,mov,webm,ogg',
            function ($atribut, $berkas, $gagal) use ($maksVideo, $maksGambar) {
                if (! $berkas instanceof \Illuminate\Http\UploadedFile || ! $berkas->isValid()) {
                    return;
                }

                $video = str_starts_with((string) $berkas->getMimeType(), 'video/');
                $batasMb = $video ? $maksVideo : $maksGambar;

                if ($berkas->getSize() > $batasMb * 1024 * 1024) {
                    $gagal($video
                        ? 'Video banner maksimal ' . $maksVideo . ' MB. Berkasmu '
                          . number_format($berkas->getSize() / 1048576, 1) . ' MB.'
                        : 'Gambar banner maksimal ' . $maksGambar . ' MB. Berkasmu '
                          . number_format($berkas->getSize() / 1048576, 1) . ' MB.');
                }
            },
        ];
    }

    /**
     * Simpan banner baru.
     */
    public function store(Request $request)
    {
        $request->validate([
            'title'      => 'required|string|max:255',
            'subtitle'   => 'nullable|string|max:500',
            'image'      => $this->aturanBerkas(true),
            'link'       => 'nullable|string|max:500',
            'position'   => 'nullable|string',
            'sort_order' => 'nullable|integer|min:0',
            'starts_at'  => 'nullable|date',
            'ends_at'    => 'nullable|date|after_or_equal:starts_at',
        ]);

        $position = $request->position ?: 'hero';

        // Validasi maksimal 3 banner hero aktif
        if ($position === 'hero') {
            $count = Banner::where('position', 'hero')->count();
            if ($count >= 3) {
                return redirect()->back()->withErrors(['position' => 'Batas maksimal Banner Utama (Hero) adalah 3 banner. Harap hapus salah satu banner yang sudah ada terlebih dahulu.'])->withInput();
            }
        }

        $imagePath = $request->file('image')->store('banners', 'public');

        Banner::create([
            'title'      => $request->title,
            'subtitle'   => $request->subtitle,
            'image'      => $imagePath,
            'link'       => $request->link,
            'position'   => $position,
            'is_active'  => $request->has('is_active'),
            'sort_order' => $request->sort_order ?? 0,
            'starts_at'  => $request->starts_at ?: null,
            'ends_at'    => $request->ends_at ?: null,
        ]);

        return redirect()->route('admin.banners')->with('success', 'Banner berhasil ditambahkan!');
    }

    /**
     * Update banner yang sudah ada.
     */
    public function update(Request $request, Banner $banner)
    {
        $request->validate([
            'title'      => 'required|string|max:255',
            'subtitle'   => 'nullable|string|max:500',
            'image'      => $this->aturanBerkas(false),
            'link'       => 'nullable|string|max:500',
            'position'   => 'nullable|string',
            'sort_order' => 'nullable|integer|min:0',
            'starts_at'  => 'nullable|date',
            'ends_at'    => 'nullable|date|after_or_equal:starts_at',
        ]);

        $position = $request->position ?: 'hero';

        // Validasi maksimal 3 banner hero
        if ($position === 'hero') {
            $count = Banner::where('position', 'hero')->where('id', '!=', $banner->id)->count();
            if ($count >= 3) {
                return redirect()->back()->withErrors(['position' => 'Batas maksimal Banner Utama (Hero) adalah 3 banner. Harap hapus salah satu banner terlebih dahulu.'])->withInput();
            }
        }

        $data = [
            'title'      => $request->title,
            'subtitle'   => $request->subtitle,
            'link'       => $request->link,
            'position'   => $position,
            'is_active'  => $request->has('is_active'),
            'sort_order' => $request->sort_order ?? 0,
            'starts_at'  => $request->starts_at ?: null,
            'ends_at'    => $request->ends_at ?: null,
        ];

        if ($request->hasFile('image')) {
            // Hapus gambar lama
            if ($banner->image) {
                Storage::disk('public')->delete($banner->image);
            }
            $data['image'] = $request->file('image')->store('banners', 'public');
        }

        $banner->update($data);

        return redirect()->route('admin.banners')->with('success', 'Banner berhasil diperbarui!');
    }

    /**
     * Toggle status aktif/nonaktif banner.
     */
    public function toggle(Banner $banner)
    {
        $banner->update(['is_active' => !$banner->is_active]);

        $status = $banner->is_active ? 'diaktifkan' : 'dinonaktifkan';
        return redirect()->route('admin.banners')->with('success', "Banner berhasil {$status}!");
    }

    /**
     * Hapus banner.
     */
    public function destroy(Banner $banner)
    {
        if ($banner->image) {
            Storage::disk('public')->delete($banner->image);
        }

        $banner->delete();

        return redirect()->route('admin.banners')->with('success', 'Banner berhasil dihapus!');
    }

    /**
     * Ubah mode tampilan Hero Banner di beranda (slider biasa vs 3D Stage Sepatu).
     */
    public function updateHeroMode(Request $request)
    {
        $validated = $request->validate([
            'mode' => 'required|in:slider,3d',
        ]);

        \App\Models\WebsiteSetting::updateOrCreate(
            ['key' => 'hero_banner_mode'],
            [
                'value' => $validated['mode'],
                'type'  => 'string',
                'group' => 'appearance',
                'label' => 'Mode Hero Banner',
            ]
        );

        $label = $validated['mode'] === '3d' ? '3D Stage Sepatu' : 'Slider Banner Biasa';
        return redirect()->route('admin.banners')->with('success', "Mode Hero Banner diubah ke: {$label}.");
    }

    /**
     * Tambah item sepatu ke 3D Stage (otomatis kompres PNG ke WebP transparan bila GD mendukung).
     */
    public function storeHero3d(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'image'      => 'required|image|mimes:png,webp,jpg,jpeg|max:12288',
            'accent'     => 'nullable|in:red,blue,amber,emerald,purple',
            'subtitle'   => 'nullable|string|max:160',
        ]);

        $path = $this->simpanGambar3dRingan($request->file('image'));

        $slides = json_decode(
            \App\Models\WebsiteSetting::where('key', 'hero_3d_slides')->value('value') ?: '[]',
            true
        ) ?: [];

        $slides[] = [
            'id'         => uniqid('s3d_'),
            'product_id' => (int) $validated['product_id'],
            'image'      => $path,
            'accent'     => $validated['accent'] ?: 'red',
            'subtitle'   => trim((string) ($validated['subtitle'] ?? '')),
        ];

        \App\Models\WebsiteSetting::updateOrCreate(
            ['key' => 'hero_3d_slides'],
            [
                'value' => json_encode(array_values($slides)),
                'type'  => 'json',
                'group' => 'appearance',
                'label' => 'Daftar Produk 3D Stage',
            ]
        );

        return redirect()->route('admin.banners')->with('success', 'Produk 3D berhasil ditambahkan ke 3D Stage!');
    }

    /**
     * Hapus item dari 3D Stage.
     */
    public function destroyHero3d(string $slideId)
    {
        $slides = json_decode(
            \App\Models\WebsiteSetting::where('key', 'hero_3d_slides')->value('value') ?: '[]',
            true
        ) ?: [];

        $remaining = [];
        foreach ($slides as $slide) {
            if (($slide['id'] ?? '') === $slideId) {
                if (! empty($slide['image'])) {
                    Storage::disk('public')->delete($slide['image']);
                }
                continue;
            }
            $remaining[] = $slide;
        }

        \App\Models\WebsiteSetting::updateOrCreate(
            ['key' => 'hero_3d_slides'],
            [
                'value' => json_encode(array_values($remaining)),
                'type'  => 'json',
                'group' => 'appearance',
                'label' => 'Daftar Produk 3D Stage',
            ]
        );

        return redirect()->route('admin.banners')->with('success', 'Item 3D Stage berhasil dihapus.');
    }

    /**
     * Kompres gambar upload 3D menjadi WebP transparan max 900px agar ringan di HP.
     */
    private function simpanGambar3dRingan(\Illuminate\Http\UploadedFile $file): string
    {
        // Bila browser sudah mengompres ke WebP ringan (<= 500 KB), langsung simpan tanpa membebani RAM GD server
        if (strtolower((string) $file->getClientOriginalExtension()) === 'webp' && $file->getSize() <= 512 * 1024) {
            return $file->store('banners-3d', 'public');
        }

        try {
            if (function_exists('imagewebp') && function_exists('getimagesize')) {
                $srcPath = $file->getRealPath();
                $info = @getimagesize($srcPath);
                if ($info) {
                    [$w, $h, $type] = $info;
                    $src = match ($type) {
                        IMAGETYPE_PNG  => @imagecreatefrompng($srcPath),
                        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
                        IMAGETYPE_JPEG => @imagecreatefromjpeg($srcPath),
                        default        => false,
                    };

                    if ($src) {
                        $maxSide = 900;
                        $scale = min(1.0, $maxSide / max(1, $w, $h));
                        $nw = max(1, (int) round($w * $scale));
                        $nh = max(1, (int) round($h * $scale));

                        $dst = imagecreatetruecolor($nw, $nh);
                        imagealphablending($dst, false);
                        imagesavealpha($dst, true);
                        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
                        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

                        $relPath = 'banners-3d/' . uniqid('shoe3d_') . '.webp';
                        $fullPath = Storage::disk('public')->path($relPath);
                        if (! is_dir(dirname($fullPath))) {
                            mkdir(dirname($fullPath), 0755, true);
                        }
                        $ok = @imagewebp($dst, $fullPath, 84);
                        imagedestroy($src);
                        imagedestroy($dst);

                        if ($ok && file_exists($fullPath)) {
                            return $relPath;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fallback ke simpan file asli bila GD gagal
        }

        return $file->store('banners-3d', 'public');
    }
}
