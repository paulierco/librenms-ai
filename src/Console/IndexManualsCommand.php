<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\ManualLibraryStore;
use Throwable;

final class IndexManualsCommand extends Command
{
    protected $signature = 'ai:index-manuals
        {path : Path to a single PDF/TXT/MD manual or a folder of manuals (e.g. /tmp/manuals)}
        {--vendor= : Optional vendor/OS tag override (e.g. aos6, aos8, hpe, huawei, cisco, fortios)}
        {--force : Re-index manuals that are already indexed}';

    protected $description = 'Index vendor PDF manuals and release notes into the LibreNMS AI SQLite FTS5 library';

    public function handle(): int
    {
        $path = trim((string) $this->argument('path'));
        $vendorOpt = $this->option('vendor');
        $vendor = is_string($vendorOpt) && trim($vendorOpt) !== '' ? trim($vendorOpt) : null;
        $force = (bool) $this->option('force');

        $store = new ManualLibraryStore();

        try {
            if (is_file($path)) {
                $this->info("Indexing file: {$path}");
                $res = $store->indexFile($path, null, $vendor, 'auto');
                $this->info(sprintf(
                    'Indexed %s [%s / %s] — %d pages, %d chunks.',
                    $res['filename'],
                    $res['vendor'],
                    $res['doc_type'],
                    $res['page_count'],
                    $res['chunk_count']
                ));

                return 0;
            }

            if (is_dir($path)) {
                $this->info("Scanning folder: {$path}");
                $result = $store->indexFolder($path, $vendor, $force);

                foreach ($result['indexed'] as $item) {
                    $this->line(sprintf(
                        '  + %s [%s / %s] (%d pages, %d chunks)',
                        $item['filename'],
                        $item['vendor'],
                        $item['doc_type'],
                        $item['page_count'],
                        $item['chunk_count']
                    ));
                }
                foreach ($result['skipped'] as $s) {
                    $this->line("  = {$s} (already indexed; use --force to re-index)");
                }
                foreach ($result['errors'] as $err) {
                    $this->error("  ! {$err}");
                }

                $this->info(sprintf(
                    'Done: %d indexed, %d skipped, %d errors.',
                    count($result['indexed']),
                    count($result['skipped']),
                    count($result['errors'])
                ));

                return count($result['errors']) > 0 && count($result['indexed']) === 0 ? 1 : 0;
            }

            $this->error("Path not found: {$path}");

            return 1;
        } catch (Throwable $e) {
            $this->error('Indexing failed: '.$e->getMessage());

            return 1;
        }
    }
}
