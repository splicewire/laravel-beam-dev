<?php

namespace Splicewire\Beam\Dev\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/** Run a host-declared local tenant provisioning command after the space DB has migrated. */
class SpaceTenantCommand extends Command
{
    protected $signature = 'beam-dev:space-tenant';

    protected $description = 'Run the host-declared tenant provisioning command for a local development space';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->components->error('Space tenant provisioning is limited to local and testing environments.');

            return self::FAILURE;
        }

        if ((bool) config('beam.dev.isolated_artisan', false)) {
            $this->components->error('Space tenant provisioning refuses to run inside isolated:artisan.');

            return self::FAILURE;
        }

        $command = config('beam.dev.space.tenant_provision_command');

        if ($command === null || $command === '') {
            $this->components->info('No space tenant provision command is declared; nothing to run.');

            return self::SUCCESS;
        }

        if (! is_string($command) || trim($command) !== $command || str_contains($command, ' ')) {
            $this->components->error('beam.dev.space.tenant_provision_command must be one Artisan command name.');

            return self::FAILURE;
        }

        if (! array_key_exists($command, Artisan::all())) {
            $this->components->error("The declared space tenant command [{$command}] is not registered.");

            return self::FAILURE;
        }

        $status = Artisan::call($command, [], $this->output);

        if ($status !== self::SUCCESS) {
            $this->components->error("The declared space tenant command [{$command}] exited {$status}.");

            return $status;
        }

        return self::SUCCESS;
    }
}
