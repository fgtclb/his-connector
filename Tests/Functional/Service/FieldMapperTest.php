<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Unit\Service;

use FGTCLB\HisClientFacade\Collection\AccountCollection;
use FGTCLB\HisClientFacade\Collection\ContactDetailsCollection;
use FGTCLB\HisClientFacade\Collection\EmailAddressCollection;
use FGTCLB\HisClientFacade\Collection\HyperlinkCollection;
use FGTCLB\HisClientFacade\Collection\MessengerCollection;
use FGTCLB\HisClientFacade\Collection\PersonAttributeCollection;
use FGTCLB\HisClientFacade\Collection\PersonFunctionCollection;
use FGTCLB\HisClientFacade\Collection\PersonPictureCollection;
use FGTCLB\HisClientFacade\Collection\PhoneNumberCollection;
use FGTCLB\HisClientFacade\Exception\IncompleteResponseException;
use FGTCLB\HisClientFacade\Model\OrgUnit;
use FGTCLB\HisClientFacade\Model\Person;
use FGTCLB\HisClientFacade\Model\PersonalData;
use FGTCLB\HisClientFacade\Model\PersonFunction;
use FGTCLB\HisConnector\Configuration\FieldMapping;
use FGTCLB\HisConnector\Exception\FieldMappingException;
use FGTCLB\HisConnector\Service\FieldMapper;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class FieldMapperTest extends AbstractHisConnectorTestCase
{
    protected bool $initializeDatabase = false;

    /**
     * @return array{config: mixed[], expectedResult: mixed}[]
     */
    public static function applyFieldMappingDataProvider(): array
    {
        return [
            'field mapping from scalar value' => [
                'config' => ['sourceField' => 'foo'],
                'expectedResult' => 'bar',
            ],
            'field mapping from non-existent field' => [
                'config' => ['sourceField' => 'foo.bar'],
                'expectedResult' => null,
            ],
            'field mapping from public property' => [
                'config' => ['sourceField' => 'person.firstname'],
                'expectedResult' => 'first name',
            ],
            'field mapping from getter' => [
                'config' => ['sourceField' => 'person.personalData.workplaceDescription'],
                'expectedResult' => 'workplace',
            ],
            'field mapping from nullable property' => [
                'config' => ['sourceField' => 'person.gender.uniquename'],
                'expectedResult' => null,
            ],
            'expression with result' => [
                'config' => ['sourceExpression' => 'person.getPersonalData()?.workplaceDescription'],
                'expectedResult' => 'workplace',
            ],
            'expression without result' => [
                'config' => ['sourceExpression' => 'person.gender?.getUniquename()'],
                'expectedResult' => null,
            ],
            'matching value mapping' => [
                'config' => [
                    'sourceField' => 'person.id',
                    'valueMapping' => [['source' => 123, 'target' => 456], ['source' => 456, 'target' => 789]],
                    'valueMappingDefault' => 432,
                ],
                'expectedResult' => 456,
            ],
            'non-matching value mapping' => [
                'config' => [
                    'sourceField' => 'person.id',
                    'valueMapping' => [['source' => 234, 'target' => 456], ['source' => 456, 'target' => 789]],
                ],
                'expectedResult' => 123,
            ],
            'non-matching value mapping with default' => [
                'config' => [
                    'sourceField' => 'person.id',
                    'valueMapping' => [['source' => 234, 'target' => 456], ['source' => 456, 'target' => 789]],
                    'valueMappingDefault' => 432,
                ],
                'expectedResult' => 432,
            ],
            'fallback value' => [
                'config' => [
                    'sourceField' => 'person.country.defaulttext',
                    'fallbackValue' => 'Germany',
                ],
                'expectedResult' => 'Germany',
            ],
        ];
    }

    /**
     * @param mixed[] $config
     */
    #[Test]
    #[DataProvider('applyFieldMappingDataProvider')]
    public function applyFieldMapping(array $config, mixed $expectedResult): void
    {
        $availableVariables = [
            'person' => new Person(
                id: 123,
                firstname: 'first name',
                surname: 'last name',
                gender: null,
                dateofbirth: '1990-01-01',
                allfirstnames: null,
                birthname: null,
                artistname: null,
                nameprefix: null,
                namesuffix: null,
                academicdegreesuffix: null,
                academicdegree: null,
                title: null,
                birthcity: null,
                country: null,
                personInfo: null,
                createdAt: null,
                updatedAt: null,
                fetchContactDetailsClosure: fn() => ContactDetailsCollection::fromArray([]),
                fetchPersonalDataClosure: fn() => new PersonalData(123, 'workplace', 'academic career', null, null, null, null, null),
                fetchPicturesClosure: fn(int $hisKey) => PersonPictureCollection::fromArray([]),
                fetchFunctionsClosure: fn() => PersonFunctionCollection::fromArray([]),
                fetchAccountsClosure: fn() => AccountCollection::fromArray([]),
                fetchAttributesClosure: fn() => PersonAttributeCollection::fromArray([]),
            ),
            'foo' => 'bar',
        ];
        $subject = new FieldMapper();
        $this->assertEquals($expectedResult, $subject->applyFieldMapping(FieldMapping::fromConfig($config, 'some_table', 'some_field'), $availableVariables));
    }

    /**
     * @return array{config: mixed[], expectedException: class-string<\Throwable>, expectedExceptionCode: int}[]
     */
    public static function applyFieldMappingThrowsExceptionDataProvider(): array
    {
        return [
            'access non-existent variable' => [
                'config' => ['sourceField' => 'nonexistent'],
                'expectedException' => FieldMappingException::class,
                'expectedExceptionCode' => 1788341863,
            ],
            'invalid expression syntax' => [
                'config' => ['sourceExpression' => 'person.getPersonalData('],
                'expectedException' => FieldMappingException::class,
                'expectedExceptionCode' => 1788341861,
            ],
            'invalid expression' => [
                'config' => ['sourceExpression' => 'person.getSomething().getSomethingElse()'],
                'expectedException' => FieldMappingException::class,
                'expectedExceptionCode' => 1788341862,
            ],
        ];
    }

    /**
     * @param mixed[] $config
     * @param class-string<\Throwable> $expectedException
     */
    #[Test]
    #[DataProvider('applyFieldMappingThrowsExceptionDataProvider')]
    public function applyFieldMappingThrowsException(array $config, string $expectedException, int $expectedExceptionCode): void
    {
        $availableVariables = [
            'person' => new Person(
                id: 123,
                firstname: 'first name',
                surname: 'last name',
                gender: null,
                dateofbirth: '1990-01-01',
                allfirstnames: null,
                birthname: null,
                artistname: null,
                nameprefix: null,
                namesuffix: null,
                academicdegreesuffix: null,
                academicdegree: null,
                title: null,
                birthcity: null,
                country: null,
                personInfo: null,
                createdAt: null,
                updatedAt: null,
                fetchContactDetailsClosure: fn() => ContactDetailsCollection::fromArray([]),
                fetchPersonalDataClosure: fn() => new PersonalData(123, 'workplace', 'academic career', null, null, null, null, null),
                fetchPicturesClosure: fn(int $hisKey) => PersonPictureCollection::fromArray([]),
                fetchFunctionsClosure: fn() => PersonFunctionCollection::fromArray([]),
                fetchAccountsClosure: fn() => AccountCollection::fromArray([]),
                fetchAttributesClosure: fn() => PersonAttributeCollection::fromArray([]),
            ),
            'foo' => 'bar',
            'nested' => ['foo' => 'bar'],
        ];
        $this->expectException($expectedException);
        $this->expectExceptionCode($expectedExceptionCode);
        $subject = new FieldMapper();
        $subject->applyFieldMapping(FieldMapping::fromConfig($config, 'some_table', 'some_field'), $availableVariables);
    }

    /**
     * @return array<string, array{config: array<string, string>, expectedResult: string|null, expectedExceptionCode: int|null}>
     */
    public static function applyFieldMappingWithUnavailablePropertyDataProvider(): array
    {
        return [
            'field with unavailable property' => [
                'config' => ['sourceField' => 'orgUnit.parent'],
                'expectedResult' => null,
                'expectedExceptionCode' => 1797429304,
            ],
            'field with property of unavailable property' => [
                'config' => ['sourceField' => 'orgUnit.parent.displayText'],
                'expectedResult' => null,
                'expectedExceptionCode' => 1797429304,
            ],
            'field with nested unavailable property' => [
                'config' => ['sourceField' => 'personFunction.orgUnit.parent'],
                'expectedResult' => null,
                'expectedExceptionCode' => 1797429304,
            ],
            'expression with unavailable property' => [
                'config' => ['sourceExpression' => 'orgUnit?.parent?.displayText ?? "none"'],
                'expectedResult' => null,
                'expectedExceptionCode' => 1797429305,
            ],
            'field with available property of partial entity' => [
                'config' => ['sourceField' => 'orgUnit.displayText'],
                'expectedResult' => 'Institute',
                'expectedExceptionCode' => null,
            ],
            'field with available parent' => [
                'config' => ['sourceField' => 'completeUnit.parent.displayText'],
                'expectedResult' => 'University',
                'expectedExceptionCode' => null,
            ],
            'expression with available parent' => [
                'config' => ['sourceExpression' => 'completeUnit.parent.displayText'],
                'expectedResult' => 'University',
                'expectedExceptionCode' => null,
            ],
            'expression with property of the same name on another object' => [
                'config' => ['sourceExpression' => 'completeUnit.parent.parent ?? "none"'],
                'expectedResult' => 'none',
                'expectedExceptionCode' => null,
            ],
        ];
    }

    /**
     * @param array<string, string> $config
     */
    #[Test]
    #[DataProvider('applyFieldMappingWithUnavailablePropertyDataProvider')]
    public function applyFieldMappingWithUnavailableProperty(array $config, ?string $expectedResult, ?int $expectedExceptionCode): void
    {
        $university = new OrgUnit(1, 'University', '', '', '', null, null, null);
        $institute = new OrgUnit(20, 'Institute', '', '', '', null, null, null, parentUnavailable: true);
        $availableVariables = [
            'orgUnit' => $institute,
            'completeUnit' => new OrgUnit(10, 'Faculty', '', '', '', $university, null, null),
            'personFunction' => new PersonFunction(
                id: 789,
                orgUnit: $institute,
                type: null,
                room: null,
                postAddress: null,
                emailAddresses: EmailAddressCollection::fromArray([]),
                phoneNumbers: PhoneNumberCollection::fromArray([]),
                hyperlinks: HyperlinkCollection::fromArray([]),
                messengers: MessengerCollection::fromArray([]),
                validFrom: null,
                validTo: null,
            ),
        ];
        if ($expectedExceptionCode !== null) {
            $this->expectException(IncompleteResponseException::class);
            $this->expectExceptionCode($expectedExceptionCode);
        }
        $subject = new FieldMapper();
        $this->assertSame($expectedResult, $subject->applyFieldMapping(FieldMapping::fromConfig($config, 'some_table', 'some_field'), $availableVariables));
    }
}
