<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\File\Support\RecordLog;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;

/**
 * PHP profiles in daily JSON Lines files. The day files key a line by `event_id`, which a profile record has not, so
 * the line carries the profile id under that name too and find() takes it out again.
 */
final class FileProfileStore implements ProfileStore
{
    private readonly RecordLog $log;

    public function __construct(DayFiles $files)
    {
        // Profiles are only looked up by id, so nothing sorts or filters them.
        $this->log = new RecordLog($files, [], []);
    }

    public function write(ProfileData $data): void
    {
        // These two first: DayFiles finds a line's id at its start, without decoding the payload after it.
        $this->log->write([['@timestamp' => $data->timestamp, 'event_id' => $data->profileId] + ProfileRecord::fromData($data)]);
    }

    public function find(string $profileId): ?array
    {
        $profile = $this->log->find($profileId);

        if ($profile !== null) {
            unset($profile['event_id']);
        }

        return $profile;
    }

    public function prune(): int
    {
        return $this->log->prune();
    }
}
