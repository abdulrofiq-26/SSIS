<?php

namespace App\Console\Commands;

use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Console\Command;

class TestImageSearch extends Command
{
    protected $signature = 'debug:test-image-search';

    protected $description = 'Uji end-to-end jalur Laravel -> Python service -> MySQL (untuk verifikasi).';

    public function handle(ResnetServiceClient $client): int
    {
        $this->info('1) Health check Python service...');
        $healthy = $client->isHealthy();
        $this->line('   Healthy: ' . ($healthy ? 'YES' : 'NO'));

        if (!$healthy) {
            $this->error('Python service tidak hidup. Jalankan scripts\\start_resnet_service.bat');
            return self::FAILURE;
        }

        // Ambil gambar pertama yang tersedia sebagai query.
        $image = SparepartImage::whereHas('sparepart')->first();
        if (!$image) {
            $this->error('Tidak ada gambar untuk dijadikan query.');
            return self::FAILURE;
        }

        $imagePath = storage_path('app/public/' . $image->path);
        $this->info('2) Query image: ' . $imagePath);

        $result = $client->search($imagePath, 5);
        $this->line('   Search success: ' . ($result['success'] ? 'YES' : 'NO'));
        $this->line('   Raw image IDs: ' . implode(', ', $result['ids']));
        $this->line('   FAISS latency: ' . ($result['latency_ms'] ?? 'n/a') . ' ms');

        if (!$result['success'] || empty($result['ids'])) {
            $this->error('Pencarian gagal / kosong: ' . $result['message']);
            return self::FAILURE;
        }

        $ids = array_map('intval', $result['ids']);
        $images = SparepartImage::with(['sparepart.brand', 'sparepart.category'])
            ->whereIn('id', $ids)->get()->keyBy('id');

        $this->info('3) Gambar ditemukan dari MySQL: ' . $images->count());
        foreach ($ids as $rank => $imageId) {
            $matchedImage = $images->get($imageId);
            if ($matchedImage) {
                $this->line('   ' . ($rank + 1) . '. image #' . $matchedImage->id . ' — ' . ($matchedImage->sparepart->nama_barang ?? 'N/A'));
            }
        }

        $this->newLine();
        $this->info('END-TO-END BERHASIL: pipeline pencarian gambar bekerja.');

        return self::SUCCESS;
    }
}
