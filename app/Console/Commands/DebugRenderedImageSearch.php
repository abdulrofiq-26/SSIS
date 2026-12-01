<?php

namespace App\Console\Commands;

use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Console\Command;

class DebugRenderedImageSearch extends Command
{
    protected $signature = 'debug:render-image-search';

    protected $description = 'Mensimulasikan hasil pencarian gambar (tanpa HTTP) untuk memeriksa urutan & skor.';

    public function handle(ResnetServiceClient $client): int
    {
        $queryImage = SparepartImage::whereHas('sparepart')->first();
        if (!$queryImage) {
            $this->error('Tidak ada gambar yang dapat digunakan sebagai query.');
            return self::FAILURE;
        }
        $img = storage_path('app/public/' . $queryImage->path);

        $result = $client->searchImage($img, 'resnet', 8);
        if (!$result['success']) {
            $this->error($result['message'] ?? 'Pencarian gagal.');
            return self::FAILURE;
        }
        $rankedResults = $result['results'] ?? [];
        $ids = array_map(fn ($item) => (int) $item['image_id'], $rankedResults);
        $images = empty($ids) ? collect() : SparepartImage::with(['sparepart.brand', 'sparepart.category'])
            ->whereIn('id', $ids)->get()->keyBy('id');

        $this->info('Urutan hasil FAISS (distance squared L2, lebih kecil lebih dekat):');
        $this->line('Latency: ' . ($result['latency_ms'] ?? 'n/a') . ' ms');
        foreach ($rankedResults as $rank => $item) {
            $matchedImage = $images->get((int) $item['image_id']);
            if (!$matchedImage) {
                continue;
            }
            $label = $rank === 0 ? ' <== TERDEKAT' : '';
            $this->line(sprintf(
                '  %d. image #%d / sparepart: %-30s distance=%s%s',
                $rank + 1,
                $matchedImage->id,
                $matchedImage->sparepart->nama_barang ?? 'N/A',
                number_format((float) $item['distance'], 4),
                $label
            ));
        }

        return self::SUCCESS;
    }
}
