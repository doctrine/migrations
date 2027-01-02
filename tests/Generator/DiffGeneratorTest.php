<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Generator;

use Doctrine\DBAL\Configuration as DBALConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaDiff;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Generator\DiffGenerator;
use Doctrine\Migrations\Generator\Generator;
use Doctrine\Migrations\Generator\SqlGenerator;
use Doctrine\Migrations\Provider\SchemaProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_values;
use function implode;
use function method_exists;
use function preg_match;

#[AllowMockObjectsWithoutExpectations]
class DiffGeneratorTest extends TestCase
{
    private DBALConfiguration&MockObject $dbalConfiguration;

    /** @var AbstractSchemaManager<AbstractPlatform>&MockObject */
    private AbstractSchemaManager&MockObject $schemaManager;

    private SchemaProvider&MockObject $schemaProvider;
    private AbstractPlatform&Stub $platform;
    private Generator&MockObject $migrationGenerator;
    private SqlGenerator&MockObject $migrationSqlGenerator;
    private DiffGenerator $migrationDiffGenerator;
    private SchemaProvider&MockObject $emptySchemaProvider;

    public function testGenerate(): void
    {
        $table1 = new Table('schema.table_name1');
        $table2 = new Table('schema.table_name2');
        $table3 = new Table('schema.table_name3');

        // @phpstan-ignore function.alreadyNarrowedType
        if (method_exists(Schema::class, 'editor')) {
            $fromSchema = Schema::editor()->create();
            $toSchema   = Schema::editor()
                ->setTables($table1, $table2, $table3)
                ->create();
        } else {
            $fromSchema = $this->createMock(Schema::class);
            $toSchema   = $this->createMock(Schema::class);

            $toSchema->expects(self::once())
                ->method('getTables')
                ->willReturn([$table1, $table2, $table3]);

            $toSchema->expects(self::exactly(2))
                ->method('dropTable')
                ->willReturnSelf();
        }

        $this->dbalConfiguration->expects(self::once())
            ->method('setSchemaAssetsFilter');

        $this->dbalConfiguration->expects(self::once())
            ->method('getSchemaAssetsFilter')
            ->willReturn(
                static fn ($name): bool => $name === 'schema.table_name1',
            );

        $this->emptySchemaProvider->expects(self::never())
            ->method('createSchema');

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($fromSchema);

        $this->schemaProvider->expects(self::once())
            ->method('createSchema')
            ->willReturn($toSchema);

        $schemaDiff = self::createStub(SchemaDiff::class);

        $this->platform->method('getAlterSchemaSQL')->willReturnCallback(static function (): array {
            static $i = 0;
            if ($i++ === 0) {
                return ['UPDATE table SET value = 2'];
            }

            return ['UPDATE table SET value = 1'];
        });

        $comparator = $this->mockComparator($schemaDiff);

        $this->schemaManager->expects(self::once())
            ->method('createComparator')
            ->willReturn($comparator);

        $this->migrationSqlGenerator->expects(self::exactly(2))
            ->method('generate')
            ->with(self::logicalOr(
                self::equalTo(['UPDATE table SET value = 2']),
                self::equalTo(['UPDATE table SET value = 1']),
            ), true, false, 80)
            ->willReturnOnConsecutiveCalls('test1', 'test2');

        $this->migrationGenerator->expects(self::once())
            ->method('generateMigration')
            ->with('1234', 'test1', 'test2')
            ->willReturn('path');

        self::assertSame('path', $this->migrationDiffGenerator->generate(
            '1234',
            '/table_name1/',
            true,
            false,
            80,
        ));
    }

    public function testGenerateFromEmptySchema(): void
    {
        $emptySchema = $this->createMock(Schema::class);
        $toSchema    = $this->createMock(Schema::class);

        $this->dbalConfiguration->expects(self::never())
            ->method('setSchemaAssetsFilter');

        $this->dbalConfiguration->expects(self::once())
            ->method('getSchemaAssetsFilter')
            ->willReturn(static fn () => true);

        $toSchema->method('getTables')
            ->willReturn([new Table('table_name')]);

        $this->emptySchemaProvider->expects(self::once())
            ->method('createSchema')
            ->willReturn($emptySchema);

        $this->schemaManager->expects(self::never())
            ->method('introspectSchema');

        $this->schemaProvider->expects(self::once())
            ->method('createSchema')
            ->willReturn($toSchema);

        $toSchema->expects(self::never())
            ->method('dropTable');

        $schemaDiff = self::createStub(SchemaDiff::class);
        $this->platform->method('getAlterSchemaSQL')->willReturnCallback(static function (): array {
            static $i = 0;
            if ($i++ === 0) {
                return ['CREATE TABLE table_name'];
            }

            return ['DROP TABLE table_name'];
        });

        // regular mocks cannot be used here, because the method is static
        $comparator = $this->mockComparator($schemaDiff);

        $this->schemaManager->expects(self::once())
            ->method('createComparator')
            ->willReturn($comparator);

        $this->migrationSqlGenerator->expects(self::exactly(2))
            ->method('generate')
            ->with(self::logicalOr(
                self::equalTo(['CREATE TABLE table_name']),
                self::equalTo(['DROP TABLE table_name']),
            ), false, false, 120, true)
            ->willReturnOnConsecutiveCalls('test up', 'test down');

        $this->migrationGenerator->expects(self::once())
            ->method('generateMigration')
            ->with('2345', 'test up', 'test down')
            ->willReturn('path2');

        self::assertSame('path2', $this->migrationDiffGenerator->generate('2345', null, false, false, 120, true, true));
    }

    public function testGenerateAppliesFilterOnMappedSchema(): void
    {
        // a standard Regex SchemaAssetsFilter already registered on the DBAL
        $dbalSchemaAssetsFilter = static function ($assetName): bool {
            return (bool) preg_match('~^some_schema~', $assetName);
        };

        $fromSchema = new Schema();

        $toTable1 = new Table('some_schema.table1');
        $toTable2 = new Table('some_schema.table2');
        $toSchema = new Schema([$toTable1, $toTable2]);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($fromSchema);

        $this->schemaProvider->expects(self::once())
            ->method('createSchema')
            ->willReturn($toSchema);

        $this->dbalConfiguration->expects(self::once())
            ->method('getSchemaAssetsFilter')
            ->willReturn($dbalSchemaAssetsFilter);

        $schemaDiff = self::createStub(SchemaDiff::class);
        $comparator = $this->mockComparator($schemaDiff);

        $this->schemaManager->expects(self::once())
            ->method('createComparator')
            ->willReturn($comparator);

        $this->migrationSqlGenerator->expects(self::exactly(2))
            ->method('generate')
            ->willReturnOnConsecutiveCalls('up', 'down');

        $this->migrationDiffGenerator->generate('Version1234', null);

        $filteredTableNames = array_map(
            /** @phpstan-ignore instanceof.alwaysTrue */
            static fn (Table $table) => $table instanceof NamedObject ?
            $table->getObjectName()->toString() :
            $table->getName(),
            $toSchema->getTables(),
        );

        self::assertSame(['some_schema.table1', 'some_schema.table2'], array_values($filteredTableNames));
    }

    public function testGenerateNamesForeignKeys(): void
    {
        // @phpstan-ignore function.alreadyNarrowedType
        if (! method_exists(Schema::class, 'editor')) {
            self::markTestSkipped('Unnamed foreign keys require doctrine/dbal 4.5 or newer.');
        }

        $profile = Table::editor()
            ->setUnquotedName('profile')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->create(),
            )
            ->create();

        $message = Table::editor()
            ->setUnquotedName('message')
            ->setColumns(
                Column::editor()->setUnquotedName('sender_id')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('recipient_id')->setTypeName(Types::INTEGER)->create(),
            )
            ->create();

        $foreignKey = ForeignKeyConstraint::editor()
            ->setUnquotedReferencedTableName('profile')
            ->setUnquotedReferencedColumnNames('id');

        $this->dbalConfiguration->method('getSchemaAssetsFilter')
            ->willReturn(static fn (): bool => true);

        $this->schemaManager->method('introspectSchema')
            ->willReturn(Schema::editor()->setTables($profile, $message)->create());

        $this->schemaProvider->method('createSchema')
            ->willReturn(Schema::editor()->setTables(
                $profile,
                $message->edit()
                    ->setForeignKeyConstraints(
                        $foreignKey->setUnquotedReferencingColumnNames('sender_id')->create(),
                        $foreignKey->setUnquotedReferencingColumnNames('recipient_id')
                            ->setUnquotedName('fk_recipient')
                            ->create(),
                    )
                    ->create(),
            )->create());

        $platform = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'])
            ->getDatabasePlatform();

        $this->schemaManager->method('createComparator')
            ->willReturn(new Comparator($platform, (new ComparatorConfig())->withReportModifiedIndexes(false)));

        $this->migrationSqlGenerator->method('generate')
            ->willReturnCallback(static fn (array $sql): string => implode("\n", $sql));

        $this->migrationGenerator->expects(self::once())
            ->method('generateMigration')
            ->with(
                'Version1234',
                self::logicalAnd(
                    self::stringContains('ALTER TABLE message ADD CONSTRAINT FK_B6BD307FF624B39D FOREIGN KEY (sender_id)'),
                    self::stringContains('ALTER TABLE message ADD CONSTRAINT fk_recipient FOREIGN KEY (recipient_id)'),
                ),
                self::logicalAnd(
                    self::stringContains('ALTER TABLE message DROP FOREIGN KEY FK_B6BD307FF624B39D'),
                    self::stringContains('ALTER TABLE message DROP FOREIGN KEY fk_recipient'),
                ),
            )
            ->willReturn('path');

        $diffGenerator = new DiffGenerator(
            $this->dbalConfiguration,
            $this->schemaManager,
            $this->schemaProvider,
            $platform,
            $this->migrationGenerator,
            $this->migrationSqlGenerator,
            $this->emptySchemaProvider,
        );

        self::assertSame('path', $diffGenerator->generate('Version1234', null));
    }

    protected function setUp(): void
    {
        $this->dbalConfiguration      = $this->createMock(DBALConfiguration::class);
        $this->schemaManager          = $this->createMock(AbstractSchemaManager::class);
        $this->schemaProvider         = $this->createMock(SchemaProvider::class);
        $this->platform               = self::createStub(AbstractPlatform::class);
        $this->migrationGenerator     = $this->createMock(Generator::class);
        $this->migrationSqlGenerator  = $this->createMock(SqlGenerator::class);
        $this->emptySchemaProvider    = $this->createMock(SchemaProvider::class);
        $this->migrationDiffGenerator = new DiffGenerator(
            $this->dbalConfiguration,
            $this->schemaManager,
            $this->schemaProvider,
            $this->platform,
            $this->migrationGenerator,
            $this->migrationSqlGenerator,
            $this->emptySchemaProvider,
        );
    }

    private function mockComparator(SchemaDiff $schemaDiff): Comparator
    {
        $comparator = new class (self::createStub(AbstractPlatform::class)) extends Comparator {
            public static SchemaDiff $schemaDiff;

            public function compareSchemas(Schema $oldSchema, Schema $newSchema): SchemaDiff
            {
                return self::$schemaDiff;
            }
        };

        $comparator::$schemaDiff = $schemaDiff;

        return $comparator;
    }
}
