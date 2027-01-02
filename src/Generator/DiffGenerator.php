<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Generator;

use Doctrine\DBAL\Configuration as DBALConfiguration;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\OptionallyNamedObject;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\Migrations\Generator\Exception\NoChangesDetected;
use Doctrine\Migrations\Provider\SchemaProvider;

use function array_map;
use function array_values;
use function class_exists;
use function crc32;
use function dechex;
use function implode;
use function method_exists;
use function preg_match;
use function strtoupper;
use function substr;

/**
 * The DiffGenerator class is responsible for comparing two Doctrine\DBAL\Schema\Schema instances and generating a
 * migration class with the SQL statements needed to migrate from one schema to the other.
 *
 * @internal
 */
class DiffGenerator
{
    /** @param AbstractSchemaManager<AbstractPlatform> $schemaManager */
    public function __construct(
        private readonly DBALConfiguration $dbalConfiguration,
        private readonly AbstractSchemaManager $schemaManager,
        private readonly SchemaProvider $schemaProvider,
        private readonly AbstractPlatform $platform,
        private readonly Generator $migrationGenerator,
        private readonly SqlGenerator $migrationSqlGenerator,
        private readonly SchemaProvider $emptySchemaProvider,
    ) {
    }

    /** @throws NoChangesDetected */
    public function generate(
        string $fqcn,
        string|null $filterExpression,
        bool $formatted = false,
        bool|null $nowdocOutput = null,
        int $lineLength = 120,
        bool $checkDbPlatform = true,
        bool $fromEmptySchema = false,
    ): string {
        if ($filterExpression !== null) {
            $this->dbalConfiguration->setSchemaAssetsFilter(
                static function ($assetName) use ($filterExpression) {
                    if ($assetName instanceof NamedObject || $assetName instanceof OptionallyNamedObject) {
                        if ($assetName->getObjectName() === null) {
                            return false;
                        }

                        $assetName = $assetName->getObjectName()->toString();
                    } elseif ($assetName instanceof AbstractAsset) {
                        /** @phpstan-ignore method.deprecated */
                        $assetName = $assetName->getName();
                    }

                    return preg_match($filterExpression, $assetName);
                },
            );
        }

        $fromSchema = $fromEmptySchema
            ? $this->createEmptySchema()
            : $this->createFromSchema();

        $toSchema = $this->nameForeignKeys($this->createToSchema());

        // prior to DBAL 4.0, the schema name was set to the first element in the search path,
        // which is not necessarily the default schema name
        if (
            ! method_exists($this->schemaManager, 'getSchemaSearchPaths')
            && $this->platform->supportsSchemas()
        ) {
            /** @phpstan-ignore method.deprecated */
            $defaultNamespace = $toSchema->getName();
            if ($defaultNamespace !== '') {
                /* @phpstan-ignore method.deprecated */
                $toSchema->createNamespace($defaultNamespace);
            }
        }

        if (class_exists(ComparatorConfig::class)) {
            $comparator = $this->schemaManager->createComparator((new ComparatorConfig())->withReportModifiedIndexes(false));
        } else {
            $comparator = $this->schemaManager->createComparator();
        }

        $upSql = $this->platform->getAlterSchemaSQL($comparator->compareSchemas($fromSchema, $toSchema));

        $up = $this->migrationSqlGenerator->generate(
            $upSql,
            $formatted,
            $nowdocOutput,
            $lineLength,
            $checkDbPlatform,
        );

        $downSql = $this->platform->getAlterSchemaSQL($comparator->compareSchemas($toSchema, $fromSchema));

        $down = $this->migrationSqlGenerator->generate(
            $downSql,
            $formatted,
            $nowdocOutput,
            $lineLength,
            $checkDbPlatform,
        );

        if ($up === '' && $down === '') {
            throw NoChangesDetected::new();
        }

        return $this->migrationGenerator->generateMigration(
            $fqcn,
            $up,
            $down,
        );
    }

    private function createEmptySchema(): Schema
    {
        return $this->emptySchemaProvider->createSchema();
    }

    private function createFromSchema(): Schema
    {
        return $this->schemaManager->introspectSchema();
    }

    private function createToSchema(): Schema
    {
        $toSchema = $this->schemaProvider->createSchema();

        $schemaAssetsFilter = $this->dbalConfiguration->getSchemaAssetsFilter();

        if ($schemaAssetsFilter !== null) {
            foreach ($toSchema->getTables() as $table) {
                /** @phpstan-ignore instanceof.alwaysTrue */
                if ($table instanceof NamedObject) {
                    $tableName = $table->getObjectName()->toString();
                } else {
                    $tableName = $table->getName();
                }

                if ($schemaAssetsFilter($tableName)) {
                    continue;
                }

                // @phpstan-ignore-next-line function.alreadyNarrowedType
                if (method_exists(Schema::class, 'editor')) { // doctrine/dbal >= 4.5
                    $toSchema = $toSchema->edit()->dropTable($table->getObjectName())->create();
                } else {
                    // @phpstan-ignore-next-line method.deprecated
                    $toSchema->dropTable($tableName);
                }
            }
        }

        return $toSchema;
    }

    /**
     * Names the foreign keys that have no name. Otherwise, the database would choose the names when executing the "up"
     * migration, and the "down" migration would not know what to drop.
     */
    private function nameForeignKeys(Schema $schema): Schema
    {
        // @phpstan-ignore-next-line function.alreadyNarrowedType
        if (! method_exists(Schema::class, 'edit')) { // doctrine/dbal < 4.5
            return $schema;
        }

        foreach ($schema->getTables() as $table) {
            $foreignKeys      = array_values($table->getForeignKeys());
            $namedForeignKeys = array_map(
                fn (ForeignKeyConstraint $foreignKey): ForeignKeyConstraint => $foreignKey->getObjectName() === null
                    ? $foreignKey->edit()->setUnquotedName($this->generateForeignKeyName($table, $foreignKey))->create()
                    : $foreignKey,
                $foreignKeys,
            );

            if ($namedForeignKeys === $foreignKeys) {
                continue;
            }

            $schema = $schema->edit()
                ->modifyTable(
                    $table->getObjectName(),
                    static function (TableEditor $editor) use ($namedForeignKeys): void {
                        $editor->setForeignKeyConstraints(...$namedForeignKeys);
                    },
                )
                ->create();
        }

        return $schema;
    }

    /**
     * Generates the name that DBAL gives to the foreign keys created without the editors.
     *
     * @return non-empty-string
     */
    private function generateForeignKeyName(Table $table, ForeignKeyConstraint $foreignKey): string
    {
        $tableName = $table->getObjectName();
        $qualifier = $tableName->getQualifier();
        $names     = [
            ($qualifier !== null ? $qualifier->getValue() . '.' : '') . $tableName->getUnqualifiedName()->getValue(),
        ];

        foreach ($foreignKey->getReferencingColumnNames() as $columnName) {
            $names[] = $columnName->getIdentifier()->getValue();
        }

        $hash = implode('', array_map(static fn (string $name): string => dechex(crc32($name)), $names));

        return substr('FK_' . strtoupper($hash), 0, $this->platform->getMaxIdentifierLength());
    }
}
