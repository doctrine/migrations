<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Tools\Console\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Generator\ClassNameGenerator;
use Doctrine\Migrations\Generator\DiffGenerator;
use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Metadata\AvailableMigrationsList;
use Doctrine\Migrations\Metadata\ExecutedMigration;
use Doctrine\Migrations\Metadata\ExecutedMigrationsList;
use Doctrine\Migrations\Tools\Console\Command\DiffCommand;
use Doctrine\Migrations\Version\MigrationStatusCalculator;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function explode;
use function sprintf;
use function sys_get_temp_dir;
use function trim;

#[AllowMockObjectsWithoutExpectations]
final class DiffCommandTest extends TestCase
{
    /** @var DiffGenerator&MockObject */
    private DiffGenerator $migrationDiffGenerator;

    /** @var MigrationStatusCalculator&MockObject */
    private MigrationStatusCalculator $migrationStatusCalculator;

    private Configuration $configuration;

    private DiffCommand $diffCommand;

    /** @var DependencyFactory&MockObject */
    private DependencyFactory $dependencyFactory;

    private CommandTester $diffCommandTester;

    /** @var ClassNameGenerator&MockObject */
    private ClassNameGenerator $classNameGenerator;

    public function testExecute(): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->classNameGenerator->expects(self::once())
            ->method('generateClassName')
            ->with('FooNs')
            ->willReturn('FooNs\\Version1234');

        $this->migrationDiffGenerator->expects(self::once())
            ->method('generate')
            ->with('FooNs\\Version1234', 'filter expression', true, false, 80)
            ->willReturn('/path/to/migration.php');

        $this->diffCommandTester->execute([
            '--filter-expression' => 'filter expression',
            '--formatted' => true,
            '--nowdoc' => false,
            '--line-length' => 80,
            '--allow-empty-diff' => true,
            '--check-database-platform' => true,
            '--namespace' => 'FooNs',
        ]);

        $output = $this->diffCommandTester->getDisplay(true);

        self::assertSame([
            'Generated new migration class to "/path/to/migration.php"',
            '',
            'To run just this migration for testing purposes, you can use migrations:execute --up "FooNs\\\\Version1234"',
            '',
            'To revert the migration you can use migrations:execute --down "FooNs\\\\Version1234"',
        ], array_map(trim(...), explode("\n", trim($output))));
    }

    public function testExecutePassesMySQLAlgorithmToDiffGenerator(): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $platform = self::createStub(MySQLPlatform::class);

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $this->dependencyFactory->method('getConnection')->willReturn($connection);

        $this->classNameGenerator->expects(self::once())
            ->method('generateClassName')
            ->with('FooNs')
            ->willReturn('FooNs\\Version1234');

        $this->migrationDiffGenerator->expects(self::once())
            ->method('generate')
            ->with('FooNs\\Version1234', null, false, null, 120, false, false, 'INSTANT')
            ->willReturn('/path/to/migration.php');

        $this->diffCommandTester->execute(['--mysql-algorithm' => 'instant']);
    }

    public function testAvailableMigrationsCancel(): void
    {
        $m1 = new AvailableMigration(new Version('A'), self::createStub(AbstractMigration::class));

        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([$m1]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->diffCommandTester->setInputs(['no']);

        $this->migrationDiffGenerator->expects(self::never())->method('generate');

        $statusCode = $this->diffCommandTester->execute([]);

        $output = $this->diffCommandTester->getDisplay(true);

        self::assertStringContainsString('[WARNING] You have 1 available migrations to execute.', $output);
        self::assertStringContainsString('[ERROR] Migration cancelled!', $output);

        self::assertSame(3, $statusCode);
    }

    public function testExecutedUnavailableMigrationsCancel(): void
    {
        $e1 = new ExecutedMigration(new Version('B'));
        $m1 = new AvailableMigration(new Version('A'), self::createStub(AbstractMigration::class));

        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([$m1]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([$e1]));

        $this->diffCommandTester->setInputs(['no']);

        $this->migrationDiffGenerator->expects(self::never())->method('generate');

        $statusCode = $this->diffCommandTester->execute([]);

        $output = $this->diffCommandTester->getDisplay(true);

        self::assertStringContainsString('[WARNING] You have 1 available migrations to execute.', $output);
        self::assertStringContainsString('[WARNING] You have 1 previously executed migrations in the database that are not registered migrations.', $output);
        self::assertStringContainsString('[ERROR] Migration cancelled!', $output);

        self::assertSame(3, $statusCode);
    }

    /** @return array<string, array{string, string}> */
    public static function getSelectedNamespace(): array
    {
        return [
            'no' => ['', 'FooNs'],
            'first' => ['0', 'FooNs'],
            'two' => ['1', 'FooNs2'],
        ];
    }

    #[DataProvider('getSelectedNamespace')]
    public function testExecuteWithMultipleDirectories(string $input, string $namespace): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->configuration->addMigrationsDirectory('FooNs2', sys_get_temp_dir());

        $this->diffCommand->setHelperSet(new HelperSet(['question' => new QuestionHelper()]));

        $this->migrationDiffGenerator->expects(self::once())->method('generate');

        $this->diffCommandTester->setInputs([$input]);
        $this->diffCommandTester->execute([]);

        $output = $this->diffCommandTester->getDisplay(true);

        self::assertStringContainsString('Please choose a namespace (defaults to the first one)', $output);
        self::assertStringContainsString('[0] FooNs', $output);
        self::assertStringContainsString('[1] FooNs2', $output);
        self::assertStringContainsString(sprintf('You have selected the "%s" namespace', $namespace), $output);
    }

    public function testFormattedInputHasPrecedenceOverConfig(): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->configuration->setFormatted(false);
        $this->migrationDiffGenerator->expects(self::once())
            ->method('generate')
            ->with(self::anything(), self::anything(), true);

        $this->diffCommandTester->execute(['--formatted' => true]);
    }

    public function testFormattedConfigIsFallback(): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->configuration->setFormatted(true);
        $this->migrationDiffGenerator->expects(self::once())
            ->method('generate')
            ->with(self::anything(), self::anything(), true);

        $this->diffCommandTester->execute([]);
    }

    public function testFormattedConfigIsFalseByDefault(): void
    {
        $this->migrationStatusCalculator
            ->method('getNewMigrations')
            ->willReturn(new AvailableMigrationsList([]));

        $this->migrationStatusCalculator
            ->method('getExecutedUnavailableMigrations')
            ->willReturn(new ExecutedMigrationsList([]));

        $this->migrationDiffGenerator->expects(self::once())
            ->method('generate')
            ->with(self::anything(), self::anything(), false);

        $this->diffCommandTester->execute([]);
    }

    protected function setUp(): void
    {
        $this->migrationDiffGenerator    = $this->createMock(DiffGenerator::class);
        $this->migrationStatusCalculator = $this->createMock(MigrationStatusCalculator::class);
        $this->configuration             = new Configuration();
        $this->configuration->addMigrationsDirectory('FooNs', sys_get_temp_dir());

        $this->dependencyFactory = $this->createMock(DependencyFactory::class);

        $this->classNameGenerator = $this->createMock(ClassNameGenerator::class);

        $this->dependencyFactory
            ->method('getClassNameGenerator')
            ->willReturn($this->classNameGenerator);

        $this->dependencyFactory
            ->method('getConfiguration')
            ->willReturn($this->configuration);

        $this->dependencyFactory
            ->method('getDiffGenerator')
            ->willReturn($this->migrationDiffGenerator);

        $this->dependencyFactory->method('getMigrationStatusCalculator')
            ->willReturn($this->migrationStatusCalculator);

        $this->diffCommand       = new DiffCommand($this->dependencyFactory);
        $this->diffCommandTester = new CommandTester($this->diffCommand);
    }
}
