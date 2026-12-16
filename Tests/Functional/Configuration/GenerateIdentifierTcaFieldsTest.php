<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\Configuration;

use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

final class GenerateIdentifierTcaFieldsTest extends AbstractHisConnectorTestCase
{
    protected array $testExtensionsToLoad = [
        'fgtclb/his-connector',
        'typo3conf/ext/his_connector/Tests/Functional/Configuration/Fixtures/Extensions/test_configuration_registry',
    ];

    protected bool $initializeDatabase = false;

    #[Test]
    public function identifierTcaFieldIsCreated(): void
    {
        /** @var TcaSchemaFactory */
        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $feUsersSchema = $tcaSchemaFactory->get('fe_users');
        $this->assertTrue($feUsersSchema->hasField('hisconnector_identifier'));
    }

    #[Test]
    public function identifierTcaFieldIsNotCreatedIfFieldIsSpecified(): void
    {
        /** @var TcaSchemaFactory */
        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $beUsersSchema = $tcaSchemaFactory->get('be_users');
        $this->assertFalse($beUsersSchema->hasField('hisconnector_identifier'));
    }

    #[Test]
    public function identifierTcaFieldIsCreatedForFileMetadata(): void
    {
        /** @var TcaSchemaFactory */
        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $this->assertTrue($tcaSchemaFactory->get('sys_file_metadata')->hasField('hisconnector_identifier'));
    }

    /**
     * @return array<string, array{table: string}>
     */
    public static function identifierTcaFieldDoesNotCreateTcaForMissingTableDataProvider(): array
    {
        return [
            'bundled tt_address sample mapping' => [
                'table' => 'tt_address',
            ],
            'mapping with unknown table' => [
                'table' => 'tx_hisconnector_missing_table',
            ],
        ];
    }

    /**
     * The schema migrator creates a database table for every TCA entry, so a
     * mapping for a table without TCA must not create one.
     */
    #[Test]
    #[DataProvider('identifierTcaFieldDoesNotCreateTcaForMissingTableDataProvider')]
    public function identifierTcaFieldDoesNotCreateTcaForMissingTable(string $table): void
    {
        $this->assertArrayNotHasKey($table, $GLOBALS['TCA']);
        /** @var TcaSchemaFactory */
        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $this->assertFalse($tcaSchemaFactory->has($table));
    }
}
