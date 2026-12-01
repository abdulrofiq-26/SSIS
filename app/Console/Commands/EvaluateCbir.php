<?php
namespace App\Console\Commands;

use App\Models\SparepartImage;
use App\Services\ResnetServiceClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class EvaluateCbir extends Command
{
    protected $signature = 'cbir:evaluate {--model=resnet : Model FAISS (resnet atau mobilenet)} {--top_k=5 : Jumlah hasil teratas per query}';

    protected $description = 'Evaluasi batch pencarian gambar CBIR dan simpan metrik confusion matrix.';

    public function handle(ResnetServiceClient $client): int
    {
        $model = strtolower((string) $this->option('model'));
        $topK = filter_var($this->option('top_k'), FILTER_VALIDATE_INT);

        if (!in_array($model, ['resnet', 'mobilenet'], true)) {
            $this->error('Opsi --model harus bernilai resnet atau mobilenet.');
            return self::INVALID;
        }

        if ($topK === false || $topK < 1) {
            $this->error('Opsi --top_k harus berupa bilangan bulat positif.');
            return self::INVALID;
        }

        if (!$client->isHealthy()) {
            $this->error('Layanan Python FAISS belum siap. Pastikan service aktif dan kedua model telah dimuat.');
            return self::FAILURE;
        }

        $datasetFiles = Storage::disk('local')->allFiles('test_dataset');
        $queries = [];
        $supportedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'tif', 'tiff'];

        foreach ($datasetFiles as $relativePath) {
            $normalizedPath = str_replace('\\', '/', $relativePath);
            $segments = explode('/', $normalizedPath);
            $groundTruth = $segments[1] ?? null;
            $extension = strtolower(pathinfo($normalizedPath, PATHINFO_EXTENSION));

            if (!in_array($extension, $supportedExtensions, true)) {
                continue;
            }

            if ($groundTruth === null || !ctype_digit($groundTruth)) {
                $this->warn("Dilewati (nama folder ground truth bukan ID numerik): {$relativePath}");
                continue;
            }

            $absolutePath = storage_path('app/' . $relativePath);
            if (!is_file($absolutePath) || !is_readable($absolutePath)) {
                $this->warn("Dilewati (file tidak dapat dibaca): {$relativePath}");
                continue;
            }

            $queries[] = [
                'path' => $relativePath,
                'absolute_path' => $absolutePath,
                'ground_truth_sparepart_id' => (int) $groundTruth,
            ];
        }

        if (empty($queries)) {
            $this->error('Tidak ada gambar evaluasi. Letakkan gambar di storage/app/test_dataset/{sparepart_id}/.');
            return self::FAILURE;
        }

        $totalImagesInDatabase = SparepartImage::count();
        if ($totalImagesInDatabase === 0) {
            $this->error('Tabel sparepart_images kosong. Evaluasi dihentikan agar metrik tidak dihitung dari indeks FAISS yang tidak punya pasangan record database.');
            $this->line('Unggah gambar referensi untuk sparepart terlebih dahulu, lalu jalankan re-index sebelum evaluasi.');
            return self::FAILURE;
        }

        $groundTruthIds = array_values(array_unique(array_column($queries, 'ground_truth_sparepart_id')));
        $relevantCounts = SparepartImage::query()
            ->select('sparepart_id')
            ->selectRaw('COUNT(*) as aggregate')
            ->whereIn('sparepart_id', $groundTruthIds)
            ->groupBy('sparepart_id')
            ->pluck('aggregate', 'sparepart_id');

        $queryResults = [];
        $candidateImageIds = [];
        $successfulQueries = 0;
        $latencies = [];
        $progress = $this->output->createProgressBar(count($queries));
        $progress->start();

        foreach ($queries as $query) {
            $result = $client->searchImage($query['absolute_path'], $model, $topK);
            $entry = [
                'query_image' => $query['path'],
                'ground_truth_sparepart_id' => $query['ground_truth_sparepart_id'],
                'success' => (bool) ($result['success'] ?? false),
                'latency_ms' => isset($result['latency_ms']) && is_numeric($result['latency_ms'])
                    ? (float) $result['latency_ms']
                    : null,
                'returned_image_ids' => [],
                'tp' => 0,
                'tn' => 0,
                'fp' => 0,
                'fn' => 0,
                'accuracy_percent' => null,
                'precision_percent' => null,
                'error' => null,
            ];

            if (!$entry['success']) {
                $entry['error'] = $result['message'] ?? 'Pencarian FAISS gagal tanpa pesan error.';
                $queryResults[] = $entry;
                $progress->advance();
                continue;
            }

            $successfulQueries++;
            if ($entry['latency_ms'] !== null) {
                $latencies[] = $entry['latency_ms'];
            }

            $returnedItems = array_slice(is_array($result['results'] ?? null) ? $result['results'] : [], 0, $topK);
            foreach ($returnedItems as $item) {
                if (!isset($item['image_id']) || !is_numeric($item['image_id'])) {
                    continue;
                }

                $imageId = (int) $item['image_id'];
                $entry['returned_image_ids'][] = $imageId;
                $candidateImageIds[] = $imageId;
            }

            $queryResults[] = $entry;
            $progress->advance();
        }

        $progress->finish();
        $this->newLine(2);

        $sparepartIdsByImageId = empty($candidateImageIds)
            ? collect()
            : SparepartImage::query()
                ->whereIn('id', array_values(array_unique($candidateImageIds)))
                ->pluck('sparepart_id', 'id');

        $totals = ['tp' => 0, 'tn' => 0, 'fp' => 0, 'fn' => 0];
        foreach ($queryResults as &$entry) {
            if (!$entry['success']) {
                continue;
            }

            $groundTruthId = $entry['ground_truth_sparepart_id'];
            $relevantInDatabase = (int) ($relevantCounts->get($groundTruthId) ?? 0);

            foreach ($entry['returned_image_ids'] as $imageId) {
                if ((int) $sparepartIdsByImageId->get($imageId, 0) === $groundTruthId) {
                    $entry['tp']++;
                } else {
                    // ID yang dikembalikan tetapi tidak ditemukan di DB juga bukan hasil relevan.
                    $entry['fp']++;
                }
            }

            $entry['fn'] = max(0, $relevantInDatabase - $entry['tp']);
            $entry['tn'] = max(0, $totalImagesInDatabase - ($relevantInDatabase + $entry['fp']));
            $entry['accuracy_percent'] = $this->percentage(
                $entry['tp'] + $entry['tn'],
                $entry['tp'] + $entry['tn'] + $entry['fp'] + $entry['fn']
            );
            $entry['precision_percent'] = $this->percentage($entry['tp'], $entry['tp'] + $entry['fp']);

            foreach ($totals as $metric => $_value) {
                $totals[$metric] += $entry[$metric];
            }
        }
        unset($entry);

        $accuracy = $this->percentage(
            $totals['tp'] + $totals['tn'],
            $totals['tp'] + $totals['tn'] + $totals['fp'] + $totals['fn']
        );
        $precision = $this->percentage($totals['tp'], $totals['tp'] + $totals['fp']);
        $averageLatency = count($latencies) > 0 ? array_sum($latencies) / count($latencies) : null;

        $summary = [
            'model_used' => $model,
            'top_k' => $topK,
            'total_queries' => count($queries),
            'evaluated_queries' => $successfulQueries,
            'failed_queries' => count($queries) - $successfulQueries,
            'average_latency_ms' => $averageLatency,
            'total_images_in_database' => $totalImagesInDatabase,
            'total_tp' => $totals['tp'],
            'total_tn' => $totals['tn'],
            'total_fp' => $totals['fp'],
            'total_fn' => $totals['fn'],
            'accuracy_percent' => $accuracy,
            'precision_percent' => $precision,
        ];

        $this->table(
            ['Model Used', 'Total Queries', 'Avg Latency (ms)', 'Total TP', 'TN', 'FP', 'FN', 'Accuracy (%)', 'Precision (%)'],
            [[
                $model,
                count($queries),
                $averageLatency === null ? 'N/A' : number_format($averageLatency, 4),
                $totals['tp'],
                $totals['tn'],
                $totals['fp'],
                $totals['fn'],
                number_format($accuracy, 4),
                number_format($precision, 4),
            ]]
        );

        $timestamp = now()->format('Ymd_His_u');
        $directory = 'evaluation_results';
        $jsonPath = "{$directory}/cbir_evaluation_{$timestamp}.json";
        $csvPath = "{$directory}/cbir_evaluation_{$timestamp}.csv";
        Storage::disk('local')->makeDirectory($directory);

        Storage::disk('local')->put($jsonPath, json_encode([
            'summary' => $summary,
            'queries' => $queryResults,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $csvStream = fopen('php://temp', 'r+');
        fputcsv($csvStream, [
            'record_type', 'model_used', 'top_k', 'total_queries', 'evaluated_queries', 'failed_queries',
            'total_images_in_database', 'total_tp', 'total_tn', 'total_fp', 'total_fn',
            'accuracy_percent', 'precision_percent', 'average_latency_ms', 'query_image',
            'ground_truth_sparepart_id', 'query_latency_ms', 'query_tp', 'query_tn', 'query_fp', 'query_fn',
            'returned_image_ids', 'success', 'error',
        ]);
        fputcsv($csvStream, [
            'summary', $model, $topK, count($queries), $successfulQueries, count($queries) - $successfulQueries,
            $totalImagesInDatabase, $totals['tp'], $totals['tn'], $totals['fp'], $totals['fn'],
            $accuracy, $precision, $averageLatency,
        ]);
        foreach ($queryResults as $entry) {
            fputcsv($csvStream, [
                'query', $model, $topK, '', $entry['success'] ? 1 : 0, $entry['success'] ? 0 : 1,
                $totalImagesInDatabase, $entry['tp'], $entry['tn'], $entry['fp'], $entry['fn'],
                $entry['accuracy_percent'], $entry['precision_percent'], '',
                $entry['query_image'], $entry['ground_truth_sparepart_id'], $entry['latency_ms'],
                $entry['tp'], $entry['tn'], $entry['fp'], $entry['fn'],
                implode('|', $entry['returned_image_ids']), $entry['success'] ? 'true' : 'false', (string) $entry['error'],
            ]);
        }
        rewind($csvStream);
        Storage::disk('local')->put($csvPath, stream_get_contents($csvStream));
        fclose($csvStream);

        $this->info("Hasil JSON: storage/app/{$jsonPath}");
        $this->info("Hasil CSV:  storage/app/{$csvPath}");
        if ($successfulQueries < count($queries)) {
            $this->warn('Sebagian pencarian gagal; ringkasan agregat hanya menghitung query yang berhasil. Lihat file hasil untuk detailnya.');
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator > 0 ? ($numerator / $denominator) * 100 : 0.0;
    }
}
