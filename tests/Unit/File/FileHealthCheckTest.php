<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Tsitsishvili\ElasticAudit\File\FileHealthCheck;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns\UsesAuditFiles;

class FileHealthCheckTest extends TestCase
{
    use UsesAuditFiles;

    public function test_a_directory_not_made_yet_is_fine_when_it_can_be(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => true]);

        $this->assertSame([
            ['ok', "HTTP logs directory [{$this->directory}/http] will be created by the first write."],
            ['info', 'HTTP logs use the file driver: schedule http-logs:prune daily, because nothing else deletes expired records.'],
            ['ok', "Activity logs directory [{$this->directory}/activity] will be created by the first write."],
            ['info', 'Activity logs use the file driver: schedule activity-logs:prune daily, because nothing else deletes expired records.'],
        ], $this->checks());
        $this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_an_existing_directory_is_writable(): void
    {
        config(['activity_logs.enabled' => false]);
        mkdir($this->directory.'/http', 0700, true);

        $this->assertSame(['ok', "HTTP logs directory [{$this->directory}/http] is writable."], $this->checks()[0]);
    }

    public function test_a_directory_more_open_than_configured_is_an_error(): void
    {
        config(['activity_logs.enabled' => false]);
        mkdir($this->directory.'/http', 0700, true);
        chmod($this->directory.'/http', 0755);

        $this->assertSame(
            ['error', "HTTP logs directory [{$this->directory}/http] has mode 0755, more open than audit_file.permissions.directory (0700). Run chmod 700 on it, or change the config."],
            $this->checks()[0],
        );

        config(['audit_file.permissions.directory' => 0755]);

        $this->assertSame(['ok', "HTTP logs directory [{$this->directory}/http] is writable."], $this->checks()[0]);
    }

    public function test_a_path_that_is_a_file_is_an_error(): void
    {
        config(['activity_logs.enabled' => false]);
        mkdir($this->directory);
        touch($this->directory.'/http');

        $this->assertSame(['error', "HTTP logs directory [{$this->directory}/http] is not a writable directory."], $this->checks()[0]);
    }

    public function test_only_enabled_subsystems_on_this_driver_are_checked(): void
    {
        config(['http_logs.driver' => 'database', 'activity_logs.enabled' => false]);

        $this->assertSame([], $this->checks());
        $this->assertCount(2, $this->checks(all: true));
    }

    /** @return list<array{string, string}> */
    private function checks(bool $all = false): array
    {
        $report = new HealthReport;
        $this->app->make(FileHealthCheck::class)->run($report, $all);

        return array_map(array_values(...), $report->checks());
    }
}
