<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\Sync;

use FGTCLB\HisClient\PersonOrgunitService;
use FGTCLB\HisClient\PersonService;
use FGTCLB\HisClientFacade\Collection\EmailAddressCollection;
use FGTCLB\HisClientFacade\Collection\HyperlinkCollection;
use FGTCLB\HisClientFacade\Collection\MessengerCollection;
use FGTCLB\HisClientFacade\Collection\PhoneNumberCollection;
use FGTCLB\HisClientFacade\Collection\PostAddressCollection;
use FGTCLB\HisClientFacade\Model\ContactDetails;
use FGTCLB\HisClientFacade\Model\EmailAddress;
use FGTCLB\HisClientFacade\Model\PhoneNumber;
use FGTCLB\HisConnector\Configuration\SyncConfiguration;
use FGTCLB\HisConnector\Configuration\SyncStrategy;
use FGTCLB\HisConnector\Service\DataSynchronizer;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Console\CommandRegistry;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

final class InlineRelationTest extends AbstractHisConnectorTestCase
{
    protected array $testExtensionsToLoad = [
        'fgtclb/his-connector',
        'typo3conf/ext/his_connector/Tests/Functional/DependencyInjection/Fixtures/Extensions/test_soap_client',
        'typo3conf/ext/his_connector/Tests/Functional/Sync/Fixtures/Extensions/test_sync',
    ];

    /**
     * @return iterable<string, array{SyncStrategy, list<list<int>>, list<int>, list<int>}>
     */
    public static function relationsDataProvider(): iterable
    {
        yield 'keep fewer' => [SyncStrategy::KeepDeleted, [[1]], [1, 2, 3], []];
        yield 'keep empty' => [SyncStrategy::KeepDeleted, [[]], [1, 2, 3], []];
        yield 'unchanged' => [SyncStrategy::KeepDeleted, [[1, 2, 3]], [1, 2, 3], []];
        yield 'additional' => [SyncStrategy::KeepDeleted, [[1, 2, 3, 4]], [1, 2, 3, 4], []];
        yield 'replacement' => [SyncStrategy::KeepDeleted, [[1, 4]], [1, 2, 3, 4], []];
        yield 'disable fewer' => [SyncStrategy::DisableDeleted, [[1]], [1, 2, 3], [2, 3]];
        yield 'disable empty' => [SyncStrategy::DisableDeleted, [[]], [1, 2, 3], [1, 2, 3]];
        yield 'remove fewer' => [SyncStrategy::RemoveDeleted, [[1]], [1], []];
        yield 'two source records for one parent' => [SyncStrategy::RemoveDeleted, [[1], [2]], [1, 2], []];
        yield 'remove empty' => [SyncStrategy::RemoveDeleted, [[]], [], []];
    }

    /**
     * @param SyncStrategy $strategy Handling of records missing from a complete response
     * @param list<list<int>> $incoming Email address IDs returned by HIS for the same parent, per source record
     * @param list<int> $linked Expected IDs of linked email addresses, which are not deleted
     * @param list<int> $hidden Expected IDs of disabled email addresses
     */
    #[Test]
    #[DataProvider('relationsDataProvider')]
    public function countersMatchLinkedRecordsAfterRepeatedImports(SyncStrategy $strategy, array $incoming, array $linked, array $hidden): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/counters_base.csv');
        $this->setUpBackendUser(1);
        $config = $this->contactDetailsConfiguration($strategy);
        $synchronizer = $this->get(DataSynchronizer::class);
        $identifiers = static fn(int $id): string => 'emailAddress-' . $id;
        for ($run = 0; $run < 2; ++$run) {
            $records = [];
            foreach ($incoming as $ids) {
                $records = [...$records, ...$synchronizer->processEntity($this->contactDetails(456, $ids), $config)];
            }
            $synchronizer->performPostProcessing($records, $config);

            $rows = $this->fetchNotDeletedRecords(1);
            $this->assertEqualsCanonicalizing(array_map($identifiers, $linked), array_column($rows, 'hisconnector_identifier'));
            $disabledRows = array_filter($rows, static fn(array $row): bool => (int)$row['hidden'] === 1);
            $this->assertEqualsCanonicalizing(array_map($identifiers, $hidden), array_column($disabledRows, 'hisconnector_identifier'));
            $this->assertSame(count($rows), $this->fetchCounter(1));
            $this->assertSame(['emailAddress-8'], array_column($this->fetchNotDeletedRecords(2), 'hisconnector_identifier'));
        }
    }

    #[Test]
    public function linkedRecordsKeepTheirOrderAfterReturnedRecords(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/counters_base.csv');
        $this->setUpBackendUser(1);
        $config = $this->contactDetailsConfiguration(SyncStrategy::KeepDeleted);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [4, 2]), $config), $config);

        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $identifiers = $queryBuilder->select('hisconnector_identifier')
            ->from('test_sync_record')
            ->where(
                $queryBuilder->expr()->eq('parentid', 1),
                $queryBuilder->expr()->eq('deleted', 0),
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchFirstColumn();
        $this->assertSame(['emailAddress-4', 'emailAddress-2', 'emailAddress-1', 'emailAddress-3'], $identifiers);
    }

    /**
     * @return iterable<string, array{SyncStrategy, string}>
     */
    public static function missingParentDataProvider(): iterable
    {
        yield 'removeDeleted removes imported inline records recursively' => [SyncStrategy::RemoveDeleted, 'removed_parent_remove_expected.csv'];
        yield 'disableDeleted disables imported inline records recursively' => [SyncStrategy::DisableDeleted, 'removed_parent_disable_expected.csv'];
    }

    #[Test]
    #[DataProvider('missingParentDataProvider')]
    public function strategyForMissingParentAppliesToItsImportedInlineRecords(SyncStrategy $strategy, string $expectedDataSet): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/removed_parent_base.csv');
        $this->setUpBackendUser(1);
        $config = $this->contactDetailsConfiguration($strategy);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [1]), $config), $config);

        $this->assertCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/' . $expectedDataSet);
    }

    /**
     * A table can be synced on its own and be the table of a 1:n inline relation
     * of a synced parent at the same time, e.g. for hierarchies. The records
     * linked to a synced parent are handled per parent then.
     */
    #[Test]
    public function recordsOfTableSyncedOnItsOwnAndAsInlineRecordsAreHandledPerParent(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/same_table_base.csv');
        $this->setUpBackendUser(1);
        $config = $this->hierarchyConfiguration(SyncStrategy::RemoveDeleted);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [1, 2]), $config), $config);

        $this->assertSame(
            ['contactDetails-456' => 2, 'emailAddress-1' => 0, 'emailAddress-2' => 0],
            $this->fetchNotDeletedSameTableRecords(),
        );

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [1]), $config), $config);

        $this->assertSame(
            ['contactDetails-456' => 1, 'emailAddress-1' => 0],
            $this->fetchNotDeletedSameTableRecords(),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: SyncStrategy, 2: string, 3: array<int, list<int>>, 4: array<string, int>, 5?: list<string>}>
     */
    public static function hierarchyDataProvider(): iterable
    {
        yield 'record returned on its own stays linked to a parent not returning it, removeDeleted' => [
            'hierarchy_moved_to_top_level_base.csv', SyncStrategy::RemoveDeleted, '', [456 => [], 457 => []],
            ['contactDetails-456' => 1, 'contactDetails-457' => 0],
        ];
        yield 'record returned on its own stays linked to a parent not returning it, disableDeleted' => [
            'hierarchy_moved_to_top_level_base.csv', SyncStrategy::DisableDeleted, '', [456 => [], 457 => []],
            ['contactDetails-456' => 1, 'contactDetails-457' => 0],
        ];
        yield 'record linked to a disabled parent, which is not returned, is disabled' => [
            'hierarchy_parent_removed_base.csv', SyncStrategy::DisableDeleted, '', [456 => []],
            ['contactDetails-456' => 0, 'contactDetails-457' => 0, 'contactDetails-999' => 1],
            ['contactDetails-457', 'contactDetails-999'],
        ];
        // Broken data, each record is linked to an existing parent
        yield 'records linked to each other without root are kept, disableDeleted' => [
            'hierarchy_cycle_base.csv', SyncStrategy::DisableDeleted, '', [456 => []],
            ['contactDetails-456' => 0, 'contactDetails-998' => 1, 'contactDetails-999' => 1],
        ];
        yield 'records linked to each other without root are kept, removeDeleted' => [
            'hierarchy_cycle_base.csv', SyncStrategy::RemoveDeleted, '', [456 => []],
            ['contactDetails-456' => 0, 'contactDetails-998' => 1, 'contactDetails-999' => 1],
        ];
        yield 'record returned on its own is kept if its parent is removed' => [
            'hierarchy_parent_removed_base.csv', SyncStrategy::RemoveDeleted, '', [456 => [], 457 => []],
            ['contactDetails-456' => 0, 'contactDetails-457' => 0],
        ];
        yield 'inline records of a protected parent are kept' => [
            'hierarchy_protected_parent_base.csv', SyncStrategy::RemoveDeleted, 'skip_sync', [456 => [1], 457 => []],
            ['contactDetails-456' => 1, 'contactDetails-457' => 0, 'emailAddress-1' => 0],
        ];
        yield 'record moved to another parent' => [
            'hierarchy_moved_to_other_parent_base.csv', SyncStrategy::RemoveDeleted, '', [456 => [], 457 => [1]],
            ['contactDetails-456' => 0, 'contactDetails-457' => 1, 'emailAddress-1' => 0],
        ];
    }

    /**
     * Records of a table synced on its own, which are linked to a parent of the
     * same table, e.g. organisational units.
     *
     * @param string $baseDataSet Initial database state
     * @param SyncStrategy $strategy Handling of records missing from a complete response
     * @param string $skipField Skip field of the parent mapping
     * @param array<int, list<int>> $incoming Email address IDs returned by HIS per person ID
     * @param array<string, int> $expected Counter of child records per identifier of the records not deleted
     * @param list<string> $expectedHidden Identifiers of disabled records
     */
    #[Test]
    #[DataProvider('hierarchyDataProvider')]
    public function hierarchyOfSyncedTableIsKeptConsistent(string $baseDataSet, SyncStrategy $strategy, string $skipField, array $incoming, array $expected, array $expectedHidden = []): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/' . $baseDataSet);
        $this->setUpBackendUser(1);
        $config = $this->hierarchyConfiguration($strategy, $skipField);
        $synchronizer = $this->get(DataSynchronizer::class);
        $records = [];
        foreach ($incoming as $personId => $ids) {
            $records = [...$records, ...$synchronizer->processEntity($this->contactDetails($personId, $ids), $config)];
        }

        $synchronizer->performPostProcessing($records, $config);

        $this->assertSame($expected, $this->fetchNotDeletedSameTableRecords());
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $this->assertSame($expectedHidden, $queryBuilder->select('hisconnector_identifier')->from('test_sync_record')->where($queryBuilder->expr()->eq('hidden', 1))->orderBy('hisconnector_identifier')->executeQuery()->fetchFirstColumn());
    }

    /**
     * A record returned on its own is kept, while its parent is removed. Once
     * the source no longer returns it, the record is removed as well.
     */
    #[Test]
    public function recordOfRemovedParentIsRemovedOnceNoLongerReturned(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/hierarchy_parent_removed_base.csv');
        $this->setUpBackendUser(1);
        $config = $this->hierarchyConfiguration(SyncStrategy::RemoveDeleted);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing([
            ...$synchronizer->processEntity($this->contactDetails(456, []), $config),
            ...$synchronizer->processEntity($this->contactDetails(457, []), $config),
        ], $config);
        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, []), $config), $config);

        $this->assertSame(['contactDetails-456' => 0], $this->fetchNotDeletedSameTableRecords());
    }

    /**
     * The skip field of any mapping of a table protects its records, also from
     * the removal of the inline records of a removed parent.
     */
    #[Test]
    public function skipFieldOfAnyMappingProtectsInlineRecordsOfRemovedParent(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/removed_parent_base.csv');
        $this->setUpBackendUser(1);
        $config = SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findByIdForLanguage(456, "de")'],
            'storagePage' => 1,
            'syncStrategy' => SyncStrategy::RemoveDeleted->value,
            'mapping' => [
                ['entityClassName' => ContactDetails::class, 'tableName' => 'fe_users', 'fields' => [
                    'test_sync_records' => ['sourceField' => 'contactDetails.emailAddresses'],
                ]],
                ['entityClassName' => EmailAddress::class, 'tableName' => 'test_sync_record', 'skipField' => 'skip_sync', 'fields' => [
                    'title' => ['sourceField' => 'emailAddress.email'],
                ]],
                ['entityClassName' => PhoneNumber::class, 'tableName' => 'test_sync_record', 'fields' => [
                    'title' => ['sourceField' => 'phoneNumber.phoneNumber'],
                ]],
            ],
        ]);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [1]), $config), $config);

        $this->assertCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/removed_parent_remove_expected.csv');
    }

    /**
     * A record protected by the skip field is not updated, but still returned by
     * the source, so neither the record nor its inline records are removed.
     */
    #[Test]
    public function protectedParentAndItsInlineRecordsAreKept(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/protected_parent_base.csv');
        $this->setUpBackendUser(1);
        $config = SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findByIdForLanguage(456, "de")'],
            'storagePage' => 1,
            'syncStrategy' => SyncStrategy::RemoveDeleted->value,
            'mapping' => [
                ['entityClassName' => ContactDetails::class, 'tableName' => 'fe_users', 'skipField' => 'is_online', 'fields' => [
                    'test_sync_records' => ['sourceField' => 'contactDetails.emailAddresses'],
                ]],
                ['entityClassName' => EmailAddress::class, 'tableName' => 'test_sync_record', 'fields' => [
                    'title' => ['sourceField' => 'emailAddress.email'],
                ]],
            ],
        ]);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing([
            ...$synchronizer->processEntity($this->contactDetails(456, [1]), $config),
            ...$synchronizer->processEntity($this->contactDetails(457, []), $config),
        ], $config);

        $this->assertCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/protected_parent_expected.csv');
    }

    #[Test]
    public function inlineRecordsOfParentWhichCannotBeDisabledStayEnabled(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/removed_parent_base.csv');
        $this->setUpBackendUser(1);
        unset($GLOBALS['TCA']['fe_users']['ctrl']['enablecolumns']['disabled']);
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);
        $config = $this->contactDetailsConfiguration(SyncStrategy::DisableDeleted);
        $synchronizer = $this->get(DataSynchronizer::class);

        $synchronizer->performPostProcessing($synchronizer->processEntity($this->contactDetails(456, [1]), $config), $config);

        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $this->assertSame(0, $queryBuilder->count('uid')->from('test_sync_record')->where($queryBuilder->expr()->eq('hidden', 1))->executeQuery()->fetchOne());
    }

    /**
     * @return iterable<string, array{bool, array<string, int>, string, string, bool}>
     */
    public static function importScenariosDataProvider(): iterable
    {
        yield 'complete import without functions' => [false, [], 'Processed: 2', 'command_complete_expected.csv', false];
        yield 'failed second lookup' => [true, [], 'Processed: 2 (1 with errors)', 'command_first_expected.csv', true];
        yield 'limited import' => [false, ['--limit' => 1], 'Processed: 1', 'command_first_expected.csv', true];
        yield 'offset import' => [false, ['--offset' => 1], 'Processed: 1', 'command_second_expected.csv', true];
    }

    /**
     * @param bool $failLookup Whether looking up the functions of the second person fails
     * @param array<string, int> $options Options of the sync command
     * @param string $summary Expected summary of the sync command
     * @param string $expectedDataSet Expected database state
     * @param bool $skipped Whether the sync strategy is expected to be skipped
     */
    #[Test]
    #[DataProvider('importScenariosDataProvider')]
    public function onlyCompleteImportsApplyStrategyAndLocalOrProtectedRecordsAreKept(
        bool $failLookup,
        array $options,
        string $summary,
        string $expectedDataSet,
        bool $skipped,
    ): void {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/command_base.csv');
        $this->setUpBackendUser(1);
        $client = $this->createStub(\SoapClient::class);
        $client->method('__soapCall')->willReturnCallback(static fn(string $operation, array $arguments): object => match ($operation) {
            'findPerson60' => new PersonService\Struct\FindPerson60Response(new PersonService\Struct\PersonIdsType([456, 457])),
            'readPerson' => new PersonService\Struct\ReadPersonResponse(new PersonService\Struct\PersonExisting($arguments[0]->getId(), 'Updated')),
            'searchAffiliationsForPerson' => $failLookup && $arguments[0]->getPersonId() === 457
                ? throw new \SoapFault('Server', 'Service unavailable')
                : new PersonOrgunitService\Struct\SearchAffiliationsForPersonResponse(new PersonOrgunitService\Struct\AffiliationsType([])),
            default => throw new \LogicException(sprintf('Unexpected SOAP operation "%s".', $operation), 1797522001),
        });
        $this->get(PersonService\Service\Service::class)->setSoapClient($client);
        $this->get(PersonOrgunitService\Service\Service::class)->setSoapClient($client);
        $command = new CommandTester($this->get(CommandRegistry::class)->get('hisconnector:sync'));

        $command->execute(['config' => 'EXT:test_sync/Configuration/HisConnector/inline.yaml', ...$options]);

        $this->assertStringContainsString($summary, $command->getDisplay());
        $skippedMessage = 'Skipped the "removeDeleted" sync strategy';
        if ($skipped) {
            $this->assertStringContainsString($skippedMessage, $command->getDisplay());
        } else {
            $this->assertStringNotContainsString($skippedMessage, $command->getDisplay());
        }
        $this->assertCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/' . $expectedDataSet);
    }

    private function contactDetailsConfiguration(SyncStrategy $strategy): SyncConfiguration
    {
        return SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findByIdForLanguage(456, "de")'],
            'storagePage' => 1,
            'syncStrategy' => $strategy->value,
            'mapping' => [
                ['entityClassName' => ContactDetails::class, 'tableName' => 'fe_users', 'fields' => [
                    'test_sync_records' => ['sourceField' => 'contactDetails.emailAddresses'],
                ]],
                ['entityClassName' => EmailAddress::class, 'tableName' => 'test_sync_record', 'skipField' => 'skip_sync', 'fields' => [
                    'title' => ['sourceField' => 'emailAddress.email'],
                ]],
            ],
        ]);
    }

    private function hierarchyConfiguration(SyncStrategy $strategy, string $skipField = ''): SyncConfiguration
    {
        return SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findByIdForLanguage(456, "de")'],
            'storagePage' => 1,
            'syncStrategy' => $strategy->value,
            'mapping' => [
                ['entityClassName' => ContactDetails::class, 'tableName' => 'test_sync_record', 'skipField' => $skipField, 'fields' => [
                    'children' => ['sourceField' => 'contactDetails.emailAddresses'],
                ]],
                ['entityClassName' => EmailAddress::class, 'tableName' => 'test_sync_record', 'fields' => [
                    'title' => ['sourceField' => 'emailAddress.email'],
                ]],
            ],
        ]);
    }

    /**
     * @param list<int> $emailAddressIds
     */
    private function contactDetails(int $personId, array $emailAddressIds): ContactDetails
    {
        return new ContactDetails(
            $personId,
            PostAddressCollection::fromArray([]),
            EmailAddressCollection::fromArray(array_map(
                static fn(int $id): EmailAddress => new EmailAddress($id, $id . '@example.org', false, null),
                $emailAddressIds,
            )),
            PhoneNumberCollection::fromArray([]),
            HyperlinkCollection::fromArray([]),
            MessengerCollection::fromArray([]),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchNotDeletedRecords(int $parentId): array
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        return $queryBuilder->select('hisconnector_identifier', 'hidden')
            ->from('test_sync_record')
            ->where(
                $queryBuilder->expr()->eq('parentid', $parentId),
                $queryBuilder->expr()->eq('deleted', 0),
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @return array<string, int> Counter of child records per identifier
     */
    private function fetchNotDeletedSameTableRecords(): array
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder->select('hisconnector_identifier', 'children')
            ->from('test_sync_record')
            ->where($queryBuilder->expr()->eq('deleted', 0))
            ->orderBy('hisconnector_identifier')
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map(intval(...), array_column($rows, 'children', 'hisconnector_identifier'));
    }

    private function fetchCounter(int $userId): int
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('fe_users');
        $queryBuilder->getRestrictions()->removeAll();
        return (int)$queryBuilder->select('test_sync_records')
            ->from('fe_users')
            ->where($queryBuilder->expr()->eq('uid', $userId))
            ->executeQuery()
            ->fetchOne();
    }
}
