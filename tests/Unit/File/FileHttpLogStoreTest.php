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

    public function test_a_record_stored_without_a_source_is_read_but_never_matched_or_counted_by_one(): void
    {
        $this->store()->write(LogDataFactory::http());

        // A line as it was written before records had a source.
        $file   = $this->directory.'/http/2026-12-16.jsonl';
        $record = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('source', $record);
        unset($record['source']);
        file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");

        $this->assertSame(1, $this->store()->search([])['total']);

        foreach (['source' => 'orders:http', 'source_app' => 'orders', 'source_runtime' => 'http'] as $filter => $value) {
            $this->assertSame(0, $this->store()->search([$filter => $value])['total'], $filter);
        }

        $options = $this->store()->filterOptions();

        $this->assertSame([], $options['source_names']);
        $this->assertSame([], $options['source_apps']);
        $this->assertSame([], $options['source_runtimes']);

        $overview = $this->store()->overview([]);

        $this->assertSame(1, $overview->total);
        $this->assertSame([], $overview->sources);
    }

    protected function store(): HttpLogStore
    {
        return $this->app->make(HttpLogStore::class);
    }
}
