<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tools\Console\Command;

use Doctrine\Migrations\Metadata\ExecutedMigration;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function mb_strlen;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * The RenameNamespaceCommand class is responsible for renaming the namespace of executed migrations in the version table.
 */
#[AsCommand(name: 'migrations:rename-namespace', description: 'Rename the namespace of executed migrations in the version table.')]
final class RenameNamespaceCommand extends DoctrineCommand
{
    /** @var string|null */
    protected static $defaultName = 'migrations:rename-namespace';

    protected function configure(): void
    {
        $this
            ->setAliases(['rename-namespace'])
            ->setDescription('Rename the namespace of executed migrations in the version table.')
            ->addArgument(
                'old-namespace',
                InputArgument::REQUIRED,
                'The namespace the executed migrations are recorded with.',
            )
            ->addArgument(
                'new-namespace',
                InputArgument::REQUIRED,
                'The namespace the migrations have moved to.',
            )
            ->setHelp(<<<'EOT'
The <info>%command.name%</info> command renames the namespace of executed migrations in the version table,
for example after the migration classes have moved to another namespace:

    <info>%command.full_name% 'App\Old\Migration' 'App\New\Migration'</info>

It renames every executed migration whose class name starts with the old namespace, including migrations in nested
namespaces, and keeps the time each migration was executed at and how long it took to execute.

It renames nothing and fails when the new name of a migration is already in the version table or is longer than the
version column allows. It also renames nothing when you do not confirm the warning message, and then exits with code 3.

You can also execute this command without a warning message which you need to interact with:

    <info>%command.full_name% 'App\Old\Migration' 'App\New\Migration' --no-interaction</info>
EOT);

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $oldNamespace = trim($input->getArgument('old-namespace'), '\\');
        $newNamespace = trim($input->getArgument('new-namespace'), '\\');

        if ($oldNamespace === '' || $newNamespace === '') {
            $this->io->error('The old and the new namespace must not be empty.');

            return 1;
        }

        if ($oldNamespace === $newNamespace) {
            $this->io->error('The old and the new namespace must differ.');

            return 1;
        }

        $metadataStorageConfiguration = $this->getDependencyFactory()->getConfiguration()->getMetadataStorageConfiguration();
        $versionColumnLength          = null;

        if ($metadataStorageConfiguration instanceof TableMetadataStorageConfiguration) {
            $versionColumnLength = $metadataStorageConfiguration->getVersionColumnLength();
        }

        $metadataStorage    = $this->getDependencyFactory()->getMetadataStorage();
        $executedMigrations = $metadataStorage->getExecutedMigrations();

        $oldPrefix = $oldNamespace . '\\';
        $newPrefix = $newNamespace . '\\';

        /** @var array<string, ExecutedMigration> $migrationsToRename */
        $migrationsToRename = [];

        foreach ($executedMigrations->getItems() as $executedMigration) {
            $oldVersion = (string) $executedMigration->getVersion();

            if (! str_starts_with($oldVersion, $oldPrefix)) {
                continue;
            }

            $newVersion = $newPrefix . substr($oldVersion, strlen($oldPrefix));

            if ($executedMigrations->hasMigration(new Version($newVersion))) {
                $this->io->error(sprintf(
                    'Cannot rename %s to %s, because %s is already in the version table.',
                    $oldVersion,
                    $newVersion,
                    $newVersion,
                ));

                return 1;
            }

            if ($versionColumnLength !== null && mb_strlen($newVersion) > $versionColumnLength) {
                $this->io->error(sprintf(
                    'Cannot rename %s, because its new name is longer than %d characters.',
                    $oldVersion,
                    $versionColumnLength,
                ));

                return 1;
            }

            $migrationsToRename[$newVersion] = $executedMigration;
        }

        if (count($migrationsToRename) === 0) {
            $this->io->success(sprintf(
                'No executed migration in namespace %s, nothing to rename.',
                $oldNamespace,
            ));

            return 0;
        }

        $question = sprintf(
            'WARNING! You are about to rename %s from namespace %s to namespace %s in the version table. Are you sure you wish to continue?',
            self::describeCount(count($migrationsToRename)),
            $oldNamespace,
            $newNamespace,
        );

        if (! $this->canExecute($question, $input)) {
            $this->io->error('Migration cancelled!');

            return 3;
        }

        foreach ($migrationsToRename as $newVersion => $executedMigration) {
            $metadataStorage->complete(new ExecutionResult(
                $executedMigration->getVersion(),
                Direction::DOWN,
            ));

            $result = new ExecutionResult(
                new Version($newVersion),
                Direction::UP,
                $executedMigration->getExecutedAt(),
            );

            $executionTime = $executedMigration->getExecutionTime();

            if ($executionTime !== null) {
                $result->setTime($executionTime);
            }

            $metadataStorage->complete($result);

            $this->io->text(sprintf(
                '<info>%s</info> renamed to <info>%s</info>.',
                (string) $executedMigration->getVersion(),
                $newVersion,
            ));
        }

        $this->io->newLine();
        $this->io->success(sprintf(
            'Renamed %s from namespace %s to namespace %s.',
            self::describeCount(count($migrationsToRename)),
            $oldNamespace,
            $newNamespace,
        ));

        return 0;
    }

    private static function describeCount(int $count): string
    {
        if ($count === 1) {
            return '1 executed migration';
        }

        return sprintf(
            '%d executed migrations',
            $count,
        );
    }
}
