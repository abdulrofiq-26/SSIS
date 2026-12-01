<?php

namespace App\Console\Commands;

use App\Jobs\IndexSparepartVector;
use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Console\Command;

/**
 * Re-index setiap record sparepart_images ke kedua FAISS model.
 * Index lama ChromaDB tidak digunakan oleh command ini.
 *
 * Pemakaian:
 *   php artisan spareparts:reindex            # dispatch ke queue (background)
 *   php artisan spareparts:reindex --sync     # jalankan langsung (butuh service hidup)
 */
class ReindexSpareparts extends Command
{
    protected $signature = 'spareparts:reindex {--sync : Jalankan langsung tanpa queue}';

    protected $description = 'Re-index seluruh gambar sparepart ke FAISS (ResNet50 dan MobileNetV3Small).';

    public function handle(ResnetServiceClient $client): int
    {
        $images = SparepartImage::with('sparepart')->get();

        if ($images->isEmpty()) {
            $this->warn('Tidak ada gambar sparepart untuk di-index.');
            return self::SUCCESS;
        }

        // Peringatan bila service Python tidak hidup.
        if (!$client->isHealthy()) {
            $this->error('Python FAISS service tidak terdeteksi di ' . config('services.resnet.url'));
            $this->line('Jalankan dulu: scripts\\start_resnet_service.bat');
            return self::FAILURE;
        }

        $dispatched = 0;
        $skipped = 0;

        foreach ($images as $image) {
            $absolutePath = storage_path('app/public/' . $image->path);
            if (!$image->sparepart || !is_file($absolutePath)) {
                $this->warn("  - image #{$image->id}: sparepart/file tidak ditemukan, dilewati.");
                $skipped++;
                continue;
            }

            if ($this->option('sync')) {
                (new IndexSparepartVector($image->id, $image->path))->handle($client);
                $this->info("  - image #{$image->id}: di-index pada kedua model (sync).");
            } else {
                $image->sparepart->update(['is_indexed' => false]);
                IndexSparepartVector::dispatch($image->id, $image->path);
                $this->info("  - image #{$image->id}: masuk queue.");
            }

            $dispatched++;
        }

        $this->newLine();
        $this->info("Selesai. Gambar diproses: {$dispatched}, dilewati: {$skipped}.");

        if (!$this->option('sync')) {
            $this->comment('Jalankan `php artisan queue:work` agar job di atas dieksekusi.');
        }

        return self::SUCCESS;
    }
}