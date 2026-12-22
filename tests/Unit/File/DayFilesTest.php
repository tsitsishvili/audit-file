<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;

class DayFilesTest extends TestCase
{
    private string $directory;

    private DayFiles $files;

    protected function setUp(): void
    {
        // Brackets, because glob() would read them as a pattern.
        $this->directory = sys_get_temp_dir().'/audit-file-[day]-'.bin2hex(random_bytes(6));
        $this->files     = new DayFiles($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_nothing_is_read_or_created_before_the_first_write(): void
    {
        $this->assertSame([], $this->ids());
        $this->assertSame(0, $this->files->prune(CarbonImmutable::now()));

        $this->files->append([]);

        $this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_a_line_is_readable_json_whatever_the_record_holds(): void
    {
        $record = $this->record('a', ['body' => "line\nbreak \u{2028} ქართული /path \x00", 'amount' => 2.0]);

        $this->files->append([$record]);

        $lines = file($this->path('2026-12-16'));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('ქართული /path', $lines[0]);
        $this->assertSame($record, iterator_to_array($this->files->scan(), false)[0]->record);
    }

    public function test_records_are_kept_whole_as_deep_as_elasticsearch_takes_them(): void
    {
        // One number for every driver, so the same record is whole or reduced wherever it is stored.
        $this->assertSame(1000, DayFiles::MAX_DEPTH);
    }

    public function test_a_record_as_deep_as_json_can_hold_reads_back(): void
    {
        // The core decodes a body 511 levels deep, and a record holds it two levels down.
        $body    = $this->record('body', ['request' => ['body' => self::nested(511)]]);
        $deepest = $this->record('deepest', ['value' => self::nested(DayFiles::MAX_DEPTH - 1)]);

        $this->files->append([$body, $deepest]);

        $entries = iterator_to_array($this->files->scan(), false);

        $this->assertCount(2, $entries);
        $this->assertTrue($body === $entries[0]->record, 'The record with a deep body came back changed.');
        $this->assertTrue($deepest === $entries[1]->record, 'The deepest record came back changed.');
        $this->assertTrue($deepest === $this->files->read('2026-12-16', $entries[1]->offset, 'deepest'));
    }

    public function test_a_record_json_cannot_hold_is_kept_without_those_parts_and_the_batch_is_written(): void
    {
        $this->files->append([
            $this->record('a'),
            $this->record('deep', ['value' => self::nested(DayFiles::MAX_DEPTH), 'kept' => ['x' => 1.5]]),
            $this->record('numbers', ['amount' => NAN, 'rates' => [INF, -INF, 2.0]]),
            $this->record('b'),
        ]);

        $records = [];

        foreach ($this->files->scan() as $entry) {
            $records[$entry->record['event_id']] = $entry->record;
        }

        $this->assertSame(['a', 'deep', 'numbers', 'b'], array_keys($records));
        $this->assertSame($this->record('numbers', ['amount' => 'NAN', 'rates' => ['INF', '-INF', 2.0]]), $records['numbers']);
        $this->assertSame(['x' => 1.5], $records['deep']['kept']);

        $levels = 1;
        $value  = $records['deep']['value'];

        while (is_array($value)) {
            $levels++;
            $value = $value[0];
        }

        $this->assertSame(64, $levels);
        $this->assertSame('[removed by audit-file: nested more than 64 levels deep]', $value);
    }

    public function test_a_torn_last_line_loses_neither_the_next_record_nor_the_file(): void
    {
        $this->files->append([$this->record('a')]);
        file_put_contents($this->path('2026-12-16'), '{"@timestamp":"2026-12-16T10:00:00.000Z","event_id":"torn","bo', FILE_APPEND);

        $this->assertSame(['a'], $this->ids());

        $this->files->append([$this->record('b')]);

        $this->assertSame(['a', 'b'], $this->ids());
    }

    public function test_lines_that_are_not_records_are_skipped(): void
    {
        $this->files->append([$this->record('a')]);
        file_put_contents($this->path('2026-12-16'), "\n[]\n{}\nnot json}\n".'{"@timestamp":"nonsense","event_id":"x"}'."\n".'{"@timestamp":"2026-12-16T10:00:00.000Z","event_id":"y","b":}'."\n", FILE_APPEND);
        file_put_contents($this->directory.'/notes.jsonl', '{"@timestamp":"2026-12-16T10:00:00.000Z","event_id":"z"}'."\n");

        $this->assertSame(['a'], $this->ids());
    }

    public function test_an_event_id_inside_a_payload_is_not_the_records_id(): void
    {
        $this->files->append([
            $this->record('a'),
            $this->record('b', ['body' => '{"@timestamp":"x","event_id":"a"}', 'nested' => ['event_id' => 'a']]),
        ]);

        $this->assertSame(['a', 'b'], $this->ids());
    }

    public function test_scan_reads_only_the_days_asked_for(): void
    {
        foreach (['2026-12-15', '2026-12-16', '2026-12-17'] as $day) {
            $this->files->append([$this->record($day, ['@timestamp' => "{$day}T10:00:00.000Z"])]);
        }

        $this->assertSame(['2026-12-16'], $this->ids('2026-12-16', '2026-12-16'));
        $this->assertSame(['2026-12-16', '2026-12-17'], $this->ids('2026-12-16'));
        $this->assertSame(['2026-12-15', '2026-12-16'], $this->ids(null, '2026-12-16'));

        $latest = [];

        foreach ($this->files->scan(latestDays: 2) as $entry) {
            $latest[] = $entry->record['event_id'];
        }

        $this->assertSame(['2026-12-16', '2026-12-17'], $latest);
    }

    public function test_read_returns_null_when_the_file_was_rewritten_since_the_scan(): void
    {
        $this->files->append([$this->record('a', ['retention_days' => 1]), $this->record('b')]);
        $entries = iterator_to_array($this->files->scan(), false);

        $this->assertSame('b', $this->files->read($entries[1]->day, $entries[1]->offset, 'b')['event_id'] ?? null);

        $this->files->prune(CarbonImmutable::parse('2026-12-20T00:00:00Z'));

        $this->assertNull($this->files->read($entries[0]->day, $entries[0]->offset, 'a'));
        $this->assertNull($this->files->read($entries[1]->day, $entries[1]->offset, 'b'));
    }

    public function test_prune_counts_records_and_removes_a_file_left_empty(): void
    {
        $this->files->append([$this->record('a', ['retention_days' => 1]), $this->record('b', ['retention_days' => 1])]);
        // A second copy of one record is not a second record.
        $this->files->append([$this->record('a', ['retention_days' => 1])]);

        $this->assertSame(0, $this->files->prune(CarbonImmutable::parse('2026-12-17T10:00:00Z')));
        $this->assertSame(2, $this->files->prune(CarbonImmutable::parse('2026-12-17T10:00:00.001Z')));
        $this->assertFileDoesNotExist($this->path('2026-12-16'));
    }

    public function test_prune_keeps_the_latest_copy_and_the_files_permissions(): void
    {
        $this->files->append([$this->record('a', ['retention_days' => 1]), $this->record('b', ['v' => 1]), $this->record('b', ['v' => 2])]);
        chmod($this->path('2026-12-16'), 0640);

        $this->assertSame(1, $this->files->prune(CarbonImmutable::parse('2026-12-20T00:00:00Z')));

        clearstatcache();
        $this->assertSame(0640, fileperms($this->path('2026-12-16')) & 0777);
        $this->assertSame(2, iterator_to_array($this->files->scan(), false)[0]->record['v']);
        $this->assertSame(['.', '..', '.lock', '2026-12-16.jsonl'], scandir($this->directory));
    }

    public function test_what_it_creates_is_private_whatever_the_umask(): void
    {
        $umask = umask(0);

        try {
            $this->files->append([$this->record('a')]);
        } finally {
            umask($umask);
        }

        $this->assertSame([0700, 0600, 0600], $this->modes());
    }

    public function test_other_modes_can_be_asked_for(): void
    {
        $files = new DayFiles($this->directory, 0750, 0640);
        $umask = umask(0077);

        try {
            $files->append([$this->record('a')]);
        } finally {
            umask($umask);
        }

        $this->assertSame([0750, 0640, 0640], $this->modes());
    }

    public function test_a_file_with_records_keeps_the_mode_it_has(): void
    {
        $this->files->append([$this->record('a')]);
        chmod($this->path('2026-12-16'), 0644);

        $this->files->append([$this->record('b')]);

        $this->assertSame(0644, $this->modes()[1]);
    }

    public function test_files_this_user_cannot_read_are_an_error_not_an_empty_log(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every file.');
        }

        $this->files->append([$this->record('a')]);

        foreach ([[$this->path('2026-12-16'), 0000, 0600], [$this->directory, 0300, 0700]] as [$path, $unreadable, $mode]) {
            chmod($path, $unreadable);

            try {
                $this->ids();
                $this->fail('No exception.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString("[{$path}] could not be read", $e->getMessage());
            } finally {
                chmod($path, $mode);
            }
        }

        $this->assertSame(['a'], $this->ids());
    }

    public function test_a_directory_that_cannot_be_made_is_an_error(): void
    {
        file_put_contents($this->directory, '');

        try {
            $this->files->append([$this->record('a')]);
            $this->fail('No exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($this->directory, $e->getMessage());
        } finally {
            unlink($this->directory);
        }
    }

    public function test_processes_writing_and_pruning_at_once_lose_nothing(): void
    {
        $this->files->append(array_map(fn (int $i): array => $this->record("old-{$i}", ['retention_days' => 1]), range(1, 50)));

        $writers = [];

        foreach (['a', 'b', 'c', 'd'] as $writer) {
            $writers[] = $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/append-records.php', $this->directory, $writer, '50']);
            $process->start();
        }

        $pruned = 0;

        while (array_filter($writers, static fn (Process $process): bool => $process->isRunning()) !== []) {
            // More to expire each time, so every prune rewrites the file the others are writing to.
            $this->files->append([$this->record('late-'.uniqid('', true), ['retention_days' => 1])]);
            $pruned += $this->files->prune(CarbonImmutable::parse('2026-12-20T00:00:00Z'));
        }

        foreach ($writers as $process) {
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }

        $this->assertGreaterThan(50, $pruned);
        $this->assertCount(200, array_unique($this->ids()));
    }

    /** A value inside $levels arrays. */
    private static function nested(int $levels): mixed
    {
        $value = 1;

        for ($i = 0; $i < $levels; $i++) {
            $value = [$value];
        }

        return $value;
    }

    /** @param  array<string, mixed>  $values */
    private function record(string $id, array $values = []): array
    {
        return array_replace(['@timestamp' => '2026-12-16T10:00:00.000Z', 'event_id' => $id, 'retention_days' => null], $values);
    }

    /** @return list<int> the modes of the directory, the day file and the lock file */
    private function modes(): array
    {
        clearstatcache();

        return array_map(
            static fn (string $path): int => fileperms($path) & 0777,
            [$this->directory, $this->path('2026-12-16'), $this->directory.'/.lock'],
        );
    }

    private function path(string $day): string
    {
        return "{$this->directory}/{$day}.jsonl";
    }

    /** @return list<string> */
    private function ids(?string $from = null, ?string $to = null): array
    {
        $ids = [];

        foreach ($this->files->scan($from, $to) as $entry) {
            $ids[] = $entry->record['event_id'];
        }

        return $ids;
    }
}
