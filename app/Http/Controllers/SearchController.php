<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Brand;
use App\Models\Sparepart;
use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;

class SearchController extends Controller
{
    public function index()
    {
        // Inisialisasi variabel pencarian dan pilihan model default untuk Blade.
        return view('search', [
            'results' => [
                'brands' => collect(),
                'spareparts' => collect()
            ],
            'query' => null,
            'model_choice' => 'resnet',
        ]);
    }

    /**
     * Memproses request pencarian teks dari form.
     */
    public function performSearch(Request $request)
    {
        $query = $request->input('search_query');

        if (empty($query)) {
            return view('search', [
                'results' => ['brands' => collect(), 'spareparts' => collect()],
                'query' => '',
                'model_choice' => 'resnet',
            ]);
        }

        $searchTerm = '%' . $query . '%';

        // 1. Pencarian data Brand
        $brands = Brand::where('nama_brand', 'like', $searchTerm)
                        ->limit(5)
                        ->get();

        // 2. Pencarian data Sparepart
        $spareparts = Sparepart::with(['brand', 'category', 'images'])
                                ->where(function ($q) use ($searchTerm) {
                                    $q->where('kode_barang', 'like', $searchTerm)
                                    ->orWhere('nama_barang', 'like', $searchTerm)
                                    ->orWhere('deskripsi', 'like', $searchTerm);
                                })
                                ->limit(20)
                                ->get();

        // 3. Gabungkan hasil
        $results = [
            'brands' => $brands,
            'spareparts' => $spareparts,
        ];

        return view('search', [
            'results' => $results,
            'query' => $query,
            'model_choice' => 'resnet',
        ]);
    }

    /** Process an image query with the selected FAISS feature model. */
    public function performImageSearch(Request $request)
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'max:5120'],
            'model_choice' => ['nullable', Rule::in(['resnet', 'mobilenet'])],
        ]);

        $modelChoice = $validated['model_choice'] ?? 'resnet';
        $queryImagePath = $request->file('image')->getRealPath();

        /** @var ResnetServiceClient $client */
        $client = app(ResnetServiceClient::class);
        $result = $client->searchImage($queryImagePath, $modelChoice, 5);

        if (!$result['success']) {
            Log::error('Python FAISS image search failed: ' . ($result['message'] ?? 'Unknown error'));
            return redirect()->route('search.index')->withErrors([
                'image_search' => 'Gagal mencari gambar. Pastikan layanan Python FAISS berjalan dan index sudah dibuat.',
            ]);
        }

        $faissResults = collect($result['results'] ?? [])
            ->filter(fn ($item) => isset($item['image_id']) && is_numeric($item['image_id']))
            ->values();
        $imageIds = $faissResults->pluck('image_id')->map(fn ($id) => (int) $id)->all();

        $imagesById = empty($imageIds)
            ? collect()
            : SparepartImage::with(['sparepart.brand', 'sparepart.category', 'sparepart.images'])
                ->whereIn('id', $imageIds)
                ->get()
                ->keyBy('id');

        // SQL whereIn does not retain FAISS order. Rebuild the collection by the
        // ranked response and carry the raw squared-L2 distance for each image.
        $rankedImages = $faissResults->map(function (array $item) use ($imagesById) {
            $image = $imagesById->get((int) $item['image_id']);
            if (!$image) {
                return null;
            }
            $image->faiss_distance = isset($item['distance']) && is_numeric($item['distance'])
                ? (float) $item['distance']
                : null;
            return $image;
        })->filter()->values();

        return view('search', [
            'results' => [
                'brands' => collect(),
                'spareparts' => collect(),
            ],
            'ranked_images' => $rankedImages,
            'latency_ms' => $result['latency_ms'] ?? null,
            'model_used' => $result['model_used'] ?? $modelChoice,
            'model_choice' => $modelChoice,
            'query' => 'Pencarian Gambar',
            'is_image_search' => true,
        ]);
    }

    
}