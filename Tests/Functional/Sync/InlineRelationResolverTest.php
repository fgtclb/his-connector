<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\Sync;

use FGTCLB\HisClientFacade\Model\EmailAddress;
use FGTCLB\HisConnector\Configuration\MappingConfiguration;
use FGTCLB\HisConnector\Sync\ExistingInlineRelation;
use FGTCLB\HisConnector\Sync\InlineRelationResolver;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class InlineRelationResolverTest extends AbstractHisConnectorTestCase
{
    protected array $testExtensionsToLoad = [
        'fgtclb/his-connector',
        'typo3conf/ext/his_connector/Tests/Functional/DependencyInjection/Fixtures/Extensions/test_soap_client',
        'typo3conf/ext/his_connector/Tests/Functional/Sync/Fixtures/Extensions/test_sync',
    ];

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function isForeignFieldRelationDataProvider(): iterable
    {
        yield 'inline with foreign field' => ['fe_users', 'test_sync_records', true];
        yield 'inline with foreign field and foreign table field' => ['test_sync_record', 'children', true];
        yield 'select relation' => ['fe_users', 'usergroup', false];
        yield 'no relation' => ['fe_users', 'first_name', false];
        yield 'unknown field' => ['fe_users', 'unknown_field', false];
        yield 'unknown table' => ['tx_unknown', 'test_sync_records', false];
    }

    #[Test]
    #[DataProvider('isForeignFieldRelationDataProvider')]
    public function isForeignFieldRelationDetectsInlineRelationsWithForeignField(string $tableName, string $fieldName, bool $expected): void
    {
        $this->assertSame($expected, $this->get(InlineRelationResolver::class)->isForeignFieldRelation($tableName, $fieldName));
    }

    #[Test]
    public function getForeignFieldRelationsReturnsInlineRelationsOfTable(): void
    {
        $subject = $this->get(InlineRelationResolver::class);

        $this->assertSame(['children'], array_keys($subject->getForeignFieldRelations('test_sync_record')));
        $this->assertArrayHasKey('test_sync_records', $subject->getForeignFieldRelations('fe_users'));
        $this->assertSame([], $subject->getForeignFieldRelations('tx_unknown'));
    }

    #[Test]
    public function findLinkedUidsReturnsNotDeletedRecordsOfParentInTheirOrder(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/resolver_base.csv');
        $this->setUpBackendUser(1);
        $relation = new ExistingInlineRelation(
            'test_sync_record',
            1,
            'children',
            MappingConfiguration::fromConfig(['entityClassName' => EmailAddress::class, 'tableName' => 'test_sync_record']),
        );

        $this->assertSame([3, 2], $this->get(InlineRelationResolver::class)->findLinkedUids($relation));
    }

    #[Test]
    public function addChildConstraintsRespectsForeignTableFieldAndMatchFields(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/resolver_base.csv');
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->select('uid')->from('test_sync_record')->orderBy('uid');

        $this->get(InlineRelationResolver::class)->addChildConstraints(
            $queryBuilder,
            'test_sync_record',
            [
                'foreign_field' => 'parentrecord',
                'foreign_table_field' => 'parenttable',
                'foreign_match_fields' => ['title' => 'match'],
            ],
            [1, 2],
        );

        $this->assertSame([2, 4, 6], array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn()));
    }

    #[Test]
    public function addNotChildConstraintsExcludesChildRecordsOfAnyExistingParent(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/InlineRelation/resolver_base.csv');
        // Child 6 of a deleted parent
        $this->getConnectionPool()->getConnectionForTable('test_sync_record')->update('test_sync_record', ['deleted' => 1], ['uid' => 2]);
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('test_sync_record');
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->select('uid')->from('test_sync_record')->orderBy('uid');

        $this->get(InlineRelationResolver::class)->addNotChildConstraints(
            $queryBuilder,
            'test_sync_record',
            [
                'foreign_field' => 'parentrecord',
                'foreign_table_field' => 'parenttable',
                'foreign_match_fields' => ['title' => 'match'],
            ],
        );

        $this->assertSame([1, 3, 5, 6], array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn()));
    }
}
