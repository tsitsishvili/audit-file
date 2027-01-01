<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Directory
    |--------------------------------------------------------------------------
    |
    | Where the files go, one per UTC day: http/2026-12-16.jsonl,
    | activity/2026-12-16.jsonl and, with performance monitoring,
    | metrics/2026-12-16.jsonl and profiles/2026-12-16.jsonl. Use an absolute
    | path on a local disk that the queue workers can write to and the
    | dashboard can read, and keep it out of the public directory. With more
    | than one server, each sees only its own.
    |
    */
    'path' => env('AUDIT_FILE_PATH') ?: storage_path('logs/audit'),

    /*
    |--------------------------------------------------------------------------
    | Permissions
    |--------------------------------------------------------------------------
    |
    | The modes of the directories and files the driver creates, as octal
    | numbers. By default only the user that writes them can read them. When
    | the dashboard runs as another user in the same group as the queue
    | workers, use 0750 and 0640. Directories and files that already exist
    | keep the modes they have.
    |
    */
    'permissions' => [
        'directory' => 0700,
        'file'      => 0600,
    ],
];
