<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

/**
 * A record read from a day file, and where it was.
 */
final class FileRecord
{
    /**
     * @param  string  $day  the file's UTC day, `Y-m-d`
     * @param  int  $offset  the byte its line starts at
     * @param  string  $time  its `@timestamp` as DayFiles::time() writes it, so times compare as strings
     * @param  array<string, mixed>  $record
     */
    public function __construct(
        public readonly string $day,
        public readonly int $offset,
        public readonly string $time,
        public readonly array $record,
    ) {}
}
