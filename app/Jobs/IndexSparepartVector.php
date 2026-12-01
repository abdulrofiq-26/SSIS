<?php

namespace App\Jobs;

use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Mengekstrak fitur dari satu gambar sparepart dan menyimpannya ke kedua
 * indeks FAISS menggunakan primary key SparepartImage.id — DIJALANKAN DI BACKGROUND, sehingga
 * request HTTP `store()`/`update()` tidak lagi menunggu proses berat ini.
 *
 * Alur:
 *  1. Tandai `is_indexed = false` saat mulai.
 *  2. Panggil Python service (ResNetServiceClient) untuk index gambar.
 *  3. Set `is_indexed = true` bila berhasil; log error bila gagal.
 */
class IndexSparepartVector implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Jeda antar percobaan (detik) bila service Python sedang belum siap. */
    public int $backoff = 15;

    public function __construct(
        public int $imageId,
        public string $imagePath
    ) {
    }

    public function handle(ResnetServiceClient $client): void
    {
        $image = SparepartImage::with('sparepart')->find($this->imageId);
        if (!$image || !$image->sparepart) {
            Log::warning("IndexSparepartVector: gambar #{$this->imageId} tidak ditemukan, indexing dilewati.");
            return;
        }

        $absoluteImagePath = storage_path('app/public/' . $this->imagePath);
        if (!is_file($absoluteImagePath)) {
            Log::error("IndexSparepartVector: file gambar #{$this->imageId} tidak ditemukan: {$absoluteImagePath}");
            $image->sparepart->update(['is_indexed' => false]);
            return;
        }

        $result = $client->indexImage($absoluteImagePath, $image->id);
        if ($result['success']) {
            $image->sparepart->update([
                'is_indexed' => true,
                'vector_path' => $this->imagePath,
            ]);
            $otherImages = SparepartImage::where('sparepart_id', $image->sparepart_id)
                ->where('id', '!=', $image->id)
                ->get();
            foreach ($otherImages as $otherImage) {
                $otherPath = storage_path('app/public/' . $otherImage->path);
                if (!is_file($otherPath)) {
                    continue;
                }
                $otherResult = $client->indexImage($otherPath, $otherImage->id);
                if (!$otherResult['success']) {
                    throw new \RuntimeException(
                        "Indexing gagal untuk image_id #{$otherImage->id}: {$otherResult['message']}"
                    );
                }
            }
            Log::info("IndexSparepartVector: SUCCESS untuk image_id #{$image->id}.");
            return;
        }

        $image->sparepart->update(['is_indexed' => false]);
        throw new \RuntimeException(
            "IndexSparepartVector gagal untuk image_id #{$this->imageId}: {$result['message']}"
        );
    }

    /**
     * Dipanggil saat semua retry habis.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error("IndexSparepartVector PERMANENT FAILURE untuk image #{$this->imageId}: " . $exception->getMessage());

        $image = SparepartImage::with('sparepart')->find($this->imageId);
        if ($image && $image->sparepart) {
            $image->sparepart->update(['is_indexed' => false]);
        }
    }
}
