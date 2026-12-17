<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Tools\Console\Command;

use DateTimeImmutable;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\ExecutedMigration;
use Doctrine\Migrations\Metadata\Storage\MetadataStorage;
use Doctrine\Migrations\Metadata\Storage\MetadataStorageConfiguration;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorage;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\Tests\MigrationTestCase;
use Doctrine\Migrations\Tools\Console\Command\RenameNamespaceCommand;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

use function str_repeat;
use function strlen;
use function sys_get_temp_dir;

final class RenameNamespaceCommandTest extends MigrationTestCase
{
    private MetadataStorage $metadataStorage;

    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $configuration = new Configuration();

        $configuration->setMetadataStorageConfiguration(new TableMetadataStorageConfiguration());
        $configuration->addMigrationsDirectory('DoctrineMigrations', sys_get_temp_dir());

        $dependencyFactory = DependencyFactory::fromConnection(
            new ExistingConfiguration($configuration),
            new ExistingConnection($this->getSqliteConnection()),
        );

        $this->metadataStorage = $dependencyFactory->getMetadataStorage();

        $this->metadataStorage->ensureInitialized();

        $this->commandTester = new CommandTester(new RenameNamespaceCommand($dependencyFactory));
    }

    #[DataProvider('provideInvalidNamespaces')]
    public function testFailsWhenNamespacesAreInvalid(string $oldNamespace, string $newNamespace): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\Old\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => $oldNamespace,
                'new-namespace' => $newNamespace,
            ],
            ['interactive' => false],
        );

        self::assertSame(1, $exitCode);
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function provideInvalidNamespaces(): iterable
    {
        yield 'empty old namespace' => [
            '\\',
            'App\New\Migration',
        ];

        yield 'empty new namespace' => [
            'App\Old\Migration',
            '',
        ];

        yield 'identical namespaces' => [
            'App\Old\Migration',
            '\App\Old\Migration\\',
        ];
    }

    public function testFailsWhenRenamedVersionIsAlreadyExecuted(): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\New\Migration\Version2'),
                new DateTimeImmutable('2010-01-03 02:03:04'),
                3.456,
            ),
            new ExecutedMigration(
                new Version('App\Old\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
            new ExecutedMigration(
                new Version('App\Old\Migration\Version2'),
                new DateTimeImmutable('2010-01-02 02:03:04'),
                2.345,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => 'App\New\Migration',
            ],
            ['interactive' => false],
        );

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Cannot rename App\Old\Migration\Version2 to App\New\Migration\Version2', $this->commandTester->getDisplay(true));
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testFailsWhenRenamedVersionExceedsVersionColumnLength(): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\Old\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $newNamespace = 'App\\' . str_repeat('A', 191);

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => $newNamespace,
            ],
            ['interactive' => false],
        );

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Cannot rename App\Old\Migration\Version1, because its new name is longer than 191 characters.', $this->commandTester->getDisplay(true));
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testFailsWhenRenamedVersionIsAlreadyExecutedInNestedNewNamespace(): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\Migration\Legacy\Version1'),
                new DateTimeImmutable('2010-01-02 02:03:04'),
                2.345,
            ),
            new ExecutedMigration(
                new Version('App\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Migration',
                'new-namespace' => 'App\Migration\Legacy',
            ],
            ['interactive' => false],
        );

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Cannot rename App\Migration\Version1 to App\Migration\Legacy\Version1', $this->commandTester->getDisplay(true));
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesExecutedMigrationWhenRenamedVersionHasVersionColumnLength(): void
    {
        $this->markExecuted(new ExecutedMigration(
            new Version('App\Old\Migration\Version1'),
            new DateTimeImmutable('2010-01-01 02:03:04'),
            1.234,
        ));

        $newNamespace = 'App\\' . str_repeat('A', 191 - strlen('App\\') - strlen('\Version1'));

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => $newNamespace,
            ],
            ['interactive' => false],
        );

        self::assertSame(0, $exitCode);

        $expectedMigrations = [
            new ExecutedMigration(
                new Version($newNamespace . '\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        self::assertEquals($expectedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testDoesNotCheckVersionColumnLengthWhenMetadataStorageIsNotConfiguredWithTableMetadataStorageConfiguration(): void
    {
        $configuration = new Configuration();

        $configuration->setMetadataStorageConfiguration(new class implements MetadataStorageConfiguration {
        });
        $configuration->addMigrationsDirectory('DoctrineMigrations', sys_get_temp_dir());

        $connection = $this->getSqliteConnection();

        $dependencyFactory = DependencyFactory::fromConnection(
            new ExistingConfiguration($configuration),
            new ExistingConnection($connection),
        );

        $metadataStorage = new TableMetadataStorage(
            $connection,
            new AlphabeticalComparator(),
            new TableMetadataStorageConfiguration(),
        );

        $metadataStorage->ensureInitialized();

        $dependencyFactory->setService(MetadataStorage::class, $metadataStorage);

        $this->metadataStorage = $metadataStorage;

        $this->markExecuted(new ExecutedMigration(
            new Version('App\Old\Migration\Version1'),
            new DateTimeImmutable('2010-01-01 02:03:04'),
            1.234,
        ));

        $newNamespace = 'App\\' . str_repeat('A', 191);

        $commandTester = new CommandTester(new RenameNamespaceCommand($dependencyFactory));

        $exitCode = $commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => $newNamespace,
            ],
            ['interactive' => false],
        );

        self::assertSame(0, $exitCode);

        $expectedMigrations = [
            new ExecutedMigration(
                new Version($newNamespace . '\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        self::assertEquals($expectedMigrations, $metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesNothingWhenVersionTableIsEmpty(): void
    {
        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => 'App\New\Migration',
            ],
            ['interactive' => false],
        );

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('No executed migration in namespace App\Old\Migration, nothing to rename.', $this->commandTester->getDisplay(true));
        self::assertSame([], $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesNothingWhenNoExecutedMigrationIsInOldNamespace(): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\Old\MigrationLegacy\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
            new ExecutedMigration(
                new Version('App\Other\Migration\Version1'),
                new DateTimeImmutable('2010-01-02 02:03:04'),
                2.345,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => 'App\New\Migration',
            ],
            ['interactive' => false],
        );

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('No executed migration in namespace App\Old\Migration, nothing to rename.', $this->commandTester->getDisplay(true));
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesNothingWhenCancelled(): void
    {
        $executedMigrations = [
            new ExecutedMigration(
                new Version('App\Old\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        $this->markExecuted(...$executedMigrations);

        $this->commandTester->setInputs(['no']);

        $exitCode = $this->commandTester->execute([
            'old-namespace' => 'App\Old\Migration',
            'new-namespace' => 'App\New\Migration',
        ]);

        self::assertSame(3, $exitCode);
        self::assertStringContainsString('You are about to rename 1 executed migration from namespace App\Old\Migration to namespace App\New\Migration in the version table.', $this->commandTester->getDisplay(true));
        self::assertEquals($executedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesSingleExecutedMigrationInOldNamespace(): void
    {
        $this->markExecuted(new ExecutedMigration(
            new Version('App\Old\Migration\Version1'),
            new DateTimeImmutable('2010-01-01 02:03:04'),
            1.234,
        ));

        $exitCode = $this->commandTester->execute(
            [
                'old-namespace' => 'App\Old\Migration',
                'new-namespace' => 'App\New\Migration',
            ],
            ['interactive' => false],
        );

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Renamed 1 executed migration from namespace App\Old\Migration to namespace App\New\Migration.', $this->commandTester->getDisplay(true));

        $expectedMigrations = [
            new ExecutedMigration(
                new Version('App\New\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
        ];

        self::assertEquals($expectedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    public function testRenamesExecutedMigrationsInOldNamespace(): void
    {
        $this->markExecuted(
            new ExecutedMigration(
                new Version('App\Old\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
            new ExecutedMigration(
                new Version('App\Old\Migration\Version2'),
                new DateTimeImmutable('2010-01-02 02:03:04'),
            ),
            new ExecutedMigration(
                new Version('App\Old\Migration\Nested\Version3'),
                null,
                3.456,
            ),
            new ExecutedMigration(
                new Version('App\Old\MigrationLegacy\Version4'),
                new DateTimeImmutable('2010-01-04 02:03:04'),
                4.567,
            ),
        );

        $this->commandTester->setInputs(['yes']);

        $exitCode = $this->commandTester->execute([
            'old-namespace' => '\App\Old\Migration\\',
            'new-namespace' => 'App\New\Migration',
        ]);

        $display = $this->commandTester->getDisplay(true);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('You are about to rename 3 executed migrations from namespace App\Old\Migration to namespace App\New\Migration in the version table.', $display);
        self::assertStringContainsString('App\Old\Migration\Nested\Version3 renamed to App\New\Migration\Nested\Version3.', $display);
        self::assertStringContainsString('App\Old\Migration\Version1 renamed to App\New\Migration\Version1.', $display);
        self::assertStringContainsString('App\Old\Migration\Version2 renamed to App\New\Migration\Version2.', $display);
        self::assertStringNotContainsString('App\Old\MigrationLegacy\Version4 renamed', $display);
        self::assertStringContainsString('Renamed 3 executed migrations from namespace App\Old\Migration to namespace App\New\Migration.', $display);

        $expectedMigrations = [
            new ExecutedMigration(
                new Version('App\New\Migration\Nested\Version3'),
                null,
                3.456,
            ),
            new ExecutedMigration(
                new Version('App\New\Migration\Version1'),
                new DateTimeImmutable('2010-01-01 02:03:04'),
                1.234,
            ),
            new ExecutedMigration(
                new Version('App\New\Migration\Version2'),
                new DateTimeImmutable('2010-01-02 02:03:04'),
            ),
            new ExecutedMigration(
                new Version('App\Old\MigrationLegacy\Version4'),
                new DateTimeImmutable('2010-01-04 02:03:04'),
                4.567,
            ),
        ];

        self::assertEquals($expectedMigrations, $this->metadataStorage->getExecutedMigrations()->getItems());
    }

    private function markExecuted(ExecutedMigration ...$executedMigrations): void
    {
        foreach ($executedMigrations as $executedMigration) {
            $result = new ExecutionResult(
                $executedMigration->getVersion(),
                Direction::UP,
                $executedMigration->getExecutedAt(),
            );

            $executionTime = $executedMigration->getExecutionTime();

            if ($executionTime !== null) {
                $result->setTime($executionTime);
            }

            $this->metadataStorage->complete($result);
        }
    }
}
