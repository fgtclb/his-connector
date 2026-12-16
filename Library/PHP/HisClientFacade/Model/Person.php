<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Model;

use FGTCLB\HisClient\KeyvalueService\Struct\CountryValue;
use FGTCLB\HisClient\PersonService\Struct\AcademicDegree;
use FGTCLB\HisClient\PersonService\Struct\Gender;
use FGTCLB\HisClient\PersonService\Struct\PersoninfoDto;
use FGTCLB\HisClient\PersonService\Struct\Title;
use FGTCLB\HisClientFacade\Collection\AccountCollection;
use FGTCLB\HisClientFacade\Collection\ContactDetailsCollection;
use FGTCLB\HisClientFacade\Collection\PersonAttributeCollection;
use FGTCLB\HisClientFacade\Collection\PersonFunctionCollection;
use FGTCLB\HisClientFacade\Collection\PersonPictureCollection;

final readonly class Person implements PartialEntityInterface
{
    public function __construct(
        public int $id,
        public ?string $firstname,
        public ?string $surname,
        public ?Gender $gender,
        public ?string $dateofbirth,
        public ?string $allfirstnames,
        public ?string $birthname,
        public ?string $artistname,
        public ?string $nameprefix,
        public ?string $namesuffix,
        public ?string $academicdegreesuffix,
        public ?AcademicDegree $academicdegree,
        public ?Title $title,
        public ?string $birthcity,
        public ?CountryValue $country,
        public ?PersoninfoDto $personInfo,
        public ?string $createdAt,
        public ?string $updatedAt,
        /** @var \Closure(): ContactDetailsCollection */
        private \Closure $fetchContactDetailsClosure,
        /** @var \Closure(): PersonalData */
        private \Closure $fetchPersonalDataClosure,
        /** @var \Closure(int): PersonPictureCollection */
        private \Closure $fetchPicturesClosure,
        /** @var \Closure(): PersonFunctionCollection */
        private \Closure $fetchFunctionsClosure,
        /** @var \Closure(): AccountCollection */
        private \Closure $fetchAccountsClosure,
        /** @var \Closure(): PersonAttributeCollection */
        private \Closure $fetchAttributesClosure,
        /** HIS failed to send the academic degree catalogue */
        public bool $academicDegreeUnavailable = false,
    ) {}

    public function getIdentifier(): string
    {
        return sprintf('person-%d', $this->id);
    }

    public function getUnavailableProperties(): array
    {
        return $this->academicDegreeUnavailable ? ['academicdegree'] : [];
    }

    public function getPersonalData(): PersonalData
    {
        // TODO cache result? Use proper lazy object?
        return ($this->fetchPersonalDataClosure)();
    }

    public function getContactDetails(): ContactDetailsCollection
    {
        return ($this->fetchContactDetailsClosure)();
    }

    public function getPictures(int $hisKey): PersonPictureCollection
    {
        // TODO cache result? Use proper lazy object?
        return ($this->fetchPicturesClosure)($hisKey);
    }

    public function getFunctions(): PersonFunctionCollection
    {
        return ($this->fetchFunctionsClosure)();
    }

    public function getAccounts(): AccountCollection
    {
        // TODO cache result? Use proper lazy object?
        return ($this->fetchAccountsClosure)();
    }

    public function getAttributes(): PersonAttributeCollection
    {
        // TODO cache result? Use proper lazy object?
        return ($this->fetchAttributesClosure)();
    }
}
