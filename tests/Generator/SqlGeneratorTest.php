<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Generator;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Generator\SqlGenerator;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\SqlFormatter\NullHighlighter;
use Doctrine\SqlFormatter\SqlFormatter;
use PHPUnit\Framework\TestCase;

use function class_exists;
use function explode;
use function implode;
use function sprintf;
use function str_repeat;

// DBAL 3 compatibility
class_exists('Doctrine\DBAL\Platforms\SqlitePlatform');

final class SqlGeneratorTest extends TestCase
{
    private Configuration $configuration;
    private SqlGenerator $migrationSqlGenerator;

    /** @var string[] */
    private array $sql;

    private TableMetadataStorageConfiguration $metadataConfig;

    public function testGenerate(): void
    {
        $configuration = new Configuration();
        $platform      = new SQLitePlatform();

        $configuration->setMetadataStorageConfiguration($this->metadataConfig);
        $migrationSqlGenerator = new SqlGenerator($configuration, $platform);
        $configuration->setCheckDatabasePlatform(true);

        // SqlitePlatform on DBAL 3, SQLitePlatform on DBAL >= 4
        $expectedPlatform = $platform::class;

        $expectedCode = $this->prepareGeneratedCode(
            <<<CODE
                \$this->abortIf(
                    !\$this->connection->getDatabasePlatform() instanceof \\$expectedPlatform,
                    "Migration can only be executed safely on '\\$expectedPlatform'."
                );

                \$this->addSql('SELECT 1');
                \$this->addSql('SELECT 2');
                \$this->addSql(<<<'SQL'
                    %s
                SQL);
                CODE,
        );

        $code = $migrationSqlGenerator->generate($this->sql, true, null, 80);

        self::assertSame($expectedCode, $code);
    }

    public function testGenerationWithoutFormatting(): void
    {
        $this->configuration->setCheckDatabasePlatform(true);

        $expectedCode = $this->prepareGeneratedCode(
            <<<'CODE'
                $this->addSql('SELECT 1');
                $this->addSql('SELECT 2');
                $this->addSql('%s');
                CODE,
            formatted: false,
        );

        $code = $this->migrationSqlGenerator->generate($this->sql, false, null, 80, false);
        self::assertSame($expectedCode, $code);
    }

    public function testGenerationWithNowDocOutput(): void
    {
        $this->configuration->setCheckDatabasePlatform(true);

        $expectedCode = $this->prepareGeneratedCode(
            <<<'CODE'
                $this->addSql(<<<'SQL'
                    SELECT 1
                SQL);
                $this->addSql(<<<'SQL'
                    SELECT 2
                SQL);
                $this->addSql(<<<'SQL'
                    %s
                SQL);
                CODE,
            formatted: false,
        );

        $code = $this->migrationSqlGenerator->generate($this->sql, false, true, 80, false);
        self::assertSame($expectedCode, $code);
    }

    public function testGenerationWithNoNowDocFormatting(): void
    {
        $this->configuration->setCheckDatabasePlatform(true);

        $expectedCode = $this->prepareGeneratedCode(
            <<<'CODE'
                $this->addSql('SELECT 1');
                $this->addSql('SELECT 2');
                $this->addSql('%s');
                CODE,
            formatted: true,
            nowdoc: false,
        );

        $code = $this->migrationSqlGenerator->generate($this->sql, true, false, 80, false);

        self::assertSame($expectedCode, $code);
    }

    public function testGenerationWithoutCheckingDatabasePlatform(): void
    {
        $this->configuration->setCheckDatabasePlatform(true);

        $expectedCode = $this->prepareGeneratedCode(
            <<<'CODE'
                $this->addSql('SELECT 1');
                $this->addSql('SELECT 2');
                $this->addSql(<<<'SQL'
                    %s
                SQL);
                CODE,
        );

        $code = $this->migrationSqlGenerator->generate($this->sql, true, null, 80, false);

        self::assertSame($expectedCode, $code);
    }

    public function testGenerationWithoutCheckingDatabasePlatformWithConfiguration(): void
    {
        $this->configuration->setCheckDatabasePlatform(false);

        $expectedCode = $this->prepareGeneratedCode(
            <<<'CODE'
                $this->addSql('SELECT 1');
                $this->addSql('SELECT 2');
                $this->addSql(<<<'SQL'
                    %s
                SQL);
                CODE,
        );

        $code = $this->migrationSqlGenerator->generate($this->sql, true, null, 80);

        self::assertSame($expectedCode, $code);
    }

    public function testGenerationKeepsQueriesThatOnlyContainTheMetadataTableName(): void
    {
        $this->metadataConfig->setTableName('migrations');

        $code = $this->migrationSqlGenerator->generate(
            [
                'ALTER TABLE media DROP dam_migrationStatus',
                'CREATE TABLE migrations_audit (id INT NOT NULL)',
                'DROP TABLE migrations',
                'ALTER TABLE "Migrations" ADD executed_at DATETIME DEFAULT NULL',
                'ALTER TABLE public.migrations ADD version VARCHAR(191) NOT NULL',
            ],
            false,
            false,
            120,
            false,
        );

        self::assertSame(
            "\$this->addSql('ALTER TABLE media DROP dam_migrationStatus');\n\$this->addSql('CREATE TABLE migrations_audit (id INT NOT NULL)');",
            $code,
        );
    }

    public function testGenerationSkipsQueriesForSchemaQualifiedMetadataTable(): void
    {
        $this->metadataConfig->setTableName('public.migrations');

        $code = $this->migrationSqlGenerator->generate(
            [
                'DROP TABLE public.migrations',
                'CREATE TABLE public.migrations_audit (id INT NOT NULL)',
            ],
            false,
            false,
            120,
            false,
        );

        self::assertSame(
            "\$this->addSql('CREATE TABLE public.migrations_audit (id INT NOT NULL)');",
            $code,
        );
    }

    protected function setUp(): void
    {
        $this->configuration = new Configuration();
        $platform            = self::createStub(AbstractPlatform::class);

        $this->metadataConfig = new TableMetadataStorageConfiguration();
        $this->configuration->setMetadataStorageConfiguration($this->metadataConfig);
        $this->migrationSqlGenerator = new SqlGenerator(
            $this->configuration,
            $platform,
        );
    }

    private function prepareGeneratedCode(string $expectedCode, bool $formatted = true, bool $nowdoc = true): string
    {
        $this->sql = [
            'SELECT 1',
            'SELECT 2',
            'UPDATE table SET value = 1 WHERE name = 2 and value = 1 and field = 2 and active = 1',
            'SELECT * FROM migrations_table_name',
        ];

        $this->metadataConfig->setTableName('migrations_table_name');

        if ($formatted) {
            $formattedSql = (new SqlFormatter(new NullHighlighter()))->format($this->sql[2], '    ');
            if ($nowdoc) {
                $formattedSql = implode(
                    "\n" . str_repeat(' ', 4),
                    explode("\n", $formattedSql),
                );
            }

            return sprintf($expectedCode, $formattedSql);
        }

        return sprintf(
            $expectedCode,
            $this->sql[2],
        );
    }
}
