<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use RuntimeException;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * The file part of elastic-audit:install: makes the directories of the chosen features, private to the user
 * running it unless `audit_file.permissions` says otherwise.
 */
final class FileInstaller implements StorageInstaller
{
    private const SUBSYSTEMS = [
        'http'     => AuditStores::HTTP,
        'activity' => AuditStores::ACTIVITY,
        'metrics'  => AuditStores::METRICS,
        'profiles' => AuditStores::PROFILES,
    ];

    public function setUp(InstallCommand $command, array $features): bool
    {
        foreach (array_intersect_key(self::SUBSYSTEMS, array_flip($features)) as $subsystem) {
            try {
                FileServiceProvider::files($subsystem)->makeDirectory();
            } catch (RuntimeException $e) {
                $command->error($e->getMessage().' Fix its permissions or set AUDIT_FILE_PATH, then run php artisan elastic-audit:install again.');

                return false;
            }
        }

        $command->runHealth();

        return true;
    }

    public function driver(): string
    {
        return 'file';
    }

    public function label(): string
    {
        return 'Log files';
    }

    /**
     * Nothing to ask: the files go in storage/logs/audit unless AUDIT_FILE_PATH names another directory.
     *
     * @return array<string, string>
     */
    public function environment(InstallCommand $command): array
    {
        return [];
    }
}
