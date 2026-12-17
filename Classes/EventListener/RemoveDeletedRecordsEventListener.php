<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\EventListener;

use FGTCLB\HisConnector\Configuration\MappingConfiguration;
use FGTCLB\HisConnector\Configuration\SyncConfiguration;
use FGTCLB\HisConnector\Configuration\SyncStrategy;
use FGTCLB\HisConnector\Event\AfterSyncRecordsProcessedEvent;
use FGTCLB\HisConnector\Sync\ExistingInlineRelation;
use FGTCLB\HisConnector\Sync\InlineRelationResolver;
use FGTCLB\HisConnector\Sync\SyncRecord;
use FGTCLB\HisConnector\Sync\SyncRelatedRecords;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Schema\Capability\FieldCapability;
use TYPO3\CMS\Core\Schema\Capability\SystemInternalFieldCapability;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Applies the "removeDeleted" and "disableDeleted" sync strategies to
 * a storage folder after the sync process has been completed. Note that
 * this implementation does not cover all edge cases, which can lead to
 * unexpected results. This is the reason why "keepDeleted" remains the default
 * strategy.
 *
 * Records of 1:n inline relations are handled per parent record and field,
 * and the relation counter of the parent is kept in sync. Records linked to
 * an existing parent of a mapped table are never handled as records of the
 * storage folder, even if their table is synced on its own, and records
 * returned by the source on their own are kept, even if still linked.
 * Records of a deleted parent are handled as records of the storage folder
 * again, if their table is synced on its own. Removing or disabling a parent
 * also removes or disables its imported inline records, recursively.
 * Disabled records stay linked and counted.
 *
 * The current approach does NOT:
 * - make sure that records are still valid after the strategy has been
 *   executed (e. g. that "minitems" and "maxitems" constraints are still met)
 * - support multiple syncs with different data sources performed on one storage
 *   folder (each sync disables/removes records from the other sync)
 * - check if relations are still referenced from other TYPO3 records that
 *   aren't part of the sync
 * - delete unused sys_file/sys_file_metadata records
 * - enable disabled records again if the source returns them again
 * - use the DataHandler, so translations, workspace versions, the reference
 *   index and relation counters of other parents are not updated
 */
#[AsEventListener(
    identifier: 'his-connector/remove-deleted-records',
)]
final readonly class RemoveDeletedRecordsEventListener
{
    /**
     * Number of UIDs per query, to stay below the parameter limits of the DBMS
     */
    private const CHUNK_SIZE = 1000;

    public function __construct(
        private ConnectionPool $connectionPool,
        private TcaSchemaFactory $tcaSchemaFactory,
        private InlineRelationResolver $inlineRelationResolver,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(AfterSyncRecordsProcessedEvent $event): void
    {
        $syncStrategy = $event->syncConfiguration->syncStrategy;
        if ($syncStrategy === SyncStrategy::KeepDeleted) {
            return;
        }
        if (!$event->isComplete()) {
            // Records missing from an incomplete run may still exist in HIS
            $this->logger->warning('Skipped the "{strategy}" sync strategy for "{configuration}", because the run was limited by offset or limit, failed for some records or HIS failed to send related records.', [
                'strategy' => $syncStrategy->value,
                'configuration' => $event->syncConfiguration->name,
            ]);
            return;
        }
        $keepRecords = [];
        $inlineRecords = [];
        $inlineRelations = [];
        foreach ($event->syncedRecords as $syncedRecord) {
            $this->collectRecordsToKeep($syncedRecord, $keepRecords, $inlineRecords, $inlineRelations);
        }
        // Records returned by the source on their own are kept, even if they are
        // still linked to a parent, which no longer returns them
        $topLevelRecords = [];
        foreach ($keepRecords as $tableName => $perStoragePage) {
            foreach ($perStoragePage as $perSyncIdentifierColumn) {
                foreach ($perSyncIdentifierColumn as $uids) {
                    $topLevelRecords[$tableName] = [...$topLevelRecords[$tableName] ?? [], ...$uids];
                }
            }
        }
        $this->executeSyncStrategy($keepRecords, $inlineRecords, $topLevelRecords, $syncStrategy, $event->syncConfiguration);
        foreach ($inlineRelations as $inlineRelation) {
            if ($inlineRelation['relation'] !== null) {
                $this->cleanUpInlineRelation(
                    $inlineRelation['relation'],
                    $inlineRelation['storagePage'],
                    [...$inlineRelation['uids'], ...$topLevelRecords[$inlineRelation['relation']->childMapping->tableName] ?? []],
                    $topLevelRecords,
                    $syncStrategy,
                    $event->syncConfiguration,
                );
            }
        }
    }

    /**
     * Collects the synced records, which are kept by the sync strategy. Records of
     * 1:n inline relations are collected per parent record and field instead, as
     * the strategy is applied to the records linked to the parent.
     *
     * @param array<string, array<int, array<string, int[]>>> $keepRecords
     * @param array<string, int[]> $inlineRecords UIDs of records of 1:n inline relations per table
     * @param array<string, array{relation: ExistingInlineRelation|null, storagePage: int, uids: int[]}> $inlineRelations
     */
    private function collectRecordsToKeep(SyncRecord $syncRecord, array &$keepRecords, array &$inlineRecords, array &$inlineRelations): void
    {
        if (!is_int($syncRecord->insertUpdateId)) {
            return;
        }
        if ($syncRecord->relation === null) {
            $keepRecords[$syncRecord->tableName][$syncRecord->storagePage][$syncRecord->syncIdentifier->getName()][] = $syncRecord->insertUpdateId;
        } else {
            $inlineRecords[$syncRecord->tableName][] = $syncRecord->insertUpdateId;
        }
        foreach ($syncRecord->getFields() as $field) {
            if (!$field instanceof SyncRelatedRecords) {
                continue;
            }
            $uids = [];
            foreach ($field->getValue() as $relatedRecord) {
                if ($relatedRecord->relation !== null && is_int($relatedRecord->insertUpdateId)) {
                    $uids[] = $relatedRecord->insertUpdateId;
                }
                $this->collectRecordsToKeep($relatedRecord, $keepRecords, $inlineRecords, $inlineRelations);
            }
            if ($field->inlineRelation === null && $uids === []) {
                continue;
            }
            // A parent can be part of several synced records, e. g. if it has been created
            // by the first one (without an existing relation) and updated by the next one
            $key = $syncRecord->tableName . ':' . $syncRecord->insertUpdateId . ':' . $field->getName();
            $inlineRelations[$key] = [
                'relation' => $field->inlineRelation ?? $inlineRelations[$key]['relation'] ?? null,
                'storagePage' => $syncRecord->storagePage,
                'uids' => [...($inlineRelations[$key]['uids'] ?? []), ...$uids],
            ];
        }
    }

    /**
     * Applies the sync strategy to the records of the storage folder, which the
     * source did not return. Records linked to an existing parent through a 1:n
     * inline relation of a mapped table are handled per parent instead, and records
     * protected by the skip field of a mapping of the table are kept.
     *
     * @param array<string, array<int, array<string, int[]>>> $keepRecords
     * @param array<string, int[]> $inlineRecords
     * @param array<string, int[]> $topLevelRecords
     */
    private function executeSyncStrategy(array $keepRecords, array $inlineRecords, array $topLevelRecords, SyncStrategy $syncStrategy, SyncConfiguration $syncConfiguration): void
    {
        foreach ($keepRecords as $tableName => $perStoragePage) {
            foreach ($perStoragePage as $storagePage => $perSyncIdentifierColumn) {
                foreach ($perSyncIdentifierColumn as $syncIdentifierColumn => $keepRecordUids) {
                    $queryBuilder = $this->createQueryBuilder($tableName);
                    $queryBuilder->where(
                        // Integers only, inlined because the list can exceed the parameter limits of the DBMS
                        $queryBuilder->expr()->notIn('uid', array_map(intval(...), [...$keepRecordUids, ...$inlineRecords[$tableName] ?? []])),
                    );
                    $this->addImportedRecordConstraints($queryBuilder, $syncConfiguration, $tableName, $syncIdentifierColumn, $storagePage);
                    foreach ($this->getMappedTables($syncConfiguration) as $parentTable) {
                        foreach ($this->inlineRelationResolver->getForeignFieldRelations($parentTable) as $configuration) {
                            if ($configuration['foreign_table'] === $tableName) {
                                $this->inlineRelationResolver->addNotChildConstraints($queryBuilder, $parentTable, $configuration);
                            }
                        }
                    }
                    $uids = $this->fetchUids($queryBuilder, $tableName);
                    $this->applyStrategy($tableName, $uids, $syncStrategy);
                    $this->applyStrategyToInlineRecords($tableName, $uids, $storagePage, $topLevelRecords, $syncStrategy, $syncConfiguration);
                }
            }
        }
    }

    /**
     * Applies the sync strategy to the records linked to an existing parent, which
     * the source did not return, and updates the relation counter of the parent.
     * Records not created by the import (empty identifier) and records protected by
     * the skip field of the mapping are kept.
     *
     * @param int[] $uids UIDs of the records returned by the source for the parent or on their own
     * @param array<string, int[]> $topLevelRecords
     */
    private function cleanUpInlineRelation(
        ExistingInlineRelation $relation,
        int $storagePage,
        array $uids,
        array $topLevelRecords,
        SyncStrategy $syncStrategy,
        SyncConfiguration $syncConfiguration,
    ): void {
        $missing = array_values(array_diff($this->inlineRelationResolver->findLinkedUids($relation), $uids));
        if ($missing === []) {
            return;
        }
        $mapping = $relation->childMapping;
        $affectedUids = [];
        foreach (array_chunk($missing, self::CHUNK_SIZE) as $missingChunk) {
            $queryBuilder = $this->createQueryBuilder($mapping->tableName);
            $queryBuilder->where(
                $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($missingChunk, Connection::PARAM_INT_ARRAY)),
            );
            $this->addImportedRecordConstraints($queryBuilder, $syncConfiguration, $mapping->tableName, $mapping->identifierField, $storagePage);
            $affectedUids = [...$affectedUids, ...$this->fetchUids($queryBuilder, $mapping->tableName)];
        }
        if ($affectedUids === []) {
            return;
        }
        $this->applyStrategy($mapping->tableName, $affectedUids, $syncStrategy);
        $this->applyStrategyToInlineRecords($mapping->tableName, $affectedUids, $storagePage, $topLevelRecords, $syncStrategy, $syncConfiguration);
        if ($syncStrategy === SyncStrategy::RemoveDeleted) {
            // Disabled records still count, removed records do not
            $this->connectionPool->getConnectionForTable($relation->parentTable)->update(
                $relation->parentTable,
                [$relation->fieldName => count($this->inlineRelationResolver->findLinkedUids($relation))],
                ['uid' => $relation->parentUid],
            );
        }
    }

    /**
     * Applies the sync strategy to the imported records of 1:n inline relations
     * of removed or disabled parents recursively. Without a mapping for the
     * related table in the configuration, its records are not managed by the
     * import and therefore kept, and so are records returned by the source on
     * their own. Records already disabled are skipped, which also ends the
     * recursion for disabled records.
     *
     * @param int[] $parentUids
     * @param array<string, int[]> $topLevelRecords
     */
    private function applyStrategyToInlineRecords(
        string $parentTable,
        array $parentUids,
        int $storagePage,
        array $topLevelRecords,
        SyncStrategy $syncStrategy,
        SyncConfiguration $syncConfiguration,
    ): void {
        if ($parentUids === []) {
            return;
        }
        if ($syncStrategy === SyncStrategy::DisableDeleted && $this->getDisabledField($parentTable) === null) {
            // The parent has not been disabled, so its inline records stay visible
            return;
        }
        foreach ($this->inlineRelationResolver->getForeignFieldRelations($parentTable) as $configuration) {
            $childTable = (string)$configuration['foreign_table'];
            $disabledField = $this->getDisabledField($childTable);
            if ($syncStrategy === SyncStrategy::DisableDeleted && $disabledField === null) {
                continue;
            }
            foreach ($this->getIdentifierFields($syncConfiguration, $childTable) as $identifierField) {
                foreach (array_chunk($parentUids, self::CHUNK_SIZE) as $parentUidsChunk) {
                    $queryBuilder = $this->createQueryBuilder($childTable);
                    $this->inlineRelationResolver->addChildConstraints($queryBuilder, $parentTable, $configuration, $parentUidsChunk);
                    $this->addImportedRecordConstraints($queryBuilder, $syncConfiguration, $childTable, $identifierField, $storagePage);
                    if ($syncStrategy === SyncStrategy::DisableDeleted) {
                        $queryBuilder->andWhere(
                            $queryBuilder->expr()->eq((string)$disabledField, $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                        );
                    }
                    $childUids = array_values(array_diff($this->fetchUids($queryBuilder, $childTable), $topLevelRecords[$childTable] ?? []));
                    $this->applyStrategy($childTable, $childUids, $syncStrategy);
                    $this->applyStrategyToInlineRecords($childTable, $childUids, $storagePage, $topLevelRecords, $syncStrategy, $syncConfiguration);
                }
            }
        }
    }

    private function getDisabledField(string $tableName): ?string
    {
        $tcaSchema = $this->tcaSchemaFactory->get($tableName);
        if (!$tcaSchema->hasCapability(TcaSchemaCapability::RestrictionDisabledField)) {
            return null;
        }
        /** @var FieldCapability */
        $capability = $tcaSchema->getCapability(TcaSchemaCapability::RestrictionDisabledField);
        return $capability->getFieldName();
    }

    /**
     * Restricts a query to records of the storage folder created by the import,
     * which are not protected by the skip field of any mapping of the table with
     * the same identifier field. As for the import, NULL does not protect a record.
     */
    private function addImportedRecordConstraints(QueryBuilder $queryBuilder, SyncConfiguration $syncConfiguration, string $tableName, string $identifierField, int $storagePage): void
    {
        $queryBuilder->andWhere(
            $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($storagePage, Connection::PARAM_INT)),
            $queryBuilder->expr()->neq($identifierField, $queryBuilder->createNamedParameter('')),
        );
        $skipFields = [];
        foreach ($syncConfiguration->mapping as $mapping) {
            if ($mapping->tableName === $tableName && $mapping->identifierField === $identifierField && $mapping->skipField) {
                $skipFields[$mapping->skipField] = $mapping->skipField;
            }
        }
        foreach ($skipFields as $skipField) {
            $queryBuilder->andWhere($queryBuilder->expr()->or(
                $queryBuilder->expr()->eq($skipField, $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->isNull($skipField),
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function getIdentifierFields(SyncConfiguration $syncConfiguration, string $tableName): array
    {
        $identifierFields = [];
        foreach ($syncConfiguration->mapping as $mapping) {
            if ($mapping->tableName === $tableName) {
                $identifierFields[$mapping->identifierField] = $mapping->identifierField;
            }
        }
        return array_values($identifierFields);
    }

    /**
     * @return list<string>
     */
    private function getMappedTables(SyncConfiguration $syncConfiguration): array
    {
        return array_values(array_unique(array_map(
            static fn(MappingConfiguration $mapping): string => $mapping->tableName,
            $syncConfiguration->mapping,
        )));
    }

    /**
     * Selects records which are not deleted yet, including disabled records
     */
    private function createQueryBuilder(string $tableName): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($tableName);
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return $queryBuilder;
    }

    /**
     * @return list<int>
     */
    private function fetchUids(QueryBuilder $queryBuilder, string $tableName): array
    {
        return array_map(
            intval(...),
            $queryBuilder->select('uid')->from($tableName)->executeQuery()->fetchFirstColumn(),
        );
    }

    /**
     * @param int[] $uids
     */
    private function applyStrategy(string $tableName, array $uids, SyncStrategy $syncStrategy): void
    {
        $tcaSchema = $this->tcaSchemaFactory->get($tableName);
        foreach (array_chunk($uids, self::CHUNK_SIZE) as $uidsChunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($tableName);
            $queryBuilder->where(
                $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uidsChunk, Connection::PARAM_INT_ARRAY)),
            );
            switch ($syncStrategy) {
                case SyncStrategy::DisableDeleted:
                    if (!$tcaSchema->hasCapability(TcaSchemaCapability::RestrictionDisabledField)) {
                        return;
                    }
                    /** @var FieldCapability */
                    $capability = $tcaSchema->getCapability(TcaSchemaCapability::RestrictionDisabledField);
                    $queryBuilder
                        ->update($tableName)
                        ->set($capability->getFieldName(), '1');
                    break;

                case SyncStrategy::RemoveDeleted:
                    if ($tcaSchema->hasCapability(TcaSchemaCapability::SoftDelete)) {
                        /** @var SystemInternalFieldCapability */
                        $capability = $tcaSchema->getCapability(TcaSchemaCapability::SoftDelete);
                        $queryBuilder
                            ->update($tableName)
                            ->set($capability->getFieldName(), '1');
                    } else {
                        $queryBuilder->delete($tableName);
                    }
                    break;

                default:
                    return;
            }
            $queryBuilder->executeStatement();
        }
    }
}
