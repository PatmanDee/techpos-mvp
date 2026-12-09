<?php

namespace App\Console\Commands;

use App\Domain\Sync\SyncNotConfigured;
use App\Domain\Sync\SyncTokens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Writes infra/powersync/config/service.yaml from its template, with the
 * public half of the sync signing key and the audience (ADR 0012). Run it
 * again after changing POS_SYNC_PRIVATE_KEY, then restart PowerSync.
 *
 * The key is written in rather than fetched from /api/v1/sync/jwks because
 * the PowerSync container cannot reliably reach the Herd site on Windows.
 */
class WritePowerSyncConfig extends Command
{
    protected $signature = 'pos:powersync-config
        {--dir= : Folder holding service.template.yaml (default: infra/powersync at the repository root)}';

    protected $description = 'Write the PowerSync service config with the sync public key';

    public function handle(SyncTokens $tokens): int
    {
        $dir = $this->option('dir');
        $dir = is_string($dir) && $dir !== '' ? $dir : base_path('../../infra/powersync');
        $template = $dir.'/service.template.yaml';

        if (! File::exists($template)) {
            $this->error("No template at {$template}.");

            return self::FAILURE;
        }

        try {
            $keys = $tokens->jwks()['keys'];
        } catch (SyncNotConfigured $e) {
            $this->error($e->getMessage().' Set it in apps/platform/.env first (see infra/powersync/README.md).');

            return self::FAILURE;
        }

        // JSON is valid YAML, and keeps the key values exactly as served.
        $config = strtr(File::get($template), [
            '{{JWKS_KEYS}}' => json_encode($keys, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            '{{AUDIENCE}}' => json_encode([config()->string('pos.sync.audience')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);

        File::ensureDirectoryExists($dir.'/config');
        File::put($dir.'/config/service.yaml', $config);

        $this->info("Wrote {$dir}/config/service.yaml. Restart PowerSync to load it.");
        $this->line('If sync-config.yaml gained a table, run publication.sql as postgres first (infra/powersync/README.md).');

        return self::SUCCESS;
    }
}
