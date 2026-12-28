<?php

namespace App\Console\Commands;

use App\Services\ProcurementArchiveBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SyncArchivePages extends Command
{
    protected $signature = 'procurement:sync-archive-pages {--all} {--source=}';

    protected $description = 'Kirim hasil pembacaan halaman ke indeks privat Arsip Surat';

    public function handle(ProcurementArchiveBridge $bridge): int
    {
        if (! config('procurement_search.enabled') || ! config('procurement_search.archive_root')) {
            return self::SUCCESS;
        }

        $lock = Cache::lock('procurement-search:sync-archive-pages', 900);
        if (! $lock->get()) {
            return $this->option('source') === null ? self::SUCCESS : self::FAILURE;
        }

        try {
            $key = 'procurement-search:archive-pages-since';
            $id = $this->option('source');
            $until = now()->subSeconds(10);
            $sources = DB::table('procurement_search_sources')
                ->whereIn('kind', ['archive_document', 'archive_attachment'])
                ->where('active', true)->whereNotNull('checksum')
                ->when($id !== null, fn ($q) => $q->where('id', (int) $id), fn ($q) => $q->where('updated_at', '<=', $until))
                ->select('id', 'kind', 'source_key', 'checksum', 'pages', 'state', 'coverage_state', 'updated_at');
            if ($id === null && ! $this->option('all') && ($since = Cache::get($key))) {
                $sources->where('updated_at', '>=', $since);
            }

            $saved = 0;
            $sources->chunkById(12, function ($batch) use ($bridge, &$saved) {
                // Read checksums and pages from one DB snapshot. Release it before the CLI hop.
                [$batch, $passages] = DB::transaction(function () use ($batch) {
                    $current = DB::table('procurement_search_sources')->whereIn('id', $batch->pluck('id'))
                        ->where('active', true)->whereNotNull('checksum')->get([
                            'id', 'kind', 'source_key', 'checksum', 'pages', 'state', 'coverage_state',
                        ]);
                    $passages = DB::table('procurement_search_passages')
                        ->whereIn('source_id', $current->pluck('id'))->orderBy('page')
                        ->get(['source_id', 'page', 'content'])->groupBy('source_id');

                    return [$current, $passages];
                });
                $rows = [];
                foreach ($batch as $source) {
                    $pages = $passages->get($source->id);
                    if (! $pages) {
                        continue;
                    }
                    $rows[] = [
                        'kind' => $source->kind, 'key' => $source->source_key, 'checksum' => $source->checksum,
                        'pages' => $pages->pluck('content', 'page')->all(),
                        'total' => $source->pages === null ? null : (int) $source->pages,
                        'review' => $source->state !== 'ready' || $source->coverage_state !== 'processed',
                    ];
                }
                if ($rows) {
                    $result = $bridge->call(['action' => 'index_pages', 'kind' => $rows[0]['kind'], 'rows' => $rows]);
                    $saved += $result['saved'];
                }
            });
            // Only scheduled sweeps may advance the shared retry watermark.
            if ($id === null) {
                Cache::forever($key, $until->copy()->subMinute()->toDateTimeString());
            }
            $this->info("Indeks arsip diperbarui untuk {$saved} berkas.");

            return $id !== null && $saved === 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}