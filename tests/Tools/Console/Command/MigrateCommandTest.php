<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Tools\Console\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DbalMigrator;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\FilesystemMigrationsRepository;
use Doctrine\Migrations\Finder\Finder;
use Doctrine\Migrations\Metadata\MigrationPlanList;
use Doctrine\Migrations\Metadata\Storage\MetadataStorage;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorage;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\MigrationsRepository;
use Doctrine\Migrations\Migrator;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\QueryWriter;
use Doctrine\Migrations\Tests\Helper;
use Doctrine\Migrations\Tests\MigrationTestCase;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\Migrations\Tools\Console\InvalidAllOrNothingConfiguration;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\MigrationFactory;
use Doctrine\Migrations\Version\Version;
use Generator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Suggestion;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function class_exists;
use function getcwd;
use function in_array;
use function method_exists;
use function sprintf;
use function trim;

#[AllowMockObjectsWithoutExpectations]
class MigrateCommandTest extends MigrationTestCase
{
    use VerifyDeprecations;

    private DependencyFactory $dependencyFactory;
    private Configuration $configuration;
    private MigrateCommand $migrateCommand;
    private CommandTester $migrateCommandTester;
    private MetadataStorage $storage;
    private QueryWriter&MockObject $queryWriter;
    private MigrationsRepository $migrationRepository;
    private Connection $connection;
    private TableMetadataStorageConfiguration $metadataConfiguration;

    public function testTargetUnknownVersion(): void
    {
        $this->migrateCommandTester->execute(
            ['version' => 'B'],
            ['interactive' => false],
        );

        self::assertStringContainsString('[ERROR] Unknown version: B', $this->migrateCommandTester->getDisplay(true));
        self::assertSame(1, $this->migrateCommandTester->getStatusCode());
    }

    /** @return array<array<int, bool|int>> */
    public static function getMigrateWithMigrationsOrWithout(): array
    {
        return [
            // migrations available, allow-no-migrations, expected exit code
            [false, false, 1],
            [true, false, 0],
            [false, true, 0],
            [true, true, 0],
        ];
    }

    #[DataProvider('getMigrateWithMigrationsOrWithout')]
    public function testMigrateWhenNoMigrationsAvailable(bool $hasMigrations, bool $allowNoMigration, int $expectedExitCode): void
    {
        $finder                    = self::createStub(Finder::class);
        $factory                   = self::createStub(MigrationFactory::class);
        $this->migrationRepository = new FilesystemMigrationsRepository([], [], $finder, $factory);
        $this->dependencyFactory->setService(MigrationsRepository::class, $this->migrationRepository);

        if ($hasMigrations) {
            $migration = $this->createMock(AbstractMigration::class);
            Helper::registerMigrationInstance($this->migrationRepository, new Version('A'), $migration);
        }

        $this->migrateCommandTester->execute(
            ['--allow-no-migration' => $allowNoMigration],
            ['interactive' => false],
        );

        if (! $hasMigrations) {
            $display = trim($this->migrateCommandTester->getDisplay(true));
            self::assertStringContainsString(
                sprintf(
                    '[%s] The version "latest" couldn\'t be reached, there are no registered migrations.',
                    $allowNoMigration ? 'WARNING' : 'ERROR',
                ),
                $display,
            );
        }

        self::assertSame($expectedExitCode, $this->migrateCommandTester->getStatusCode());
    }

    /** @return array<array<bool|string|null>> */
    public static function getTargetAliases(): array
    {
        return [
            ['A', 'OK', 'A'], // already at A
            ['latest', 'OK', 'A'], // already at latest
            ['first', 'OK', null], // already at first
            ['next', 'ERROR', 'A'], // already at latest, no next available
            ['prev', 'ERROR', null], // no prev, already at first
            ['current', 'OK', 'A'], // already at latest, always
            ['current+1', 'ERROR', 'A'], // no current+1
        ];
    }

    #[DataProvider('getTargetAliases')]
    public function testExecuteAtVersion(string $targetAlias, string $level, string|null $executedMigration): void
    {
        if ($executedMigration !== null) {
            $result = new ExecutionResult(new Version($executedMigration));
            $this->storage->complete($result);
        }

        $this->migrateCommandTester->execute(
            ['version' => $targetAlias],
            ['interactive' => false],
        );

        $display = trim($this->migrateCommandTester->getDisplay(true));
        $aliases = ['current', 'latest', 'first'];

        if (in_array($targetAlias, $aliases, true)) {
            $message = sprintf(
                '[%s] Already at the %s version ("%s")',
                $level,
                $targetAlias,
                ($executedMigration ?? '0'),
            );
        } elseif ($targetAlias === 'A') {
            $message = sprintf(
                '[%s] You are already at version "%s"',
                $level,
                $targetAlias,
            );
        } else {
            $message = sprintf(
                '[%s] The version "%s" couldn\'t be reached, you are at version "%s"',
                $level,
                $targetAlias,
                ($executedMigration ?? '0'),
            );
        }

        self::assertStringContainsString($message, $display);
        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
    }

    public function testExecuteUnknownVersion(): void
    {
        $this->migrateCommandTester->execute(
            ['version' => 'unknown'],
            ['interactive' => false],
        );

        self::assertStringContainsString('Unknown version: unknown', $this->migrateCommandTester->getDisplay(true));
        self::assertSame(1, $this->migrateCommandTester->getStatusCode());
    }

    public function testExecutedUnavailableMigrationsCancel(): void
    {
        $result = new ExecutionResult(new Version('345'));
        $this->storage->complete($result);

        $migrator = $this->createMock(DbalMigrator::class);
        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $migrator->expects(self::never())
            ->method('migrate');

        $this->migrateCommandTester->setInputs(['no']);

        $this->migrateCommandTester->execute(['version' => 'prev']);

        $output = $this->migrateCommandTester->getDisplay(true);

        self::assertStringContainsString('Are you sure you wish to continue?', $output);
        self::assertStringContainsString('[ERROR] Migration cancelled!', $output);

        self::assertSame(3, $this->migrateCommandTester->getStatusCode());
    }

    #[DataProvider('getWriteSqlValues')]
    public function testExecuteWriteSql(bool $dryRun, bool|string|null $arg, string|null $path): void
    {
        $migrator = $this->createMock(DbalMigrator::class);

        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $migrator->expects(self::once())
            ->method('migrate')
            ->willReturnCallback(static function (MigrationPlanList $planList, MigratorConfiguration $configuration) use ($dryRun): array {
                self::assertSame($dryRun, $configuration->isDryRun());

                return ['A'];
            });

        if ($arg === false) {
            $this->queryWriter
                ->expects(self::never())
                ->method('write');
        } else {
            $this->queryWriter
                ->expects(self::once())
                ->method('write')
                ->with($path, 'up', ['A']);
        }

        $this->migrateCommandTester->execute(
            [
                '--write-sql' => $arg,
                '--dry-run' => $dryRun,
            ],
            ['interactive' => false],
        );
        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
    }

    /** @return mixed[] */
    public static function getWriteSqlValues(): array
    {
        return [
            // dry-run, write-path, path
            [true, false, null],
            [true, null, getcwd()],
            [true,  __DIR__ . '/_files', __DIR__ . '/_files'],
            [true, '-', 'php://stdout'],

            [false, false, null],
            [false, null, getcwd()],
            [false,  __DIR__ . '/_files', __DIR__ . '/_files'],
        ];
    }

    public function testWriteSqlToStdoutSendsMessagesToStderr(): void
    {
        $migrator = self::createStub(DbalMigrator::class);
        $migrator->method('migrate')->willReturn(['A']);
        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $this->queryWriter
            ->expects(self::once())
            ->method('write')
            ->with('php://stdout', 'up', ['A']);

        $this->migrateCommandTester->execute(
            [
                '--write-sql' => '-',
                '--dry-run' => true,
            ],
            ['interactive' => false, 'capture_stderr_separately' => true],
        );

        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
        self::assertSame('', $this->migrateCommandTester->getDisplay(true));
        self::assertStringContainsString('[OK] Successfully migrated to version: A', $this->migrateCommandTester->getErrorOutput(true));
    }

    public function testExecuteMigrate(): void
    {
        $migrator = $this->createMock(DbalMigrator::class);
        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $this->migrateCommandTester->setInputs(['yes']);

        $migrator->expects(self::once())
            ->method('migrate')
            ->willReturnCallback(static function (MigrationPlanList $planList, MigratorConfiguration $configuration): array {
                self::assertCount(1, $planList);
                self::assertEquals(new Version('A'), $planList->getFirst()->getVersion());

                return ['A'];
            });

        $this->migrateCommandTester->execute([]);

        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
        self::assertStringContainsString('[notice] Migrating up to A', trim($this->migrateCommandTester->getDisplay(true)));
        self::assertStringContainsString('[OK] Successfully migrated to version: A', trim($this->migrateCommandTester->getDisplay(true)));
    }

    public function testExecuteMigrateUpdatesMigrationsTableWhenNeeded(): void
    {
        $this->alterMetadataTable();
        // replace the old storage instance since it has cached the metadata state and we have altered it with alterMetadataTable() above
        $this->storage = new TableMetadataStorage(
            $this->connection,
            new AlphabeticalComparator(),
            $this->metadataConfiguration,
            $this->migrationRepository,
        );
        $this->dependencyFactory->setService(MetadataStorage::class, $this->storage);

        $this->migrateCommandTester->execute([], ['interactive' => false]);

        $schemaManager = $this->connection->createSchemaManager();
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists($schemaManager, 'introspectTableByUnquotedName')) {
            $refreshedTable = $this->connection->createSchemaManager()
                ->introspectTableByUnquotedName($this->metadataConfiguration->getTableName());
        } else {
            /** @phpstan-ignore method.deprecated */
            $refreshedTable = $schemaManager
                ->introspectTable($this->metadataConfiguration->getTableName());
        }

        self::assertFalse($refreshedTable->hasColumn('extra'));
    }

    public function testExecuteMigrateDoesNotUpdateMigrationsTableWhenSyaingNo(): void
    {
        $this->alterMetadataTable();

        $this->migrateCommandTester->setInputs(['no']);

        $this->migrateCommandTester->execute([]);

        $schemaManager = $this->connection->createSchemaManager();
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists($schemaManager, 'introspectTableByUnquotedName')) {
            $refreshedTable = $this->connection->createSchemaManager()
                ->introspectTableByUnquotedName($this->metadataConfiguration->getTableName());
        } else {
            /** @phpstan-ignore method.deprecated */
            $refreshedTable = $schemaManager
                ->introspectTable($this->metadataConfiguration->getTableName());
        }

        self::assertTrue($refreshedTable->hasColumn('extra'));
    }

    public function testExecuteMigrateDown(): void
    {
        $migration = $this->createMock(AbstractMigration::class);
        Helper::registerMigrationInstance($this->migrationRepository, new Version('B'), $migration);

        $result = new ExecutionResult(new Version('A'));
        $this->storage->complete($result);

        $result = new ExecutionResult(new Version('B'));
        $this->storage->complete($result);

        $migrator = $this->createMock(DbalMigrator::class);
        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $this->migrateCommandTester->setInputs(['yes']);

        $migrator->expects(self::once())
            ->method('migrate')
            ->willReturnCallback(static function (MigrationPlanList $planList, MigratorConfiguration $configuration): array {
                self::assertCount(1, $planList);
                self::assertEquals(new Version('B'), $planList->getFirst()->getVersion());

                return ['A'];
            });

        $this->migrateCommandTester->execute(['version' => 'prev']);

        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
        self::assertStringContainsString('[notice] Migrating down to A', trim($this->migrateCommandTester->getDisplay(true)));
    }

    /** @psalm-param array<string, bool|int|string|null> $input */
    #[DataProvider('allOrNothing')]
    #[IgnoreDeprecations]
    public function testExecuteMigrateAllOrNothing(bool|null $default, array $input, bool $expected, bool $expectDeprecation = true): void
    {
        $migrator = $this->createMock(DbalMigrator::class);
        $this->dependencyFactory->setService(Migrator::class, $migrator);
        if ($default !== null) {
            $this->configuration->setAllOrNothing($default);
        }

        $migrator->expects(self::once())
            ->method('migrate')
            ->willReturnCallback(static function (MigrationPlanList $planList, MigratorConfiguration $configuration) use ($expected): array {
                self::assertSame($expected, $configuration->isAllOrNothing());
                self::assertCount(1, $planList);

                return ['A'];
            });

        match ($expectDeprecation) {
            true => $this->expectDeprecationWithIdentifier('https://github.com/doctrine/migrations/issues/1304'),
            false => $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/migrations/issues/1304'),
        };

        $this->migrateCommandTester->execute(
            $input,
            ['interactive' => false],
        );

        self::assertSame(0, $this->migrateCommandTester->getStatusCode());
    }

    /** @psalm-return Generator<array{0: bool|null, 1: array<string, bool|int|string|null>, 2: bool, 3?: bool}> */
    public static function allOrNothing(): Generator
    {
        yield [false, ['--all-or-nothing' => false], false];
        yield [false, ['--all-or-nothing' => 0], false];
        yield [false, ['--all-or-nothing' => '0'], false];

        yield [false, ['--all-or-nothing' => true], true];
        yield [false, ['--all-or-nothing' => 1], true];
        yield [false, ['--all-or-nothing' => '1'], true];
        yield [false, ['--all-or-nothing' => null], true, false];
        yield [true, ['--no-all-or-nothing' => null], false, false];

        yield [true, ['--all-or-nothing' => false], false];
        yield [true, ['--all-or-nothing' => 0], false];
        yield [true, ['--all-or-nothing' => '0'], false];

        yield [true, [], true, false];
        yield [false, [], false, false];
        yield [null, [], false, false];
    }

    public function testThrowsOnContradictoryAllOrNothingOptions(): void
    {
        $this->expectException(InvalidAllOrNothingConfiguration::class);

        $this->migrateCommandTester->execute(
            [
                '--all-or-nothing' => null,
                '--no-all-or-nothing' => null,
            ],
            ['interactive' => false],
        );
    }

    /**
     * @param list<string> $args
     * @param list<string> $expectedSuggestions
     */
    #[TestWith([['console'], ['current', 'latest', 'first', 'next', 'prev', 'A', 'B']])]
    #[TestWith([['console', 'A'], ['current', 'latest', 'first', 'next', 'prev', 'A', 'B']])]
    public function testComplete(array $args, array $expectedSuggestions): void
    {
        $migration = $this->createMock(AbstractMigration::class);
        Helper::registerMigrationInstance($this->migrationRepository, new Version('B'), $migration);

        $input = CompletionInput::fromTokens($args, 1);
        $input->bind($this->migrateCommand->getDefinition());
        $suggestions = new CompletionSuggestions();

        $this->migrateCommand->complete($input, $suggestions);

        self::assertSame(
            $expectedSuggestions,
            array_map(
                static fn (Suggestion $suggestion): string => $suggestion->getValue(),
                $suggestions->getValueSuggestions(),
            ),
        );
    }

    public function testExecuteMigrateCancelExecutedUnavailableMigrations(): void
    {
        $result = new ExecutionResult(new Version('345'));
        $this->storage->complete($result);

        $migrator = $this->createMock(DbalMigrator::class);

        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $migrator->expects(self::never())
            ->method('migrate');

        $this->migrateCommandTester->setInputs(['yes', 'no']);

        $this->migrateCommandTester->execute(['version' => 'latest']);

        $output = $this->migrateCommandTester->getDisplay(true);

        self::assertStringContainsString('[WARNING] You have 1 previously executed migrations in the database that are not registered migrations.', $output);
        self::assertStringContainsString('WARNING! You are about to execute a migration in database "main" that could result in schema changes and data loss. Are you sure you wish to continue?', $output);
        self::assertStringContainsString('[ERROR] Migration cancelled!', $output);

        self::assertSame(3, $this->migrateCommandTester->getStatusCode());
    }

    public function testExecuteMigrateCancel(): void
    {
        $migrator = $this->createMock(DbalMigrator::class);
        $this->dependencyFactory->setService(Migrator::class, $migrator);

        $migrator->expects(self::never())
            ->method('migrate');

        $this->migrateCommandTester->setInputs(['no']);

        $this->migrateCommandTester->execute(['version' => 'latest']);

        $output = $this->migrateCommandTester->getDisplay(true);

        self::assertStringContainsString('WARNING! You are about to execute a migration in database "main" that could result in schema changes and data loss. Are you sure you wish to continue?', $output);
        self::assertStringContainsString('[ERROR] Migration cancelled!', $output);

        self::assertSame(3, $this->migrateCommandTester->getStatusCode());
    }

    protected function setUp(): void
    {
        $this->metadataConfiguration = new TableMetadataStorageConfiguration();

        $this->configuration = new Configuration();
        $this->configuration->setMetadataStorageConfiguration($this->metadataConfiguration);

        $this->connection = $this->getSqliteConnection();

        $this->dependencyFactory = DependencyFactory::fromConnection(new ExistingConfiguration($this->configuration), new ExistingConnection($this->connection));

        $this->queryWriter = $this->createMock(QueryWriter::class);
        $this->dependencyFactory->setService(QueryWriter::class, $this->queryWriter);

        $finder                    = self::createStub(Finder::class);
        $factory                   = self::createStub(MigrationFactory::class);
        $this->migrationRepository = new FilesystemMigrationsRepository([], [], $finder, $factory);

        $migration = $this->createMock(AbstractMigration::class);
        Helper::registerMigrationInstance($this->migrationRepository, new Version('A'), $migration);

        $this->dependencyFactory->setService(MigrationsRepository::class, $this->migrationRepository);

        $this->migrateCommand = new MigrateCommand($this->dependencyFactory);

        $questions = $this->createMock(QuestionHelper::class);
        $this->migrateCommand->setHelperSet(new HelperSet(['question' => $questions]));

        $this->migrateCommandTester = new CommandTester($this->migrateCommand);

        $this->storage = new TableMetadataStorage(
            $this->connection,
            new AlphabeticalComparator(),
            $this->metadataConfiguration,
            $this->migrationRepository,
        );
        $this->storage->ensureInitialized();

        $this->dependencyFactory->setService(MetadataStorage::class, $this->storage);
    }

    private function alterMetadataTable(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists($schemaManager, 'introspectTableByUnquotedName')) {
            $originalTable = $this->connection->createSchemaManager()
                ->introspectTableByUnquotedName($this->metadataConfiguration->getTableName());
        } else {
            /** @phpstan-ignore method.deprecated */
            $originalTable = $schemaManager
                ->introspectTable($this->metadataConfiguration->getTableName());
        }

        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists(Table::class, 'editor')) {
            $modifiedTable = $originalTable->edit()->addColumn(
                Column::editor()
                    ->setName(UnqualifiedName::unquoted('extra'))
                    ->setTypeName(Types::STRING)
                    ->setNotNull(false)
                    ->create(),
            )->create();
        } else {
            $modifiedTable = clone $originalTable;
            /** @phpstan-ignore method.deprecated */
            $modifiedTable->addColumn('extra', Types::STRING, ['notnull' => false]);
        }

        if (class_exists(ComparatorConfig::class)) {
            $comparator = $schemaManager->createComparator((new ComparatorConfig())->withReportModifiedIndexes(false));
        } else {
            $comparator = $schemaManager->createComparator();
        }

        $diff = $comparator->compareTables($originalTable, $modifiedTable);
        if ($diff->isEmpty()) {
            return;
        }

        $this->connection->createSchemaManager()->alterTable($diff);
    }
}
