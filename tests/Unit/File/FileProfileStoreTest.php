<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\File\FileProfileStore;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ProfileStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns\UsesAuditFiles;

/**
 * Runs the profile store contract on the file driver, and checks what the line of a profile holds.
 */
class FileProfileStoreTest extends ProfileStoreContractTest
{
    use UsesAuditFiles;

    public function test_the_file_driver_resolves_the_file_store(): void
    {
        $this->assertInstanceOf(FileProfileStore::class, $this->app->make(ProfileStore::class));
    }

    public function test_a_profile_of_2_mb_reads_back_whole(): void
    {
        $data = LogDataFactory::profile(['payload' => ['profiles' => [['samples' => str_repeat('a', 2 * 1024 * 1024)]]]]);

        $this->store()->write($data);

        $this->assertEquals(ProfileRecord::fromData($data) + ['_id' => $data->profileId], $this->store()->find($data->profileId));
    }

    public function test_the_line_is_keyed_by_the_profile_id_and_the_record_read_back_is_not(): void
    {
        $data = LogDataFactory::profile();

        $this->store()->write($data);

        $this->assertStringStartsWith(
            '{"@timestamp":"'.$data->timestamp.'","event_id":"'.$data->profileId.'"',
            (string) file_get_contents($this->directory.'/profiles/2026-12-16.jsonl'),
        );

        $found = $this->store()->find($data->profileId);

        $this->assertIsArray($found);
        $this->assertArrayNotHasKey('event_id', $found);
        $this->assertSame($data->profileId, $found['_id']);
        $this->assertEquals(ProfileRecord::fromData($data) + ['_id' => $data->profileId], $found);
    }

    protected function store(): ProfileStore
    {
        return $this->app->make(ProfileStore::class);
    }
}
