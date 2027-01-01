<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File\Support;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\RecordLog;

/**
 * Which records matching() and distinct() read, with and without texts to pick lines by. The rest is tested through the
 * stores.
 */
class RecordLogTest extends TestCase
{
    private string $directory;

    private RecordLog $log;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/audit-file-'.bin2hex(random_bytes(6));
        $this->log       = new RecordLog(new DayFiles($this->directory), ['@timestamp'], ['type' => 'type']);

        $this->log->write([
            $this->record('a', ['kind' => 'cat', 'type' => 'x', 'name' => 'one']),
            $this->record('b', ['kind' => 'dog', 'type' => 'x', 'name' => 'two']),
            $this->record('c', ['kind' => 'cat', 'type' => 'y', 'name' => 'three']),
            // Holds the text of another kind, one level down.
            $this->record('d', ['kind' => 'dog', 'type' => 'y', 'name' => 'four', 'inner' => ['kind' => 'cat']]),
        ]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_without_texts_every_record_is_read(): void
    {
        $cat = static fn (array $record): bool => $record['kind'] === 'cat';

        $this->assertSame(['a', 'b', 'c', 'd'], $this->matching([]));
        $this->assertSame(['a', 'b'], $this->matching(['type' => 'x']));
        $this->assertSame(['a', 'c'], $this->matching([], $cat));
        $this->assertSame(['a'], $this->matching(['type' => 'x'], $cat));

        $this->assertSame(['names' => ['four', 'one', 'three', 'two']], $this->log->distinct(['names' => ['name', 10]]));
        $this->assertSame(['names' => ['one', 'three']], $this->log->distinct(['names' => ['name', 10]], $cat));
    }

    public function test_only_lines_with_all_the_texts_are_read(): void
    {
        $this->assertSame(['a', 'c', 'd'], $this->matching([], null, ['"kind":"cat"']));
        $this->assertSame(['d'], $this->matching([], null, ['"kind":"cat"', '"kind":"dog"']));
        $this->assertSame(['names' => ['four', 'one', 'three']], $this->log->distinct(['names' => ['name', 10]], null, ['"kind":"cat"']));
    }

    public function test_texts_narrow_the_filters_and_the_closure_still_decides(): void
    {
        $cat = static fn (array $record): bool => $record['kind'] === 'cat';

        $this->assertSame(['c', 'd'], $this->matching(['type' => 'y'], null, ['"kind":"cat"']));
        $this->assertSame(['c'], $this->matching(['type' => 'y'], $cat, ['"kind":"cat"']));
        $this->assertSame(['names' => ['one', 'three']], $this->log->distinct(['names' => ['name', 10]], $cat, ['"kind":"cat"']));
    }

    /**
     * @return list<string> the event ids
     */
    private function matching(mixed ...$arguments): array
    {
        return array_map(
            static fn (FileRecord $entry): string => $entry->record['event_id'],
            iterator_to_array($this->log->matching(...$arguments), false),
        );
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function record(string $id, array $fields): array
    {
        return ['@timestamp' => '2026-12-16T10:00:00.000Z', 'event_id' => $id, ...$fields];
    }
}
