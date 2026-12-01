<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Support\Facades\Log;

class IndexSparepartImages extends Command
{
    protected $signature = 'image:index-parts';
    protected $description = 'Indexes sparepart image records into both FAISS feature indexes.';

    public function handle(ResnetServiceClient $client): int
    {
        $this->info("Starting image feature indexing...");

        // REK 2 & 3: Pakai Python service persisten (bukan `python script.py` sinkron).
        if (!$client->isHealthy()) {
            $this->error('Python FAISS service tidak terdeteksi di ' . config('services.resnet.url'));
            $this->line('Jalankan dulu: scripts\\start_resnet_service.bat');
            return Command::FAILURE;
        }

        $images = SparepartImage::with('sparepart')
            ->whereHas('sparepart', fn ($query) => $query->where('is_indexed', false))
            ->get();

        $total = $images->count();
        if ($total === 0) {
            $this->info("All sparepart images are already indexed.");
            return Command::SUCCESS;
        }

        $indexed = 0;

        $this->withProgressBar($images, function ($image) use ($client, &$indexed) {
            $imagePath = storage_path('app/public/' . $image->path);
            if (!is_file($imagePath)) {
                $this->warn("Image ID {$image->id} skipped (file not found).");
                return;
            }

            $result = $client->indexImage($imagePath, $image->id);
            if ($result['success']) {
                $image->sparepart?->update(['is_indexed' => true]);
                $indexed++;
            } else {
                Log::error("Indexing failed for image ID {$image->id}. Error: " . $result['message']);
                $this->error("Failed to index image ID {$image->id}: " . $result['message']);
            }
        });

        $this->newLine();
        $this->info("Indexing finished. Indexed {$indexed} of {$total} images into both model indexes.");
        
        return Command::SUCCESS;
    }
}