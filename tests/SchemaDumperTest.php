<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Generator\Generator;
use Doctrine\Migrations\Generator\SqlGenerator;
use Doctrine\Migrations\SchemaDumper;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function method_exists;

#[AllowMockObjectsWithoutExpectations]
class SchemaDumperTest extends TestCase
{
    /** @var AbstractPlatform&MockObject */
    private AbstractPlatform $platform;

    /** @var AbstractSchemaManager<AbstractPlatform>&MockObject */
    private AbstractSchemaManager $schemaManager;

    /** @var Generator&MockObject */
    private Generator $migrationGenerator;

    /** @var SqlGenerator&MockObject */
    private SqlGenerator $migrationSqlGenerator;

    private SchemaDumper $schemaDumper;

    public function testDumpNoTablesException(): void
    {
        $schema = $this->createMock(Schema::class);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $schema->expects(self::once())
            ->method('getTables')
            ->willReturn([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Your database schema does not contain any tables.');

        $this->schemaDumper->dump('Foo\\1234');
    }

    public function testDump(): void
    {
        $table = new Table('test');

        $schema = $this->createMock(Schema::class);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $schema->expects(self::once())
            ->method('getTables')
            ->willReturn([$table]);

        $this->platform->expects(self::once())
            ->method('getCreateTablesSQL')
            ->with([$table])
            ->willReturn(['CREATE TABLE test']);

        $this->platform->expects(self::once())
            ->method('getDropTablesSQL')
            ->with([$table])
            ->willReturn(['DROP TABLE test']);

        $this->migrationSqlGenerator->expects(self::exactly(2))
            ->method('generate')
            ->with(self::logicalOr(
                self::equalTo(['CREATE TABLE test']),
                self::equalTo(['DROP TABLE test']),
            ))
            ->willReturnOnConsecutiveCalls('up', 'down');

        $this->migrationGenerator->expects(self::once())
            ->method('generateMigration')
            ->with('Foo\\1234', 'up', 'down')
            ->willReturn('/path/to/migration.php');

        self::assertSame('/path/to/migration.php', $this->schemaDumper->dump('Foo\\1234'));
    }

    public function testForeignKeysAreCreatedAfterAllTables(): void
    {
        $schema = new Schema([
            $this->createTableWithForeignKey('author', 'favorite_book_id', 'book'),
            $this->createTableWithForeignKey('book', 'author_id', 'author'),
        ]);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $this->migrationGenerator->expects(self::once())
            ->method('generateMigration')
            ->with(
                'Foo\\1234',
                self::matchesRegularExpression(
                    '/CREATE TABLE author .*CREATE TABLE book .*ALTER TABLE author ADD .*ALTER TABLE book ADD /s',
                ),
                self::matchesRegularExpression(
                    '/ALTER TABLE author DROP .*ALTER TABLE book DROP .*DROP TABLE author.*DROP TABLE book/s',
                ),
            )
            ->willReturn('/path/to/migration.php');

        $platform     = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '16'])
            ->getDatabasePlatform();
        $schemaDumper = new SchemaDumper(
            $platform,
            $this->schemaManager,
            $this->migrationGenerator,
            new SqlGenerator(new Configuration(), $platform),
        );

        self::assertSame('/path/to/migration.php', $schemaDumper->dump('Foo\\1234'));
    }

    public function testExcludedTableIsNotInTheDump(): void
    {
        $table = new Table('skipped_table_name');

        $schema = $this->createMock(Schema::class);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $schema->expects(self::once())
            ->method('getTables')
            ->willReturn([$table]);

        $this->platform->expects(self::once())
            ->method('getCreateTablesSQL')
            ->with([])
            ->willReturn([]);

        $this->platform->expects(self::never())
            ->method('getDropTablesSQL');

        $this->migrationGenerator->expects(self::never())
            ->method('generateMigration');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Your database schema does not contain any tables.');

        $this->schemaDumper->dump('Foo\\1234');
    }

    public function testRegexErrorsAreConvertedToExceptions(): void
    {
        $table = new Table('other_skipped_table_name');

        $schema = $this->createMock(Schema::class);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $schema->expects(self::once())
            ->method('getTables')
            ->willReturn([$table]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Internal PCRE error/');

        $this->schemaDumper->dump('Foo\\1234', ['invalid regex']);
    }

    public function testExcludedTableViaParamIsNotInTheDump(): void
    {
        $table = new Table('other_skipped_table_name');

        $schema = $this->createMock(Schema::class);

        $this->schemaManager->expects(self::once())
            ->method('introspectSchema')
            ->willReturn($schema);

        $schema->expects(self::once())
            ->method('getTables')
            ->willReturn([$table]);

        $this->platform->expects(self::once())
            ->method('getCreateTablesSQL')
            ->with([])
            ->willReturn([]);

        $this->platform->expects(self::never())
            ->method('getDropTablesSQL');

        $this->migrationGenerator->expects(self::never())
            ->method('generateMigration');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Your database schema does not contain any tables.');

        $this->schemaDumper->dump('Foo\\1234', ['/other_skipped_table_name/']);
    }

    protected function setUp(): void
    {
        $this->platform              = $this->createMock(AbstractPlatform::class);
        $this->schemaManager         = $this->createMock(AbstractSchemaManager::class);
        $this->migrationGenerator    = $this->createMock(Generator::class);
        $this->migrationSqlGenerator = $this->createMock(SqlGenerator::class);

        $this->schemaDumper = new SchemaDumper(
            $this->platform,
            $this->schemaManager,
            $this->migrationGenerator,
            $this->migrationSqlGenerator,
            ['/skipped_table_name/'],
        );
    }

    /** @param non-empty-string $columnName */
    private function createTableWithForeignKey(string $name, string $columnName, string $foreignTableName): Table
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists(Column::class, 'editor')) {
            $column = Column::editor()
                ->setName(UnqualifiedName::unquoted($columnName))
                ->setTypeName(Types::INTEGER)
                ->create();
        } else {
            // @phpstan-ignore staticMethod.deprecated
            $column = new Column($columnName, Type::getType(Types::INTEGER));
        }

        return new Table($name, [$column], [], [], [
            new ForeignKeyConstraint([$columnName], $foreignTableName, ['id'], 'fk_' . $name),
        ]);
    }
}
