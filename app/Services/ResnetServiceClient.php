<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien HTTP ke layanan Flask FAISS dengan model ResNet50 dan MobileNetV3Small.
 * Image index/search dikirim sebagai multipart/form-data.
 *
 * Keuntungan dibanding memanggil `python script.py` per request:
 *  - Tidak ada cold-start TensorFlow + ResNet50 (~1-2 menit) di setiap request.
 *  - Setiap call hanya mengekstrak fitur 1 gambar (<1 detik).
 *
 * Service dijalankan terpisah lewat: scripts/faiss_service.py (lihat README).
 */
class ResnetServiceClient
{
    protected string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        $this->baseUrl = rtrim(
            $baseUrl ?? config('services.faiss.url', config('services.resnet.url', 'http://127.0.0.1:5005')),
            '/'
        );
    }

    /**
     * Cek apakah service hidup dan kedua model/index sudah siap.
     */
    public function isHealthy(): bool
    {
        try {
            $response = Http::timeout(3)->get($this->baseUrl . '/health');
            return $response->successful() && ($response->json('status') === 'ok');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Remove one image's FAISS vectors from both model indexes. */
    public function deleteImage(int $imageId): array
    {
        $modelResults = [];
        foreach (['resnet', 'mobilenet'] as $model) {
            $modelResults[$model] = $this->post('/delete', [
                'image_id' => $imageId,
                'model' => $model,
            ]);
        }

        $failed = array_filter($modelResults, fn (array $result) => !$result['success']);
        return [
            'success' => empty($failed),
            'image_id' => $imageId,
            'models' => $modelResults,
            'message' => empty($failed)
                ? "Vector gambar #{$imageId} berhasil dihapus dari kedua model."
                : 'Penghapusan vector gagal pada model: ' . implode(', ', array_keys($failed)),
        ];
    }

    /**
     * Index satu SparepartImage ke kedua indeks FAISS.
     * Sukses hanya jika resnet dan mobilenet sama-sama berhasil.
     */
    public function indexImage(string $absoluteImagePath, int $imageId): array
    {
        $modelResults = [];
        foreach (['resnet', 'mobilenet'] as $model) {
            $modelResults[$model] = $this->upload('/index', $absoluteImagePath, [
                'image_id' => (string) $imageId,
                'model' => $model,
            ]);
        }

        $failed = array_filter($modelResults, fn (array $result) => !$result['success']);
        return [
            'success' => empty($failed),
            'image_id' => $imageId,
            'models' => $modelResults,
            'message' => empty($failed)
                ? "Gambar #{$imageId} berhasil di-index pada kedua model."
                : 'Indexing gagal pada model: ' . implode(', ', array_keys($failed)),
        ];
    }

    /** Search a query image using a selected FAISS model. */
    public function searchImage(string $absoluteImagePath, string $model = 'resnet', int $topK = 5): array
    {
        return $this->upload('/search', $absoluteImagePath, [
            'model' => $model,
            'top_k' => (string) $topK,
        ]);
    }

    /** Compatibility alias for existing diagnostic commands. */
    public function search(string $absoluteImagePath, int $nResults = 5): array
    {
        $result = $this->searchImage($absoluteImagePath, 'resnet', $nResults);
        $result['ids'] = array_map(
            fn (array $item) => (string) ($item['image_id'] ?? ''),
            $result['results'] ?? []
        );
        $result['scores'] = array_map(
            fn (array $item) => $item['distance'] ?? null,
            $result['results'] ?? []
        );
        return $result;
    }

    /** Compatibility alias; the argument must be a SparepartImage ID. */
    public function deleteVector(int $imageId): array
    {
        return $this->deleteImage($imageId);
    }

    /** Multipart POST used for image upload endpoints. */
    protected function upload(string $path, string $absoluteImagePath, array $fields): array
    {
        if (!is_file($absoluteImagePath) || !is_readable($absoluteImagePath)) {
            return ['success' => false, 'message' => "File gambar tidak dapat dibaca: {$absoluteImagePath}"];
        }

        $handle = fopen($absoluteImagePath, 'rb');
        if ($handle === false) {
            return ['success' => false, 'message' => "Gagal membuka file gambar: {$absoluteImagePath}"];
        }

        try {
            // attach() sets multipart/form-data; scalar fields belong in post(),
            // not attach() (which would make them uploaded files in Flask).
            $request = Http::timeout(120)->acceptJson()
                ->attach('image', $handle, basename($absoluteImagePath));
            return $this->handleResponse($request->post($this->baseUrl . $path, $fields), $path);
        } catch (\Throwable $e) {
            return $this->handleException($path, $e);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /** Form-urlencoded POST for endpoints without a file payload. */
    protected function post(string $path, array $payload): array
    {
        try {
            $response = Http::timeout(120)->acceptJson()->asForm()
                ->post($this->baseUrl . $path, $payload);
            return $this->handleResponse($response, $path);
        } catch (\Throwable $e) {
            return $this->handleException($path, $e);
        }
    }

    protected function handleResponse(Response $response, string $path): array
    {
        if (!$response->successful()) {
            $message = 'Python service error (HTTP ' . $response->status() . '): ' . $response->body();
            Log::error('ResnetServiceClient ' . $path . ' failed: ' . $message);
            return ['success' => false, 'message' => $message];
        }

        $payload = (array) $response->json();
        return array_merge([
            'success' => in_array($payload['status'] ?? null, ['success', 'ok'], true),
            'message' => $payload['message'] ?? 'OK',
        ], $payload);
    }

    protected function handleException(string $path, \Throwable $exception): array
    {
        $message = 'Tidak dapat menghubungi Python service: ' . $exception->getMessage();
        Log::error('ResnetServiceClient ' . $path . ' exception: ' . $message);
        return ['success' => false, 'message' => $message];
    }
}
