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
        // The activity logs, and the metrics and profiles that follow them to the files.
        $this->assertCount(6, $this->checks(all: true));
    }

    public function test_it_checks_the_performance_directories(): void
    {
        $this->usePerformanceMonitoring();

        $this->assertSame([
            ['ok', "Metrics directory [{$this->directory}/metrics] will be created by the first write."],
            ['info', 'Metrics use the file driver: schedule elastic-audit:metrics:prune daily, because nothing else deletes expired records.'],
            ['ok', "Profiles directory [{$this->directory}/profiles] will be created by the first write."],
            ['info', 'Profiles use the file driver: schedule elastic-audit:profiles:prune daily, because nothing else deletes expired records.'],
        ], $this->checks());
        $this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_the_performance_directories_are_checked_as_the_log_directories_are(): void
    {
        $this->usePerformanceMonitoring();
        mkdir($this->directory.'/metrics', 0700, true);
        chmod($this->directory.'/metrics', 0755);
        touch($this->directory.'/profiles');

        $checks = $this->checks();

        $this->assertContains(
            ['error', "Metrics directory [{$this->directory}/metrics] has mode 0755, more open than audit_file.permissions.directory (0700). Run chmod 700 on it, or change the config."],
            $checks,
        );
        $this->assertContains(['error', "Profiles directory [{$this->directory}/profiles] is not a writable directory."], $checks);
    }

    public function test_it_reports_nothing_about_performance_directories_on_the_elasticsearch_driver(): void
    {
        $this->usePerformanceMonitoring();
        config(['elastic_audit_metrics.driver' => 'elasticsearch']);

        $this->assertSame([], $this->checks());
        $this->assertSame([], $this->checks(all: true));
    }

    public function test_it_checks_the_profiles_directory_only_with_profiles_enabled_or_all(): void
    {
        $this->usePerformanceMonitoring();
        config(['elastic_audit_metrics.profiles.enabled' => false]);
        $profiles = ['ok', "Profiles directory [{$this->directory}/profiles] will be created by the first write."];

        $this->assertNotContains($profiles, $this->checks());
        $this->assertContains($profiles, $this->checks(all: true));
    }

    public function test_it_skips_the_performance_directories_while_performance_monitoring_is_disabled_unless_all(): void
    {
        $this->usePerformanceMonitoring();
        config(['elastic_audit_metrics.enabled' => false]);

        $this->assertSame([], $this->checks());
        $this->assertCount(4, $this->checks(all: true));
    }

    /** Performance monitoring on the files, with both logs elsewhere. */
    private function usePerformanceMonitoring(): void
    {
        config([
            'http_logs.driver'                       => 'database',
            'activity_logs.driver'                   => 'database',
            'elastic_audit_metrics.enabled'          => true,
            'elastic_audit_metrics.driver'           => 'file',
            'elastic_audit_metrics.profiles.enabled' => true,
        ]);
    }

    /** @return list<array{string, string}> */
    private function checks(bool $all = false): array
    {
        $report = new HealthReport;
        $this->app->make(FileHealthCheck::class)->run($report, $all);

        return array_map(array_values(...), $report->checks());
    }
}
