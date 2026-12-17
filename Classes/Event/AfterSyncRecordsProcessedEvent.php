<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Event;

use FGTCLB\HisConnector\Configuration\SyncConfiguration;
use FGTCLB\HisConnector\Sync\SyncRecord;

final class AfterSyncRecordsProcessedEvent
{
    /**
     * @param SyncRecord[] $syncedRecords
     * @param bool $complete Whether all records of the source have been processed without
     *                       errors, which is not the case for runs limited by offset or limit
     */
    public function __construct(
        public readonly array $syncedRecords,
        public readonly SyncConfiguration $syncConfiguration,
        public readonly bool $complete = true,
    ) {}

    /**
     * Whether the run covers all data of the source. Records missing from
     * an incomplete run may still exist in HIS, so they must not be treated
     * as removed. A run is incomplete if it has been limited by offset or
     * limit, failed for some records, or HIS failed to send some data.
     */
    public function isComplete(): bool
    {
        if (!$this->complete) {
            return false;
        }
        foreach ($this->syncedRecords as $syncedRecord) {
            if ($syncedRecord->isIncompleteIncludingRelatedRecords()) {
                return false;
            }
        }
        return true;
    }
}
