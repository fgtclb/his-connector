<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Model;

final readonly class OrgUnit implements PartialEntityInterface, ValidityAwareEntityInterface
{
    use ValidityAwareEntityTrait;

    public function __construct(
        public int $lid,
        public string $displayText,
        public string $shortText,
        public string $longText,
        public string $uniquename,
        public ?OrgUnit $parent,
        public ?\DateTimeInterface $validFrom,
        public ?\DateTimeInterface $validTo,
        /** HIS failed to send the longliving id of the parent unit */
        public bool $parentUnavailable = false,
    ) {}

    public function getIdentifier(): string
    {
        return sprintf('orgUnit-%d', $this->lid);
    }

    public function getUnavailableProperties(): array
    {
        return $this->parentUnavailable ? ['parent'] : [];
    }
}
