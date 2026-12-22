<?php

declare(strict_types=1);

use Tsitsishvili\ElasticAudit\File\Support\DayFiles;

require __DIR__.'/../../vendor/autoload.php';

[, $directory, $writer, $count] = $argv;

$files = new DayFiles($directory);

for ($i = 0; $i < (int) $count; $i++) {
    // Larger than a stream buffer, so an unlocked write would interleave with another process's.
    $files->append([[
        '@timestamp'     => '2026-12-16T10:00:00.000Z',
        'event_id'       => "{$writer}-{$i}",
        'retention_days' => null,
        'body'           => str_repeat($writer, 20_000),
    ]]);
}
