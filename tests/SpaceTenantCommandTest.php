<?php

namespace Splicewire\Beam\Dev\Tests;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

class SpaceTenantCommandTest extends TestCase
{
    public function test_unset_host_hook_is_a_no_op(): void
    {
        $calls = 0;
        Artisan::command('beam-dev-fixture:space-tenant', function () use (&$calls): int {
            $calls++;

            return 0;
        });

        $this->assertSame(0, Artisan::call('beam-dev:space-tenant'));
        $this->assertSame(0, $calls);
        $this->assertStringContainsString('nothing to run', Artisan::output());
    }

    public function test_it_invokes_the_declared_host_command(): void
    {
        $calls = 0;
        Artisan::command('beam-dev-fixture:space-tenant', function () use (&$calls): int {
            $calls++;

            return 0;
        });
        config(['beam.dev.space.tenant_provision_command' => 'beam-dev-fixture:space-tenant']);

        $this->assertSame(0, Artisan::call('beam-dev:space-tenant'));
        $this->assertSame(1, $calls);
    }

    public function test_a_declared_command_failure_fails_the_hook_and_preserves_the_child_error(): void
    {
        Artisan::command('beam-dev-fixture:space-tenant', function (): int {
            $this->error('Provisioning step tenants:migrate failed: pending migrations remain.');

            return 23;
        });
        config(['beam.dev.space.tenant_provision_command' => 'beam-dev-fixture:space-tenant']);

        $output = new BufferedOutput;
        $this->assertSame(23, Artisan::call('beam-dev:space-tenant', [], $output));
        $contents = $output->fetch();
        $this->assertStringContainsString('Provisioning step tenants:migrate failed: pending migrations remain.', $contents);
        $this->assertStringContainsString('exited 23', $contents);
    }

    public function test_it_refuses_production_and_isolated_artisan(): void
    {
        Artisan::command('beam-dev-fixture:space-tenant', fn (): int => 0);
        config(['beam.dev.space.tenant_provision_command' => 'beam-dev-fixture:space-tenant']);

        $this->app['env'] = 'production';
        $this->assertSame(1, Artisan::call('beam-dev:space-tenant'));
        $this->assertStringContainsString('local and testing', Artisan::output());

        $this->app['env'] = 'testing';
        config(['beam.dev.isolated_artisan' => true]);
        $this->assertSame(1, Artisan::call('beam-dev:space-tenant'));
        $this->assertStringContainsString('isolated:artisan', Artisan::output());
    }
}
