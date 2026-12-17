<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Unit\Event;

use FGTCLB\HisClientFacade\Model\Person;
use FGTCLB\HisConnector\Configuration\SyncConfiguration;
use FGTCLB\HisConnector\Event\AfterSyncRecordsProcessedEvent;
use FGTCLB\HisConnector\Sync\SyncField;
use FGTCLB\HisConnector\Sync\SyncRecord;
use FGTCLB\HisConnector\Sync\SyncRelatedRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class AfterSyncRecordsProcessedEventTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function isCompleteDataProvider(): iterable
    {
        yield 'complete run with complete records' => [true, false, true];
        yield 'partial or failed run' => [false, false, false];
        yield 'related record HIS failed to send' => [true, true, false];
    }

    #[Test]
    #[DataProvider('isCompleteDataProvider')]
    public function isCompleteCombinesRunAndRecords(bool $complete, bool $incompleteRelatedRecord, bool $expected): void
    {
        $relatedRecord = new SyncRecord(
            tableName: 'fe_groups',
            storagePage: 1,
            syncIdentifier: new SyncField('hisconnector_identifier', 'personFunction-1'),
            incomplete: $incompleteRelatedRecord,
        );
        $record = new SyncRecord(
            tableName: 'fe_users',
            storagePage: 1,
            syncIdentifier: new SyncField('hisconnector_identifier', 'person-1'),
            fields: [new SyncRelatedRecords('usergroup', [$relatedRecord])],
        );
        $configuration = SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findById(1)'],
            'mapping' => [['entityClassName' => Person::class, 'tableName' => 'fe_users']],
        ]);

        $subject = new AfterSyncRecordsProcessedEvent([$record], $configuration, $complete);

        $this->assertSame($expected, $subject->isComplete());
    }
}
