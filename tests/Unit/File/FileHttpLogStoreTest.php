<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\File\FileHttpLogStore;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Testing\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns\UsesAuditFiles;

/**
 * Runs the http log store contract on the file driver, and checks where the records go.
 */
class FileHttpLogStoreTest extends HttpLogStoreContractTest
{
    use UsesAuditFiles;

    public function test_the_file_driver_resolves_the_file_store(): void
    {
        $this->assertInstanceOf(FileHttpLogStore::class, $this->app->make(HttpLogStore::class));
    }

    public function test_records_go_to_the_file_of_their_utc_day(): void
    {
        $this->store()->writeMany([
            LogDataFactory::http(['timestamp' => '2026-12-16T23:59:59.999Z']),
            LogDataFactory::http(['timestamp' => '2026-12-17T00:00:00.000Z']),
            LogDataFactory::http(['timestamp' => '2026-12-17T02:00:00.000+04:00']),
        ]);

        $this->assertCount(2, file($this->directory.'/http/2026-12-16.jsonl'));
        $this->assertCount(1, file($this->directory.'/http/2026-12-17.jsonl'));
    }

    public function test_a_body_as_deep_as_the_core_decodes_is_stored_and_read(): void
    {
        // json_decode() at the core's depth of 512 reads 511 levels. The record adds two, which is one more than
        // json_encode() takes unless it is told otherwise.
        $body = ['ok' => true];

        for ($level = 1; $level < 511; $level++) {
            $body = ['next' => $body];
        }

        $payload = new RedactedHttpPayload(['accept' => ['application/json']], $body, null, null, false);
        $data    = LogDataFactory::http(['request' => $payload, 'response' => $payload]);

        $this->store()->writeMany([LogDataFactory::http(), $data]);

        $this->assertTrue(
            HttpLogRecord::fromData($data) + ['_id' => $data->eventId] === $this->store()->find($data->eventId),
            'The record with a deep body did not read back as written.',
        );
        $this->assertSame(2, $this->store()->search([])['total']);
    }

    protected function store(): HttpLogStore
    {
        return $this->app->make(HttpLogStore::class);
    }
}
