<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Sync;

final readonly class SyncRelatedRecords implements SyncFieldInterface
{
    /**
     * @param SyncRecord[] $value
     * @param ExistingInlineRelation|null $inlineRelation 1:n inline relation of an existing parent,
     *                                                    which can link more records than the source returned
     */
    public function __construct(
        private string $name,
        private array $value,
        public ?ExistingInlineRelation $inlineRelation = null,
    ) {}

    /**
     * @param SyncRecord[] $records
     */
    public function withRecords(array $records): self
    {
        return new self($this->name, $records, $this->inlineRelation);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return SyncRecord[]
     */
    public function getValue(): array
    {
        return $this->value;
    }
}
