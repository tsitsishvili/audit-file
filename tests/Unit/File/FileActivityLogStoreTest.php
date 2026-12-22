<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\File\FileActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ActivityLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns\UsesAuditFiles;

/**
 * Runs the activity log store contract on the file driver, and checks where the records go.
 */
class FileActivityLogStoreTest extends ActivityLogStoreContractTest
{
    use UsesAuditFiles;

    public function test_the_file_driver_resolves_the_file_store(): void
    {
        $this->assertInstanceOf(FileActivityLogStore::class, $this->app->make(ActivityLogStore::class));
    }

    public function test_records_go_to_the_file_of_their_utc_day(): void
    {
        $this->store()->writeMany([
            LogDataFactory::activity(['timestamp' => '2026-12-16T23:59:59.999Z']),
            LogDataFactory::activity(['timestamp' => '2026-12-17T00:00:00.000Z']),
            LogDataFactory::activity(['timestamp' => '2026-12-17T02:00:00.000+04:00']),
        ]);

        $this->assertCount(2, file($this->directory.'/activity/2026-12-16.jsonl'));
        $this->assertCount(1, file($this->directory.'/activity/2026-12-17.jsonl'));
    }

    public function test_filter_options_come_from_the_latest_week_of_files(): void
    {
        $rows = [LogDataFactory::activity(['action' => 'old.action', 'timestamp' => '2026-12-01T10:00:00.000Z'])];

        for ($day = 10; $day <= 16; $day++) {
            $rows[] = LogDataFactory::activity(['action' => "day.{$day}", 'timestamp' => "2026-12-{$day}T10:00:00.000Z"]);
        }

        $this->store()->writeMany($rows);

        $actions = $this->store()->filterOptions()['actions'];

        $this->assertCount(7, $actions);
        $this->assertNotContains('old.action', $actions);
        // Still found by a search that names it.
        $this->assertSame(1, $this->store()->search(['action' => 'old.action'])['total']);
    }

    public function test_directories_and_files_get_the_configured_modes(): void
    {
        $this->store()->write(LogDataFactory::activity());

        $this->assertSame([0700, 0600], $this->modes($this->directory));

        config(['audit_file.path' => $this->directory.'/shared', 'audit_file.permissions' => ['directory' => 0750, 'file' => 0640]]);

        $this->store()->write(LogDataFactory::activity());

        $this->assertSame([0750, 0640], $this->modes($this->directory.'/shared'));
    }

    protected function store(): ActivityLogStore
    {
        return $this->app->make(ActivityLogStore::class);
    }

    /** @return list<int> the modes of the activity directory under a path and of its day file */
    private function modes(string $path): array
    {
        clearstatcache();

        return [fileperms($path.'/activity') & 0777, fileperms($path.'/activity/2026-12-16.jsonl') & 0777];
    }
}
