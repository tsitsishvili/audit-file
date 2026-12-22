<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Carbon\CarbonImmutable;
use Closure;
use Generator;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * A directory of JSON Lines files, one record per line and one file per UTC day of the records' `@timestamp`.
 *
 * Files are only appended to. Writing an event id again adds a line, and reads take the last one in the file; a retried
 * job keeps its timestamp, so its copies share a file. Writers and prune() take turns through a `.lock` file in the
 * directory, because prune() replaces files. Readers take no lock: they skip a line still being written.
 *
 * The directory and the files it creates get the modes it is given, whatever the umask: by default only the user that
 * writes them can read them. Ones that exist keep their modes.
 */
final class DayFiles
{
    /**
     * The most levels of arrays a record may nest and still be written whole. The core decodes an HTTP body up to 511
     * levels deep and a record holds it two levels down, which json_encode() refuses unless it is given a depth. The
     * number is the most Elasticsearch accepts, so every driver keeps the same records whole.
     */
    public const MAX_DEPTH = 1000;

    /** json_decode() needs a depth one more than json_encode()'s to take the same value. */
    private const DECODE_DEPTH = self::MAX_DEPTH + 1;

    /** The levels kept of a record that could not be written whole. */
    private const KEPT_DEPTH = 64;

    private const TOO_DEEP = '[removed by audit-file: nested more than 64 levels deep]';

    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D';

    /** The start of every line append() writes; anchored, so a payload can't pass for it. */
    private const EVENT_ID = '/^\{"@timestamp":"[^"\\\\]*","event_id":"([^"\\\\]+)"/';

    public function __construct(
        private readonly string $directory,
        private readonly int $directoryMode = 0700,
        private readonly int $fileMode = 0600,
    ) {}

    /**
     * A time as records are compared by: UTC to the millisecond, `Y-m-d\TH:i:s.v\Z`.
     */
    public static function time(CarbonImmutable|string $time): string
    {
        if (is_string($time)) {
            if (preg_match(self::TIME, $time) === 1) {
                return $time;
            }

            $time = CarbonImmutable::parse($time, 'UTC');
        }

        return $time->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * The text a line holds wherever it holds this string value, for scan()'s $containing.
     */
    public static function needle(string $value): string
    {
        return substr(json_encode($value, self::JSON_FLAGS), 1, -1);
    }

    /**
     * Adds records, each to the file of its day. All of a file's records are written or, when the disk is full, none.
     * A record JSON can't hold whole is written without the parts it can't hold (see line()), so one record never
     * keeps itself or the records written with it out of the log.
     *
     * @param  iterable<array<string, mixed>>  $records  with an `@timestamp` and an `event_id`
     *
     * @throws RuntimeException when the files can't be written
     */
    public function append(iterable $records): void
    {
        $lines = [];

        foreach ($records as $record) {
            $day         = substr(self::time((string) $record['@timestamp']), 0, 10);
            $lines[$day] = ($lines[$day] ?? '').self::line($record)."\n";
        }

        if ($lines === []) {
            return;
        }

        $this->makeDirectory();
        $this->locked(function () use ($lines): void {
            foreach ($lines as $day => $text) {
                $this->appendText($this->path($day), $text);
            }
        });
    }

    /**
     * The records of the days from $from to $to (`Y-m-d`, inclusive), day by day in the order they were written.
     *
     * @param  list<string>  $containing  skip lines without all of these texts, before the cost of decoding them
     * @param  ?int  $latestDays  only this many of the latest days that have a file
     * @return Generator<int, FileRecord>
     */
    public function scan(?string $from = null, ?string $to = null, array $containing = [], bool $newestDayFirst = false, ?int $latestDays = null): Generator
    {
        $days = array_values(array_filter(
            $this->days(),
            static fn (string $day): bool => ($from === null || $day >= $from) && ($to === null || $day <= $to),
        ));

        if ($latestDays !== null) {
            $days = array_slice($days, -$latestDays);
        }

        foreach ($newestDayFirst ? array_reverse($days) : $days as $day) {
            foreach ($this->lines($day, $containing) as $offset => $line) {
                $entry = self::decode($day, $offset, $line);

                if ($entry !== null) {
                    yield $entry;
                }
            }
        }
    }

    /**
     * The record scan() found at a place, or null when prune() has moved or deleted it since.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $day, int $offset, string $eventId): ?array
    {
        $file = @fopen($this->path($day), 'rb');

        if ($file === false) {
            return null;
        }

        try {
            fseek($file, $offset);
            $line = fgets($file);
        } finally {
            fclose($file);
        }

        $record = $line === false ? null : self::decode($day, $offset, $line)?->record;

        return $record !== null && (string) $record['event_id'] === $eventId ? $record : null;
    }

    /**
     * Deletes the records whose `retention_days` have passed and returns how many. A record without them is kept
     * forever. A file with expired records is replaced by one without them, or deleted when none are left.
     *
     * @throws RuntimeException when a file can't be replaced
     */
    public function prune(CarbonImmutable $now): int
    {
        $deleted   = 0;
        $time      = self::time($now);
        $yesterday = substr(self::time($now->subDay()), 0, 10);

        foreach ($this->days() as $day) {
            // The shortest retention is a day, so nothing in a later file can have expired.
            if ($day <= $yesterday) {
                // One lock per file, so writers wait for one file at most.
                $deleted += $this->locked(fn (): int => $this->pruneDay($day, $time));
            }
        }

        return $deleted;
    }

    /**
     * @throws RuntimeException
     */
    public function makeDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (@mkdir($this->directory, $this->directoryMode, true)) {
            // mkdir() takes the umask off the mode.
            @chmod($this->directory, $this->directoryMode);

            return;
        }

        // Unless another process has just made it.
        if (! is_dir($this->directory)) {
            throw new RuntimeException("The audit log directory [{$this->directory}] could not be created.");
        }
    }

    private function pruneDay(string $day, string $now): int
    {
        $path    = $this->path($day);
        $kept    = 0;
        $expired = [];

        foreach ($this->lines($day) as $offset => $line) {
            $entry = self::decode($day, $offset, $line);

            if ($entry !== null && self::expired($entry, $now)) {
                $expired[$offset] = true;
            } elseif ($entry !== null) {
                $kept++;
            }
        }

        if ($expired === []) {
            return 0;
        }

        if ($kept === 0) {
            if (! @unlink($path)) {
                throw new RuntimeException("The audit log file [{$path}] could not be deleted.");
            }

            return count($expired);
        }

        $this->replace($path, function ($file) use ($day, $expired): bool {
            foreach ($this->lines($day) as $offset => $line) {
                if (! isset($expired[$offset]) && @fwrite($file, $line) !== strlen($line)) {
                    return false;
                }
            }

            return true;
        });

        return count($expired);
    }

    private static function expired(FileRecord $entry, string $now): bool
    {
        $days = $entry->record['retention_days'] ?? null;

        return is_int($days) && self::time(CarbonImmutable::parse($entry->time)->addDays($days)) < $now;
    }

    /**
     * Writes a file next to $path and moves it over $path, so a reader sees the old file or the new one, whole.
     *
     * @param  Closure(resource): bool  $write
     */
    private function replace(string $path, Closure $write): void
    {
        $temporary = $path.'.tmp';
        $file      = @fopen($temporary, 'wb');

        if ($file === false) {
            throw new RuntimeException("The audit log file [{$temporary}] could not be written.");
        }

        try {
            @chmod($temporary, (int) fileperms($path) & 0777);
            $written = $write($file) && @fflush($file);
        } finally {
            fclose($file);
        }

        if (! $written || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("The audit log file [{$path}] could not be rewritten.");
        }
    }

    private function appendText(string $path, string $text): void
    {
        $file = @fopen($path, 'a+b');

        if ($file === false) {
            throw new RuntimeException("The audit log file [{$path}] could not be opened for writing.");
        }

        try {
            $size = (int) (fstat($file)['size'] ?? 0);

            // A file just created has the umask's mode; give it this one before a record is in it.
            if ($size === 0) {
                @chmod($path, $this->fileMode);
            }

            // A writer that was killed can leave half a line; end it, so this record does not become part of it.
            if ($size > 0 && fseek($file, -1, SEEK_END) === 0 && fgetc($file) !== "\n") {
                $text = "\n".$text;
            }

            if (@fwrite($file, $text) !== strlen($text) || ! @fflush($file)) {
                ftruncate($file, $size);

                throw new RuntimeException("The audit log file [{$path}] could not be written. Is the disk full?");
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * The last line of each event id in a day's file, by the byte it starts at. Only ids and offsets are held in memory.
     *
     * @param  list<string>  $containing
     * @return Generator<int, string>
     */
    private function lines(string $day, array $containing = []): Generator
    {
        $path = $this->path($day);
        $file = @fopen($path, 'rb');

        if ($file === false) {
            clearstatcache(true, $path);

            // Gone: pruned since the directory was listed. Still there: a log that reads as empty would hide it.
            if (! file_exists($path)) {
                return;
            }

            throw new RuntimeException("The audit log file [{$path}] could not be read. May this user read it?");
        }

        try {
            $last   = [];
            $offset = 0;

            while (($line = fgets($file)) !== false) {
                $id = self::eventId($line);

                if ($id !== null) {
                    $last[$id] = $offset;
                }

                $offset += strlen($line);
            }

            $last   = array_flip($last);
            $offset = 0;
            rewind($file);

            while (($line = fgets($file)) !== false) {
                if (isset($last[$offset]) && self::contains($line, $containing)) {
                    yield $offset => $line;
                }

                $offset += strlen($line);
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * A record as its line. One that JSON can't hold as it is, because it nests deeper than MAX_DEPTH or holds INF or
     * NAN, loses only those parts: arrays past KEPT_DEPTH levels become a note, and the numbers become their names.
     *
     * @param  array<string, mixed>  $record
     */
    private static function line(array $record): string
    {
        try {
            return json_encode($record, self::JSON_FLAGS, self::MAX_DEPTH);
        } catch (JsonException) {
            // PARTIAL_OUTPUT wins over THROW: anything else JSON has no form for is written as null.
            return json_encode(self::reduced($record, self::KEPT_DEPTH), self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR, self::MAX_DEPTH);
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function reduced(array $value, int $levels): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $levels > 1 ? self::reduced($item, $levels - 1) : self::TOO_DEEP;
            } elseif (is_float($item) && ! is_finite($item)) {
                // Named here, not by a cast: PHP 8.5 warns when NAN is cast to a string, and Laravel makes that an exception.
                $value[$key] = is_nan($item) ? 'NAN' : ($item > 0 ? 'INF' : '-INF');
            }
        }

        return $value;
    }

    /**
     * @param  list<string>  $texts
     */
    private static function contains(string $line, array $texts): bool
    {
        foreach ($texts as $text) {
            if (! str_contains($line, $text)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The event id of a whole line, or null for half a line and for a line that is no record.
     */
    private static function eventId(string $line): ?string
    {
        if (! str_ends_with($line, "}\n")) {
            return null;
        }

        if (preg_match(self::EVENT_ID, $line, $match) === 1) {
            return $match[1];
        }

        $record = json_decode($line, true, self::DECODE_DEPTH);
        $id     = is_array($record) ? ($record['event_id'] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function decode(string $day, int $offset, string $line): ?FileRecord
    {
        $record = json_decode($line, true, self::DECODE_DEPTH);

        if (! is_array($record) || ! isset($record['event_id']) || ! is_string($record['@timestamp'] ?? null)) {
            return null;
        }

        try {
            return new FileRecord($day, $offset, self::time($record['@timestamp']), $record);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string> the days that have a file, oldest first
     */
    private function days(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $names = @scandir($this->directory);

        if ($names === false) {
            throw new RuntimeException("The audit log directory [{$this->directory}] could not be read. May this user read it?");
        }

        $days = [];

        foreach ($names as $name) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})\.jsonl$/D', $name, $match) === 1) {
                $days[] = $match[1];
            }
        }

        return $days;
    }

    private function path(string $day): string
    {
        return "{$this->directory}/{$day}.jsonl";
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function locked(Closure $callback): mixed
    {
        $path = $this->directory.'/.lock';
        $lock = @fopen($path, 'cb');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException("The audit log directory [{$this->directory}] could not be locked for writing.");
        }

        // It holds nothing, but a user who can open it can hold the lock and keep every writer waiting.
        if (((fstat($lock)['mode'] ?? 0) & 0777) !== $this->fileMode) {
            @chmod($path, $this->fileMode);
        }

        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
