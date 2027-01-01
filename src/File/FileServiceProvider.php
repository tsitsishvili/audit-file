<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Illuminate\Support\ServiceProvider;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * The file driver: config, the file stores, health check and installer.
 */
class FileServiceProvider extends ServiceProvider
{
    /** Each subsystem's directory under `audit_file.path`. */
    private const DIRECTORIES = [
        AuditStores::HTTP     => 'http',
        AuditStores::ACTIVITY => 'activity',
        AuditStores::METRICS  => 'metrics',
        AuditStores::PROFILES => 'profiles',
    ];

    /** The modes of what the driver creates, unless `audit_file.permissions` gives others. */
    private const MODES = ['directory' => 0700, 'file' => 0600];

    /**
     * A subsystem's files.
     *
     * @param  AuditStores::HTTP|AuditStores::ACTIVITY|AuditStores::METRICS|AuditStores::PROFILES  $subsystem
     */
    public static function files(string $subsystem): DayFiles
    {
        return new DayFiles(self::directory($subsystem), self::mode('directory'), self::mode('file'));
    }

    /**
     * The mode of a directory or a file the driver creates.
     *
     * @param  'directory'|'file'  $kind
     */
    public static function mode(string $kind): int
    {
        $mode = config("audit_file.permissions.{$kind}");

        return is_int($mode) ? $mode & 0777 : self::MODES[$kind];
    }

    /**
     * Where a subsystem's files go.
     *
     * @param  AuditStores::HTTP|AuditStores::ACTIVITY|AuditStores::METRICS|AuditStores::PROFILES  $subsystem
     */
    public static function directory(string $subsystem): string
    {
        return rtrim((string) config('audit_file.path'), '/\\').'/'.self::DIRECTORIES[$subsystem];
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/audit_file.php', 'audit_file');

        // callAfterResolving adds the driver whether the registry is resolved already or later.
        $this->callAfterResolving(AuditStores::class, static function (AuditStores $stores): void {
            $stores->extend(AuditStores::HTTP, 'file', static fn (): FileHttpLogStore => new FileHttpLogStore(self::files(AuditStores::HTTP)));
            $stores->extend(AuditStores::ACTIVITY, 'file', static fn (): FileActivityLogStore => new FileActivityLogStore(self::files(AuditStores::ACTIVITY)));
            $stores->extend(AuditStores::METRICS, 'file', static fn (): FileMetricsStore => new FileMetricsStore(self::files(AuditStores::METRICS)));
            $stores->extend(AuditStores::PROFILES, 'file', static fn (): FileProfileStore => new FileProfileStore(self::files(AuditStores::PROFILES)));
        });

        $this->app->tag([FileHealthCheck::class], 'elastic-audit.health-checks');
        $this->app->tag([FileInstaller::class], 'elastic-audit.installers');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $config = [__DIR__.'/../../config/audit_file.php' => config_path('audit_file.php')];

            $this->publishes($config, 'audit-file-config');
            // The tag the installer publishes for this driver.
            $this->publishes($config, 'elastic-audit-file');
        }
    }
}
