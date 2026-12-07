<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tools\Console\Command;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\Migrations\Generator\Exception\NoChangesDetected;
use Doctrine\Migrations\Metadata\AvailableMigrationsList;
use Doctrine\Migrations\Metadata\ExecutedMigrationsList;
use Doctrine\Migrations\Tools\Console\Exception\InvalidOptionUsage;
use Doctrine\SqlFormatter\SqlFormatter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function addslashes;
use function class_exists;
use function count;
use function filter_var;
use function in_array;
use function sprintf;
use function strtoupper;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * The DiffCommand class is responsible for generating a migration by comparing your current database schema to
 * your mapping information.
 */
#[AsCommand(name: 'migrations:diff', description: 'Generate a migration by comparing your current database to your mapping information.')]
final class DiffCommand extends DoctrineCommand
{
    /** @var string|null */
    protected static $defaultName = 'migrations:diff';

    protected function configure(): void
    {
        parent::configure();

        $this
            ->setAliases(['diff'])
            ->setDescription('Generate a migration by comparing your current database to your mapping information.')
            ->setHelp(<<<'EOT'
The <info>%command.name%</info> command generates a migration by comparing your current database to your mapping information:

    <info>%command.full_name%</info>

EOT)
            ->addOption(
                'namespace',
                null,
                InputOption::VALUE_REQUIRED,
                'The namespace to use for the migration (must be in the list of configured namespaces)',
            )
            ->addOption(
                'filter-expression',
                null,
                InputOption::VALUE_REQUIRED,
                'Tables which are filtered by Regular Expression.',
            )
            ->addOption(
                'formatted',
                null,
                InputOption::VALUE_NEGATABLE,
                'Format the generated SQL.',
            )
            ->addOption(
                'nowdoc',
                null,
                InputOption::VALUE_NEGATABLE,
                'Output the generated SQL as a nowdoc string (enabled by default for formatted queries).',
            )
            ->addOption(
                'line-length',
                null,
                InputOption::VALUE_REQUIRED,
                'Max line length of unformatted lines.',
                '120',
            )
            ->addOption(
                'check-database-platform',
                null,
                InputOption::VALUE_OPTIONAL,
                'Check Database Platform to the generated code.',
                false,
            )
            ->addOption(
                'allow-empty-diff',
                null,
                InputOption::VALUE_NONE,
                'Do not throw an exception when no changes are detected.',
            )
            ->addOption(
                'from-empty-schema',
                null,
                InputOption::VALUE_NONE,
                'Generate a full migration as if the current database was empty.',
            )
            ->addOption(
                'mysql-algorithm',
                null,
                InputOption::VALUE_REQUIRED,
                'Add INSTANT or INPLACE to generated MySQL ALTER TABLE statements.',
            );
    }

    /** @throws InvalidOptionUsage */
    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $filterExpression = (string) $input->getOption('filter-expression');
        if ($filterExpression === '') {
            $filterExpression = null;
        }

        $formatted       = filter_var($input->getOption('formatted') ?? $this->getDependencyFactory()->getConfiguration()->isFormatted(), FILTER_VALIDATE_BOOLEAN);
        $nowdocOutput    = $input->getOption('nowdoc');
        $nowdocOutput    = $nowdocOutput === null ? null : filter_var($input->getOption('nowdoc'), FILTER_VALIDATE_BOOLEAN);
        $lineLength      = (int) $input->getOption('line-length');
        $allowEmptyDiff  = $input->getOption('allow-empty-diff');
        $checkDbPlatform = filter_var($input->getOption('check-database-platform'), FILTER_VALIDATE_BOOLEAN);
        $fromEmptySchema = $input->getOption('from-empty-schema');
        $mysqlAlgorithm  = $input->getOption('mysql-algorithm');
        if ($mysqlAlgorithm !== null) {
            $mysqlAlgorithm = strtoupper((string) $mysqlAlgorithm);
            if (! in_array($mysqlAlgorithm, ['INSTANT', 'INPLACE'], true)) {
                throw InvalidOptionUsage::new('The "--mysql-algorithm" option must be INSTANT or INPLACE.');
            }

            if (! $this->getDependencyFactory()->getConnection()->getDatabasePlatform() instanceof MySQLPlatform) {
                throw InvalidOptionUsage::new('The "--mysql-algorithm" option can only be used with MySQL.');
            }
        }

        if ($formatted) {
            if (! class_exists(SqlFormatter::class)) {
                throw InvalidOptionUsage::new(
                    'The "--formatted" option can only be used if the sql formatter is installed. Please run "composer require doctrine/sql-formatter".',
                );
            }
        }

        $namespace = $this->getNamespace($input, $output);

        $statusCalculator              = $this->getDependencyFactory()->getMigrationStatusCalculator();
        $executedUnavailableMigrations = $statusCalculator->getExecutedUnavailableMigrations();
        $newMigrations                 = $statusCalculator->getNewMigrations();

        if (! $this->checkNewMigrationsOrExecutedUnavailable($newMigrations, $executedUnavailableMigrations, $input)) {
            $this->io->error('Migration cancelled!');

            return 3;
        }

        $fqcn          = $this->getDependencyFactory()->getClassNameGenerator()->generateClassName($namespace);
        $diffGenerator = $this->getDependencyFactory()->getDiffGenerator();

        try {
            if ($mysqlAlgorithm === null) {
                $path = $diffGenerator->generate(
                    $fqcn,
                    $filterExpression,
                    $formatted,
                    $nowdocOutput,
                    $lineLength,
                    $checkDbPlatform,
                    $fromEmptySchema,
                );
            } else {
                $path = $diffGenerator->generate(
                    $fqcn,
                    $filterExpression,
                    $formatted,
                    $nowdocOutput,
                    $lineLength,
                    $checkDbPlatform,
                    $fromEmptySchema,
                    $mysqlAlgorithm,
                );
            }
        } catch (NoChangesDetected $exception) {
            if ($allowEmptyDiff) {
                $this->io->error($exception->getMessage());

                return 0;
            }

            throw $exception;
        }

        $this->io->text([
            sprintf('Generated new migration class to "<info>%s</info>"', $path),
            '',
            sprintf(
                'To run just this migration for testing purposes, you can use <info>migrations:execute --up "%s"</info>',
                addslashes($fqcn),
            ),
            '',
            sprintf(
                'To revert the migration you can use <info>migrations:execute --down "%s"</info>',
                addslashes($fqcn),
            ),
            '',
        ]);

        return 0;
    }

    private function checkNewMigrationsOrExecutedUnavailable(
        AvailableMigrationsList $newMigrations,
        ExecutedMigrationsList $executedUnavailableMigrations,
        InputInterface $input,
    ): bool {
        if (count($newMigrations) === 0 && count($executedUnavailableMigrations) === 0) {
            return true;
        }

        if (count($newMigrations) !== 0) {
            $this->io->warning(sprintf(
                'You have %d available migrations to execute.',
                count($newMigrations),
            ));
        }

        if (count($executedUnavailableMigrations) !== 0) {
            $this->io->warning(sprintf(
                'You have %d previously executed migrations in the database that are not registered migrations.',
                count($executedUnavailableMigrations),
            ));
        }

        return $this->canExecute('Are you sure you wish to continue?', $input);
    }
}
