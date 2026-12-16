<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Sync;

final readonly class SyncRecord
{
    /**
     * @param SyncFieldInterface[] $fields
     * @param bool $incomplete HIS failed to send related records of this record,
     *                         so records missing from the import must not be
     *                         treated as removed
     */
    public function __construct(
        public string $tableName,
        public int $storagePage,
        public SyncField $syncIdentifier,
        public ?SyncField $relation = null,
        public int|string|null $insertUpdateId = null,
        private array $fields = [],
        public bool $incomplete = false,
    ) {}

    public function withInsertUpdateId(int|string $insertUpdateId): self
    {
        return new self(
            tableName: $this->tableName,
            storagePage: $this->storagePage,
            syncIdentifier: $this->syncIdentifier,
            relation: $this->relation,
            insertUpdateId: $insertUpdateId,
            fields: $this->fields,
            incomplete: $this->incomplete,
        );
    }

    public function withFields(SyncFieldInterface ...$fields): self
    {
        return new self(
            tableName: $this->tableName,
            storagePage: $this->storagePage,
            syncIdentifier: $this->syncIdentifier,
            relation: $this->relation,
            insertUpdateId: $this->insertUpdateId,
            fields: $fields,
            incomplete: $this->incomplete,
        );
    }

    public function withIncomplete(bool $incomplete): self
    {
        return new self(
            tableName: $this->tableName,
            storagePage: $this->storagePage,
            syncIdentifier: $this->syncIdentifier,
            relation: $this->relation,
            insertUpdateId: $this->insertUpdateId,
            fields: $this->fields,
            incomplete: $incomplete,
        );
    }

    /**
     * Whether HIS failed to send related records of this record or of one of
     * its related records.
     */
    public function isIncompleteIncludingRelatedRecords(): bool
    {
        if ($this->incomplete) {
            return true;
        }
        foreach ($this->fields as $field) {
            if (!$field instanceof SyncRelatedRecords) {
                continue;
            }
            foreach ($field->getValue() as $relatedRecord) {
                if ($relatedRecord->isIncompleteIncludingRelatedRecords()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return SyncFieldInterface[]
     */
    public function getIdentifyingFields(): array
    {
        $fields = [];
        $fields[] = new SyncField('pid', $this->storagePage);
        $fields[] = $this->syncIdentifier;
        if ($this->relation instanceof SyncField) {
            $fields[] = $this->relation;
        }
        return $fields;
    }

    /**
     * @return SyncFieldInterface[]
     */
    public function getFields(): array
    {
        return $this->fields;
    }
}
