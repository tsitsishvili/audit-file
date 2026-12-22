<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns;

use Illuminate\Filesystem\Filesystem;
use Tsitsishvili\ElasticAudit\File\FileServiceProvider;

/**
 * Points the file driver at a temporary directory that each test starts without and leaves behind nothing of.
 */
trait UsesAuditFiles
{
    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    protected static function driverProviders(): array
    {
        return [FileServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/audit-file-'.bin2hex(random_bytes(6));

        $app['config']->set('audit_file.path', $this->directory);
        $app['config']->set('http_logs.driver', 'file');
        $app['config']->set('activity_logs.driver', 'file');
    }
}
