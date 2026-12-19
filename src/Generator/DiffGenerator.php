<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Generator;

use Doctrine\DBAL\Configuration as DBALConfiguration;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\OptionallyNamedObject;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Generator\Exception\NoChangesDetected;
use Doctrine\Migrations\Provider\SchemaProvider;
use ReflectionProperty;

use function class_exists;
use function method_exists;
use function preg_match;
use function strtolower;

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

        $toSchema = $this->createToSchema();

        // DBAL 4 removed getSchemaSearchPaths(), so this block runs on DBAL 4, not "prior to DBAL 4.0"
        // as the old comment claimed. The metadata schema must declare the default namespace, the same
        // way introspectSchema() declares the namespaces of the database schema, otherwise the reverse
        // diff emits a spurious CREATE SCHEMA in down().
        if (
            ! method_exists($this->schemaManager, 'getSchemaSearchPaths')
            && $this->platform->supportsSchemas()
        ) {
            $defaultNamespace = $this->schemaManager->createSchemaConfig()->getName();
            if ($defaultNamespace !== null) {
                // DBAL >= 4.5 deprecated Schema::createNamespace() and the $namespaces constructor
                // argument, but the comparator still matches on getNamespaces(), so populate the
                // private $namespaces directly, the only remaining way.
                $namespaces                                = (new ReflectionProperty(Schema::class, 'namespaces'))->getValue($toSchema);
                $namespaces[strtolower($defaultNamespace)] = $defaultNamespace;
                (new ReflectionProperty(Schema::class, 'namespaces'))->setValue($toSchema, $namespaces);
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
}
