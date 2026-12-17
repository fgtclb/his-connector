<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\Sync;

use FGTCLB\HisClientFacade\Model\PersonPicture;
use FGTCLB\HisConnector\Configuration\MappingConfiguration;
use FGTCLB\HisConnector\Sync\SyncField;
use FGTCLB\HisConnector\Sync\SyncRecord;
use FGTCLB\HisConnector\Sync\SyncRecordStatusChecker;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class SyncRecordStatusCheckerTest extends AbstractHisConnectorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/SyncRecordStatusChecker/base.csv');
    }

    /**
     * @return iterable<string, array{int|string, int|null, bool}>
     */
    public static function relationDataProvider(): iterable
    {
        yield 'existing parent' => [0, 1, true];
        yield 'other existing parent' => [2, null, false];
        // The record of a parent created in this run cannot exist yet
        yield 'new parent' => ['NEW6b24a1f1c3e5d', null, false];
    }

    #[Test]
    #[DataProvider('relationDataProvider')]
    public function existingRecordIsFoundByIdentifierAndRelation(int|string $parent, ?int $expectedUid, bool $expectedSkip): void
    {
        $syncRecord = new SyncRecord(
            tableName: 'sys_file_metadata',
            storagePage: 1,
            syncIdentifier: new SyncField('hisconnector_identifier', 'picture-1'),
            relation: new SyncField('file', $parent),
        );
        $mapping = MappingConfiguration::fromConfig([
            'entityClassName' => PersonPicture::class,
            'tableName' => 'sys_file_metadata',
            // Set for every record of the fixture
            'skipField' => 'pid',
        ]);
        $statusChecker = $this->get(SyncRecordStatusChecker::class);

        $this->assertSame($expectedUid, $statusChecker->determineInsertUpdateIdFromDatabase($syncRecord));
        $this->assertSame($expectedSkip, $statusChecker->recordShouldBeSkipped($syncRecord, $mapping));
    }
}
