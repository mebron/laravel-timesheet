<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests;

use Mebron\Timesheet\Tests\Fixtures\TestPanelProvider;

abstract class FilamentTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), TestPanelProvider::class];
    }

    public function ignorePackageDiscoveriesFrom(): array
    {
        return [];
    }
}
