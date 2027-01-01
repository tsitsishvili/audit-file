<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Tsitsishvili\ElasticAudit\Contracts\HealthCheck;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\HealthReport;

/**
 * The file part of elastic-audit:health: whether the user running it can write each directory in use, and whether a
 * directory lets in more users than `audit_file.permissions.directory` allows.
 */
final class FileHealthCheck implements HealthCheck
{
    public function __construct(private readonly AuditStores $stores) {}

    public function run(HealthReport $report, bool $all): void
    {
        $performance = (bool) config('elastic_audit_metrics.enabled', false);
        $profiles    = $performance && (bool) config('elastic_audit_metrics.profiles.enabled', true);

        $subsystems = [
            [AuditStores::HTTP, 'HTTP logs', 'http-logs:prune', (bool) config('http_logs.enabled', false)],
            [AuditStores::ACTIVITY, 'Activity logs', 'activity-logs:prune', (bool) config('activity_logs.enabled', true)],
            [AuditStores::METRICS, 'Metrics', 'elastic-audit:metrics:prune', $performance],
            [AuditStores::PROFILES, 'Profiles', 'elastic-audit:profiles:prune', $profiles],
        ];

        foreach ($subsystems as [$subsystem, $label, $pruneCommand, $enabled]) {
            if ($this->stores->driver($subsystem) !== 'file' || (! $enabled && ! $all)) {
                continue;
            }

            $this->checkDirectory($report, $label, FileServiceProvider::directory($subsystem));

            $report->info("{$label} use the file driver: schedule {$pruneCommand} daily, because nothing else deletes expired records.");
        }
    }

    private function checkDirectory(HealthReport $report, string $label, string $directory): void
    {
        if (file_exists($directory)) {
            if (! is_dir($directory) || ! is_writable($directory)) {
                $report->error("{$label} directory [{$directory}] is not a writable directory.");

                return;
            }

            $mode    = (int) fileperms($directory) & 0777;
            $allowed = FileServiceProvider::mode('directory');

            // Windows reports the same mode for every directory.
            if (PHP_OS_FAMILY !== 'Windows' && ($mode & ~$allowed) !== 0) {
                $report->error(sprintf(
                    '%s directory [%s] has mode %04o, more open than audit_file.permissions.directory (%04o). Run chmod %o on it, or change the config.',
                    $label,
                    $directory,
                    $mode,
                    $allowed,
                    $allowed,
                ));

                return;
            }

            $report->success("{$label} directory [{$directory}] is writable.");

            return;
        }

        $parent = dirname($directory);

        while (! file_exists($parent) && dirname($parent) !== $parent) {
            $parent = dirname($parent);
        }

        is_dir($parent) && is_writable($parent)
            ? $report->success("{$label} directory [{$directory}] will be created by the first write.")
            : $report->error("{$label} directory [{$directory}] does not exist and cannot be created in [{$parent}].");
    }
}
