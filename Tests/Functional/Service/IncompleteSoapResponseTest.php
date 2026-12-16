<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\Service;

use FGTCLB\HisClient\KeyvalueService;
use FGTCLB\HisClient\OrgUnitService;
use FGTCLB\HisClient\PersonAddressService;
use FGTCLB\HisClient\PersonOrgunitService;
use FGTCLB\HisClient\PersonService;
use FGTCLB\HisClientFacade\Exception\Exception;
use FGTCLB\HisClientFacade\Model\EntityInterface;
use FGTCLB\HisClientFacade\Model\OrgUnit;
use FGTCLB\HisClientFacade\Model\Person;
use FGTCLB\HisClientFacade\Model\PersonFunction;
use FGTCLB\HisClientFacade\Repository\AcademicDegreeRepository;
use FGTCLB\HisClientFacade\Repository\ContactDetailsRepository;
use FGTCLB\HisClientFacade\Repository\OrgUnitRepository;
use FGTCLB\HisClientFacade\Repository\PersonFunctionRepository;
use FGTCLB\HisConnector\Configuration\DataSource;
use FGTCLB\HisConnector\Configuration\SyncConfiguration;
use FGTCLB\HisConnector\EventListener\RemoveDeletedRecordsEventListener;
use FGTCLB\HisConnector\Exception\FieldMappingException;
use FGTCLB\HisConnector\Service\DataFetcher;
use FGTCLB\HisConnector\Service\DataSynchronizer;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Log\Logger;

/**
 * HIS answers with a SOAP fault instead of the data, if it cannot send a null
 * value in an element the WSDL declares as required. The import has to go on
 * with the available data, retain existing data and skip the cleanup.
 */
final class IncompleteSoapResponseTest extends AbstractHisConnectorTestCase
{
    protected array $testExtensionsToLoad = [
        'fgtclb/his-connector',
        'typo3conf/ext/his_connector/Tests/Functional/DependencyInjection/Fixtures/Extensions/test_soap_client',
        'typo3conf/ext/his_connector/Tests/Functional/Service/Fixtures/Extensions/test_synchronizer',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/base.csv');
        $this->setUpBackendUser(1);
    }

    /**
     * A left out field that is not a relation does not affect the sync strategy,
     * as no related records are missing from the import.
     */
    #[Test]
    public function unavailableAcademicDegreesRetainExistingValueAndImportOtherPersons(): void
    {
        $catalogueRequests = [];
        $this->useSoapResponses([
            'readPerson' => static fn(PersonService\Struct\ReadPerson $request) => new PersonService\Struct\ReadPersonResponse(
                new PersonService\Struct\PersonExisting($request->getId(), 'Updated', academicdegreeId: 5)
            ),
            'readAllAcademicDegrees' => static function (PersonService\Struct\ReadAllAcademicDegrees $request) use (&$catalogueRequests) {
                $catalogueRequests[] = $request->getLanguage();
                if ($request->getLanguage() === 'de') {
                    throw new \SoapFault('Server', 'Null value not allowed in response element: uniquename');
                }
                $degree = new PersonService\Struct\AcademicDegree();
                $degree->setId(5);
                $degree->setUniquename('Dr.');
                return new PersonService\Struct\ReadAllAcademicDegreesResponse(new PersonService\Struct\AcademicDegreesType([$degree]));
            },
        ]);
        $config = $this->personConfiguration([
            'first_name' => ['sourceField' => 'person.firstname'],
            'title' => ['sourceField' => 'person.academicdegree.uniquename', 'fallbackValue' => 'unknown'],
        ]);

        $this->synchronize($config, ['findByIdForLanguage(456, "de")', 'findByIdForLanguage(457, "de")', 'findByIdForLanguage(458, "en")']);

        // The failed catalogue is requested once for all persons of its language
        $this->assertSame(['de', 'en'], $catalogueRequests);
        $this->assertCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/academic_degree_expected.csv');
    }

    #[Test]
    public function unavailableAddressesRetainExistingContactDetailsAndImportOtherPersons(): void
    {
        $addressRequests = [];
        $this->useSoapResponses([
            'readPerson' => static fn(PersonService\Struct\ReadPerson $request) => new PersonService\Struct\ReadPersonResponse(
                new PersonService\Struct\PersonExisting($request->getId(), 'Updated')
            ),
            'readAddresses202506' => static function (PersonAddressService\Struct\ReadAddresses202506 $request) use (&$addressRequests) {
                $addressRequests[] = $request->getPersonId();
                if ($request->getPersonId() === 456) {
                    throw new \SoapFault('Server', 'Null value not allowed in response element: street.');
                }
                $email = new PersonAddressService\Struct\EmailMeta202506(new PersonAddressService\Struct\Email202506(emailValue: 'new@example.org'));
                $email->setAddressId(16);
                return new PersonAddressService\Struct\ReadAddresses202506Response(new PersonAddressService\Struct\PersonAddressesByNotifications202506Type([
                    new PersonAddressService\Struct\PersonAddressesByNotification202506('work', emails202506: new PersonAddressService\Struct\Emails202506Type([$email])),
                ]));
            },
        ]);
        $config = $this->personConfiguration([
            'first_name' => ['sourceField' => 'person.firstname'],
            'email' => ['sourceExpression' => 'person.getContactDetails().first()?.emailAddresses.first()?.email', 'fallbackValue' => 'empty@example.org'],
            'telephone' => ['sourceField' => 'person.contactDetails.first.phoneNumbers.first.phoneNumber', 'fallbackValue' => 'none'],
        ]);

        $this->synchronize($config, ['findByIdForLanguage(456, "de")', 'findByIdForLanguage(457, "de")']);

        // All fields of a person use the same response, including a failed one
        $this->assertSame([456, 457], $addressRequests);
        $this->assertCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/contact_details_expected.csv');
    }

    /**
     * The first and last affiliation are unknown if any affiliation is
     * unavailable, so a mapping using them must not use another one instead.
     */
    #[Test]
    public function unavailableAffiliationRetainsExistingRelationAndImportsOtherAffiliations(): void
    {
        $affiliationRequests = 0;
        $details = new PersonOrgunitService\Struct\Affiliation60(new PersonOrgunitService\Struct\EaddressesType_1());
        $details->setId(790);
        $details->setAffiliationTypeId(1);
        $details->setOrgunitLid(10);
        $details->setValidFrom('1900-01-01');
        $details->setValidTo('2100-12-31');
        $this->useSoapResponses([
            'readPerson' => static fn() => new PersonService\Struct\ReadPersonResponse(new PersonService\Struct\PersonExisting(456)),
            'searchAffiliationsForPerson' => static function () use (&$affiliationRequests) {
                ++$affiliationRequests;
                return new PersonOrgunitService\Struct\SearchAffiliationsForPersonResponse(new PersonOrgunitService\Struct\AffiliationsType([
                    new PersonOrgunitService\Struct\Affiliation(789, 1, 10, 456, '1900-01-01', '2100-12-31'),
                    new PersonOrgunitService\Struct\Affiliation(790, 1, 10, 456, '1900-01-01', '2100-12-31'),
                ]));
            },
            'readAffiliation' => static fn(PersonOrgunitService\Struct\ReadAffiliation $request) => $request->getAffiliationId() === 789
                ? throw new \SoapFault('Server', 'Null value not allowed in response element: eaddress')
                : new PersonOrgunitService\Struct\ReadAffiliationResponse($details),
            'getAll' => static fn() => new KeyvalueService\Struct\GetAllResponse(new KeyvalueService\Struct\ValuesType()),
            'getOrgunitWithChildren' => static fn() => new OrgUnitService\Struct\GetOrgunitWithChildrenResponse(new OrgUnitService\Struct\OrgUnit(2, 'Faculty', lid: 10)),
        ]);
        $config = $this->personConfiguration([
            'usergroup' => ['sourceField' => 'person.functions'],
            // As in the bundled fe_users.yaml
            'company' => ['sourceExpression' => 'person.getFunctions().first()?.postAddress?.company ?? person.getFunctions().first()?.orgUnit?.displayText'],
        ]);

        $this->synchronize($config, ['findByIdForLanguage(456, "de")']);

        // All fields of a person use the same affiliations
        $this->assertSame(1, $affiliationRequests);
        $this->assertCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/affiliation_expected.csv');
    }

    #[Test]
    public function unavailableParentOrgUnitRetainsExistingParentRelation(): void
    {
        $this->useSoapResponses([
            'getOrgunitWithChildren' => static fn() => new OrgUnitService\Struct\GetOrgunitWithChildrenResponse(
                new OrgUnitService\Struct\OrgUnit(2, 'Faculty', lid: 10, parentId: 1)
            ),
            'getOrgunitLid' => static fn() => throw new \SoapFault('Server', 'Null value not allowed in response element: lid'),
        ]);
        $config = SyncConfiguration::fromConfig([
            'source' => ['repository' => 'orgUnitRepository', 'fetch' => 'findByLonglivingId(10)'],
            'storagePage' => 1,
            'syncStrategy' => 'removeDeleted',
            'mapping' => [
                ['entityClassName' => OrgUnit::class, 'tableName' => 'fe_groups', 'fields' => [
                    'title' => ['sourceField' => 'orgUnit.displayText'],
                    'subgroup' => ['sourceField' => 'orgUnit.parent'],
                ]],
            ],
        ]);

        $this->synchronize($config, ['findByLonglivingId(10)']);

        $this->assertCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/org_unit_parent_expected.csv');
    }

    #[Test]
    public function completeImportAppliesSyncStrategy(): void
    {
        $this->useSoapResponses([
            'readPerson' => static fn(PersonService\Struct\ReadPerson $request) => new PersonService\Struct\ReadPersonResponse(
                new PersonService\Struct\PersonExisting($request->getId(), 'Updated', academicdegreeId: 5)
            ),
            'readAllAcademicDegrees' => static function () {
                $degree = new PersonService\Struct\AcademicDegree();
                $degree->setId(5);
                $degree->setUniquename('Dr.');
                return new PersonService\Struct\ReadAllAcademicDegreesResponse(new PersonService\Struct\AcademicDegreesType([$degree]));
            },
        ]);
        $config = $this->personConfiguration([
            'first_name' => ['sourceField' => 'person.firstname'],
            'title' => ['sourceField' => 'person.academicdegree.uniquename', 'fallbackValue' => 'unknown'],
        ]);

        $this->synchronize($config, ['findByIdForLanguage(456, "de")']);

        $this->assertCSVDataSet(__DIR__ . '/Fixtures/IncompleteSoapResponse/complete_expected.csv');
    }

    #[Test]
    public function parentOrgUnitIsOnlyUnavailableIfHisFailedToSendIt(): void
    {
        $this->useSoapResponses([
            'getOrgunitWithChildren' => static fn(OrgUnitService\Struct\GetOrgunitWithChildren $request) => new OrgUnitService\Struct\GetOrgunitWithChildrenResponse(match ($request->getLid()) {
                10 => new OrgUnitService\Struct\OrgUnit(2, 'Faculty', lid: 10, parentId: 1),
                20 => new OrgUnitService\Struct\OrgUnit(4, 'Institute', lid: 20, parentId: 3),
                // The parent of "Institute" does not exist
                default => null,
            }),
            'getOrgunitLid' => static fn(OrgUnitService\Struct\GetOrgunitLid $request) => $request->getId() === 1
                ? throw new \SoapFault('Server', 'Null value not allowed in response element: lid')
                : new OrgUnitService\Struct\GetOrgunitLidResponse(30),
        ]);
        $repository = $this->get(OrgUnitRepository::class);

        $faculty = $repository->findByLonglivingId(10);
        $this->assertNotNull($faculty);
        $this->assertNull($faculty->parent);
        $this->assertSame(['parent'], $faculty->getUnavailableProperties());

        $institute = $repository->findByLonglivingId(20);
        $this->assertNotNull($institute);
        $this->assertNull($institute->parent);
        $this->assertSame([], $institute->getUnavailableProperties());

        $this->assertNull($repository->findById(1));
    }

    #[Test]
    public function unrelatedSoapFaultIsStillReported(): void
    {
        $fault = new \SoapFault('Server', 'Null value not allowed in response element: postcode');
        $this->useSoapResponses([
            'readPerson' => static fn() => new PersonService\Struct\ReadPersonResponse(new PersonService\Struct\PersonExisting(456)),
            'readAddresses202506' => static fn() => throw $fault,
        ]);
        $config = $this->personConfiguration(['email' => ['sourceExpression' => 'person.getContactDetails().first()?.emailAddresses.first()?.email']]);

        try {
            $this->synchronize($config, ['findByIdForLanguage(456, "de")']);
            $this->fail('Expected the address error to propagate.');
        } catch (FieldMappingException $exception) {
            $previous = $exception->getPrevious();
            $this->assertInstanceOf(Exception::class, $previous);
            $this->assertSame(1785244137, $previous->getCode());
            $this->assertSame($fault, $previous->getPrevious());
        }
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function loggingServiceDataProvider(): array
    {
        return [
            'academic degrees' => [AcademicDegreeRepository::class],
            'contact details' => [ContactDetailsRepository::class],
            'org units' => [OrgUnitRepository::class],
            'person functions' => [PersonFunctionRepository::class],
            'cleanup' => [RemoveDeletedRecordsEventListener::class],
        ];
    }

    /**
     * Skipped responses and cleanups are only traceable if they are logged.
     *
     * @param class-string $className
     */
    #[Test]
    #[DataProvider('loggingServiceDataProvider')]
    public function loggerIsInjected(string $className): void
    {
        $logger = (new \ReflectionProperty($className, 'logger'))->getValue($this->get($className));
        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $this->assertInstanceOf(Logger::class, $logger);
    }

    /**
     * Replaces the SOAP client of all services used by the tests with one that
     * answers the given operations and fails for all others.
     *
     * @param array<string, \Closure> $responses Responses by SOAP operation
     */
    private function useSoapResponses(array $responses): void
    {
        $client = $this->createStub(\SoapClient::class);
        $client->method('__soapCall')->willReturnCallback(
            static fn(string $operation, array $arguments): object => isset($responses[$operation])
                ? $responses[$operation](...$arguments)
                : throw new \LogicException(sprintf('Unexpected SOAP operation "%s".', $operation), 1797429310),
        );
        $this->get(PersonService\Service\Service::class)->setSoapClient($client);
        $this->get(PersonAddressService\Service\Service::class)->setSoapClient($client);
        $this->get(PersonOrgunitService\Service\Service::class)->setSoapClient($client);
        $this->get(KeyvalueService\Service\Service::class)->setSoapClient($client);
        $this->get(OrgUnitService\Service\Service::class)->setSoapClient($client);
    }

    /**
     * @param array<string, array<string, string>> $fields
     */
    private function personConfiguration(array $fields): SyncConfiguration
    {
        return SyncConfiguration::fromConfig([
            'source' => ['repository' => 'personRepository', 'fetch' => 'findByIdForLanguage(456, "de")'],
            'storagePage' => 1,
            'syncStrategy' => 'removeDeleted',
            'mapping' => [
                ['entityClassName' => Person::class, 'tableName' => 'fe_users', 'fields' => $fields],
                ['entityClassName' => PersonFunction::class, 'tableName' => 'fe_groups', 'fields' => [
                    'title' => ['sourceField' => 'personFunction.orgUnit.displayText'],
                ]],
            ],
        ]);
    }

    /**
     * Fetches and synchronizes the entities as one run, like the sync command.
     *
     * @param list<string> $fetchExpressions
     */
    private function synchronize(SyncConfiguration $config, array $fetchExpressions): void
    {
        $synchronizer = $this->get(DataSynchronizer::class);
        $records = [];
        foreach ($fetchExpressions as $fetchExpression) {
            $entity = $this->get(DataFetcher::class)->fetchSource(DataSource::fromConfig([
                'repository' => $config->source->repository,
                'fetch' => $fetchExpression,
            ]));
            $this->assertInstanceOf(EntityInterface::class, $entity);
            $records = [...$records, ...$synchronizer->processEntity($entity, $config)];
        }
        $synchronizer->performPostProcessing($records, $config);
    }
}
