<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Collection;

use FGTCLB\HisClientFacade\Exception\IncompleteResponseException;
use FGTCLB\HisClientFacade\Iterator\PersonFunctionCollectionIterator;
use FGTCLB\HisClientFacade\Model\PersonFunction;

/**
 * @template-implements PartialCollectionInterface<PersonFunction>
 * @template-implements ValidityAwareCollectionInterface<PersonFunction>
 *
 * @immutable
 */
final readonly class PersonFunctionCollection implements PartialCollectionInterface, ValidityAwareCollectionInterface
{
    /**
     * @var list<PersonFunction>
     */
    private array $items;

    /**
     * @param list<PersonFunction> $items
     * @param list<string> $unavailableIdentifiers Identifiers of affiliations HIS failed to send
     */
    public static function fromArray(array $items, array $unavailableIdentifiers = []): self
    {
        return new self($unavailableIdentifiers, ...$items);
    }

    /**
     * @param list<string> $unavailableIdentifiers
     */
    private function __construct(private array $unavailableIdentifiers, PersonFunction ...$items)
    {
        assert(array_is_list($items));
        $this->items = $items;
    }

    /**
     * Unavailable affiliations are kept by slice() and the validity filters,
     * because their range and validity are unknown.
     *
     * @return list<string>
     */
    public function getUnavailableIdentifiers(): array
    {
        return $this->unavailableIdentifiers;
    }

    /**
     * @return list<PersonFunction>
     */
    public function asArray(): array
    {
        return $this->items;
    }

    public function getIterator(): PersonFunctionCollectionIterator
    {
        return new PersonFunctionCollectionIterator($this);
    }

    public function count(): int
    {
        return count($this->items);
    }

    /**
     * @throws IncompleteResponseException If HIS failed to send an affiliation
     */
    public function first(): ?PersonFunction
    {
        if ($this->unavailableIdentifiers !== []) {
            throw new IncompleteResponseException('The first affiliation is unknown, HIS failed to send some of them.', 1797429306);
        }
        return array_first($this->items);
    }

    /**
     * @throws IncompleteResponseException If HIS failed to send an affiliation
     */
    public function last(): ?PersonFunction
    {
        if ($this->unavailableIdentifiers !== []) {
            throw new IncompleteResponseException('The last affiliation is unknown, HIS failed to send some of them.', 1797429307);
        }
        return array_last($this->items);
    }

    public function slice(int $offset, ?int $length = null): self
    {
        return self::fromArray(array_slice($this->items, $offset, $length), $this->unavailableIdentifiers);
    }

    public function onlyValidAt(\DateTimeInterface $at): self
    {
        return self::fromArray(array_values(array_filter(
            $this->items,
            fn(PersonFunction $personFunction) => $personFunction->isValidAt($at),
        )), $this->unavailableIdentifiers);
    }

    public function notValidAt(\DateTimeInterface $at): self
    {
        return self::fromArray(array_values(array_filter(
            $this->items,
            fn(PersonFunction $personFunction) => !$personFunction->isValidAt($at),
        )), $this->unavailableIdentifiers);
    }

    public static function getItemType(): string
    {
        return PersonFunction::class;
    }
}
