<?php

declare(strict_types=1);

namespace Doctrine\Migrations\Tests\Version;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Event\MigrationsVersionEventArgs;
use Doctrine\Migrations\EventDispatcher;
use Doctrine\Migrations\Events;
use Doctrine\Migrations\Metadata\MigrationPlan;
use Doctrine\Migrations\Metadata\Storage\MetadataStorage;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\ParameterFormatter;
use Doctrine\Migrations\Provider\SchemaDiffProvider;
use Doctrine\Migrations\Query\Query;
use Doctrine\Migrations\Tests\LogUtil;
use Doctrine\Migrations\Tests\Version\Fixture\EmptyTestMigration;
use Doctrine\Migrations\Tests\Version\Fixture\VersionExecutorTestMigration;
use Doctrine\Migrations\Version\DbalExecutor;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\State;
use Doctrine\Migrations\Version\Version;
use Exception;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\Test\TestLogger;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Stopwatch\StopwatchEvent;
use Symfony\Component\Stopwatch\StopwatchPeriod;
use Throwable;

#[AllowMockObjectsWithoutExpectations]
class ExecutorTest extends TestCase
{
    use LogUtil;

    /** @var Connection&MockObject */
    private Connection $connection;

    /** @var SchemaDiffProvider&Stub */
    private SchemaDiffProvider $schemaDiffProvider;

    /** @var ParameterFormatter&Stub */
    private ParameterFormatter $parameterFormatter;

    /** @var Stopwatch&Stub */
    private Stopwatch $stopwatch;

    private DbalExecutor $versionExecutor;

    private Version $version;

    private VersionExecutorTestMigration $migration;

    private TestLogger $logger;

    private EventDispatcher $eventDispatcher;

    private EventManager $eventManager;

    private MockObject $metadataStorage;

    public function testAddSql(): void
    {
        $query = new Query('SELECT 1', [1], [2]);
        $this->versionExecutor->addSql($query);

        self::assertCount(1, $this->versionExecutor->getSql());
        self::assertSame($query, $this->versionExecutor->getSql()[0]);
    }

    public function testExecuteWithNoQueries(): void
    {
        $migratorConfiguration = new MigratorConfiguration();

        $migration = new EmptyTestMigration($this->connection, $this->logger);
        $version   = new Version('xx');
        $plan      = new MigrationPlan($version, $migration, Direction::UP);

        $result = $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        $queries = $result->getSql();
        self::assertCount(0, $queries);

        self::assertSame(0.1, $result->getTime());
        self::assertSame(State::NONE, $result->getState());

        self::assertSame([
            '++ migrating xx',
            'Migration xx was executed but did not result in any SQL statements.',
            'Migration xx migrated (took 100ms, used 100 memory)',
        ], $this->getInterpolatedLogRecords($this->logger));
    }

    public function testExecuteUp(): void
    {
        $this->metadataStorage
            ->expects(self::once())
            ->method('complete')->willReturnCallback(static function (ExecutionResult $result): void {
                self::assertSame(Direction::UP, $result->getDirection());
                self::assertNotNull($result->getTime());
                self::assertNotNull($result->getExecutedAt());
            });

        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $result = $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        $queries = $result->getSql();
        self::assertCount(2, $queries);
        self::assertSame('SELECT 1', $queries[0]->getStatement());
        self::assertSame([1], $queries[0]->getParameters());
        self::assertSame([3], $queries[0]->getTypes());

        self::assertSame('SELECT 2', $queries[1]->getStatement());
        self::assertSame([], $queries[1]->getParameters());
        self::assertSame([], $queries[1]->getTypes());

        self::assertNotNull($result->getTime());
        self::assertSame(State::NONE, $result->getState());
        self::assertTrue($this->migration->preUpExecuted);
        self::assertTrue($this->migration->postUpExecuted);
        self::assertFalse($this->migration->preDownExecuted);
        self::assertFalse($this->migration->postDownExecuted);

        self::assertSame([
            0 => '++ migrating test',
            1 => 'SELECT 1 ',
            2 => 'Query took 100ms',
            3 => 'SELECT 2 ',
            4 => 'Query took 100ms',
            5 => 'Migration test migrated (took 100ms, used 100 memory)',
        ], $this->getInterpolatedLogRecords($this->logger));
    }

    #[Test]
    public function executeUpShouldAppendDescriptionWhenItIsNotEmpty(): void
    {
        $this->migration->setDescription('testing');

        $plan                  = new MigrationPlan($this->version, $this->migration, Direction::UP);
        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $this->versionExecutor->execute($plan, $migratorConfiguration);

        self::assertSame('++ migrating test (testing)', $this->getInterpolatedLogRecords($this->logger)[0]);
    }

    public function testExecuteDown(): void
    {
        $this->metadataStorage
            ->expects(self::once())
            ->method('complete')->willReturnCallback(static function (ExecutionResult $result): void {
                self::assertSame(Direction::DOWN, $result->getDirection());
                self::assertNotNull($result->getTime());
                self::assertNotNull($result->getExecutedAt());
            });

        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::DOWN);

        $result = $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        $queries = $result->getSql();
        self::assertCount(2, $queries);
        self::assertSame('SELECT 3', $queries[0]->getStatement());
        self::assertSame([5], $queries[0]->getParameters());
        self::assertSame([7], $queries[0]->getTypes());

        self::assertSame('SELECT 4', $queries[1]->getStatement());
        self::assertSame([6], $queries[1]->getParameters());
        self::assertSame([8], $queries[1]->getTypes());

        self::assertNotNull($result->getTime());
        self::assertSame(State::NONE, $result->getState());
        self::assertFalse($this->migration->preUpExecuted);
        self::assertFalse($this->migration->postUpExecuted);
        self::assertTrue($this->migration->preDownExecuted);
        self::assertTrue($this->migration->postDownExecuted);

        self::assertSame([
            0 => '++ reverting test',
            1 => 'SELECT 3 ',
            2 => 'Query took 100ms',
            3 => 'SELECT 4 ',
            4 => 'Query took 100ms',
            5 => 'Migration test reverted (took 100ms, used 100 memory)',
        ], $this->getInterpolatedLogRecords($this->logger));
    }

    public function testExecuteDryRun(): void
    {
        $this->metadataStorage
            ->expects(self::never())
            ->method('complete');

        $this->metadataStorage
            ->expects(self::once())
            ->method('getSql')->willReturnCallback(static function (ExecutionResult $result): iterable {
                self::assertSame(Direction::UP, $result->getDirection());

                yield new Query('INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUE (' . $result->getVersion() . ', NOW(), 0)');
            });

        $this->connection
            ->expects(self::never())
            ->method('executeQuery');

        $this->connection
            ->expects(self::never())
            ->method('executeStatement');

        $migratorConfiguration = (new MigratorConfiguration())
            ->setDryRun(true)
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $result = $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        $queries = $result->getSql();

        self::assertCount(3, $queries);
        self::assertSame('SELECT 1', $queries[0]->getStatement());
        self::assertSame([1], $queries[0]->getParameters());
        self::assertSame([3], $queries[0]->getTypes());

        self::assertSame('SELECT 2', $queries[1]->getStatement());
        self::assertSame([], $queries[1]->getParameters());
        self::assertSame([], $queries[1]->getTypes());

        self::assertSame('INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUE (' . $result->getVersion() . ', NOW(), 0)', $queries[2]->getStatement());
        self::assertSame([], $queries[2]->getParameters());
        self::assertSame([], $queries[2]->getTypes());

        self::assertNotNull($result->getTime());
        self::assertSame(State::NONE, $result->getState());
        self::assertTrue($this->migration->preUpExecuted);
        self::assertTrue($this->migration->postUpExecuted);
        self::assertFalse($this->migration->preDownExecuted);
        self::assertFalse($this->migration->postDownExecuted);

        self::assertSame([
            '++ migrating test',
            'SELECT 1 ',
            'SELECT 2 ',
            'Migration test migrated (took 100ms, used 100 memory)',
        ], $this->getInterpolatedLogRecords($this->logger));
    }

    public function testSkipMigration(): void
    {
        $this->metadataStorage
            ->expects(self::never())
            ->method('complete');

        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $listener = new class () {
            public bool $onMigrationsVersionExecuting = false;
            public bool $onMigrationsVersionExecuted  = false;
            public bool $onMigrationsVersionSkipped   = false;

            public function onMigrationsVersionExecuting(): void
            {
                $this->onMigrationsVersionExecuting = true;
            }

            public function onMigrationsVersionExecuted(): void
            {
                $this->onMigrationsVersionExecuted = true;
            }

            public function onMigrationsVersionSkipped(): void
            {
                $this->onMigrationsVersionSkipped = true;
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuting, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionSkipped, $listener);

        $plan                  = new MigrationPlan($this->version, $this->migration, Direction::UP);
        $this->migration->skip = true;

        $result = $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        self::assertTrue($result->isSkipped());
        self::assertSame([], $result->getSql());
        self::assertSame(State::EXEC, $result->getState());
        self::assertTrue($this->migration->preUpExecuted);
        self::assertFalse($this->migration->postUpExecuted);
        self::assertFalse($this->migration->preDownExecuted);
        self::assertFalse($this->migration->postDownExecuted);

        self::assertFalse($listener->onMigrationsVersionExecuted);
        self::assertTrue($listener->onMigrationsVersionSkipped);
        self::assertTrue($listener->onMigrationsVersionExecuting);
    }

    public function testMigrationEvents(): void
    {
        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $listener = new class () {
            public bool $onMigrationsVersionExecuting = false;
            public bool $onMigrationsVersionExecuted  = false;

            public function onMigrationsVersionExecuting(): void
            {
                $this->onMigrationsVersionExecuting = true;
            }

            public function onMigrationsVersionExecuted(): void
            {
                $this->onMigrationsVersionExecuted = true;
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuting, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);

        $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );
        self::assertTrue($listener->onMigrationsVersionExecuted);
        self::assertTrue($listener->onMigrationsVersionExecuting);
    }

    public function testMigrationExecutedEventHasExecutedSql(): void
    {
        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $listener = new class () {
            /** @var array<Query>|null */
            public array|null $executedSql = null;

            public function onMigrationsVersionExecuted(MigrationsVersionEventArgs $eventArgs): void
            {
                $this->executedSql = $eventArgs->getPlan()->getResult()?->getSql();
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);

        $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        self::assertNotNull($listener->executedSql);
        self::assertCount(2, $listener->executedSql);
        self::assertSame('SELECT 1', $listener->executedSql[0]->getStatement());
        self::assertSame([1], $listener->executedSql[0]->getParameters());
        self::assertSame([3], $listener->executedSql[0]->getTypes());
        self::assertSame('SELECT 2', $listener->executedSql[1]->getStatement());
    }

    public function testDryRunMigrationExecutedEventHasExecutedSql(): void
    {
        $this->metadataStorage
            ->expects(self::once())
            ->method('getSql')
            ->willReturnCallback(static function (ExecutionResult $result): iterable {
                yield new Query('INSERT INTO doctrine_migration_versions (version) VALUES (' . $result->getVersion() . ')');
            });

        $migratorConfiguration = (new MigratorConfiguration())
            ->setDryRun(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $listener = new class () {
            /** @var array<Query>|null */
            public array|null $executedSql = null;

            public function onMigrationsVersionExecuted(MigrationsVersionEventArgs $eventArgs): void
            {
                $this->executedSql = $eventArgs->getPlan()->getResult()?->getSql();
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);

        $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        self::assertNotNull($listener->executedSql);
        self::assertCount(3, $listener->executedSql);
        self::assertSame('SELECT 1', $listener->executedSql[0]->getStatement());
        self::assertSame('SELECT 2', $listener->executedSql[1]->getStatement());
        self::assertSame('INSERT INTO doctrine_migration_versions (version) VALUES (test)', $listener->executedSql[2]->getStatement());
    }

    public function testErrorMigration(): void
    {
        $this->metadataStorage
            ->expects(self::never())
            ->method('complete');

        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan                   = new MigrationPlan($this->version, $this->migration, Direction::UP);
        $this->migration->error = true;

        $listener = new class () {
            public bool $onMigrationsVersionExecuting = false;
            public bool $onMigrationsVersionExecuted  = false;
            public bool $onMigrationsVersionSkipped   = false;

            public function onMigrationsVersionExecuting(): void
            {
                $this->onMigrationsVersionExecuting = true;
            }

            public function onMigrationsVersionExecuted(): void
            {
                $this->onMigrationsVersionExecuted = true;
            }

            public function onMigrationsVersionSkipped(): void
            {
                $this->onMigrationsVersionSkipped = true;
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuting, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionSkipped, $listener);

        $migrationSucceed = false;
        try {
            $this->versionExecutor->execute(
                $plan,
                $migratorConfiguration,
            );
            $migrationSucceed = true;
        } catch (Throwable) {
            self::assertFalse($listener->onMigrationsVersionExecuted);
            self::assertTrue($listener->onMigrationsVersionSkipped);
            self::assertTrue($listener->onMigrationsVersionExecuting);

            $result = $plan->getResult();
            self::assertNotNull($result);
            self::assertSame([], $result->getSql());
            self::assertSame([], $result->getSql());
            self::assertSame(State::EXEC, $result->getState());
            self::assertTrue($this->migration->preUpExecuted);
            self::assertFalse($this->migration->postUpExecuted);
            self::assertFalse($this->migration->preDownExecuted);
            self::assertFalse($this->migration->postDownExecuted);
        }

        self::assertFalse($migrationSucceed);
    }

    public function testChangesNotCommittedIfMetadataFailure(): void
    {
        $this->metadataStorage
            ->expects(self::once())
            ->method('complete')
            ->willThrowException(new Exception('foo'));

        $this->connection
            ->expects(self::never())
            ->method('commit');

        $this->connection
            ->expects(self::once())
            ->method('rollBack');

        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::UP);

        $listener = new class () {
            public bool $onMigrationsVersionExecuting = false;
            public bool $onMigrationsVersionExecuted  = false;
            public bool $onMigrationsVersionSkipped   = false;

            public function onMigrationsVersionExecuting(): void
            {
                $this->onMigrationsVersionExecuting = true;
            }

            public function onMigrationsVersionExecuted(): void
            {
                $this->onMigrationsVersionExecuted = true;
            }

            public function onMigrationsVersionSkipped(): void
            {
                $this->onMigrationsVersionSkipped = true;
            }
        };
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuting, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionExecuted, $listener);
        $this->eventManager->addEventListener(Events::onMigrationsVersionSkipped, $listener);

        $migrationSucceed = false;
        try {
            $this->versionExecutor->execute(
                $plan,
                $migratorConfiguration,
            );
            $migrationSucceed = true;
        } catch (Throwable) {
            self::assertFalse($listener->onMigrationsVersionExecuted);
            self::assertTrue($listener->onMigrationsVersionSkipped);
            self::assertTrue($listener->onMigrationsVersionExecuting);

            $result = $plan->getResult();
            self::assertNotNull($result);
            self::assertSame([], $result->getSql());
            self::assertSame([], $result->getSql());
            self::assertSame(State::POST, $result->getState());
            self::assertTrue($this->migration->preUpExecuted);
            self::assertTrue($this->migration->postUpExecuted);
            self::assertFalse($this->migration->preDownExecuted);
            self::assertFalse($this->migration->postDownExecuted);
        }

        self::assertFalse($migrationSucceed);
    }

    #[Test]
    public function executeDownShouldAppendDescriptionWhenItIsNotEmpty(): void
    {
        $migratorConfiguration = (new MigratorConfiguration())
            ->setTimeAllQueries(true);

        $plan = new MigrationPlan($this->version, $this->migration, Direction::DOWN);

        $this->versionExecutor->execute(
            $plan,
            $migratorConfiguration,
        );

        self::assertSame('++ reverting test', $this->getInterpolatedLogRecords($this->logger)[0]);
    }

    protected function setUp(): void
    {
        // use FutureMetadataStorage until getSql is added to MetadataStorage interface
        $this->metadataStorage = $this->createMock(FutureMetadataStorage::class);

        $this->connection         = $this->createMock(Connection::class);
        $this->schemaDiffProvider = self::createStub(SchemaDiffProvider::class);
        $this->parameterFormatter = self::createStub(ParameterFormatter::class);

        $this->eventManager    = new EventManager();
        $this->eventDispatcher = new EventDispatcher($this->connection, $this->eventManager);

        $this->stopwatch = self::createStub(Stopwatch::class);
        $this->logger    = new TestLogger();

        $this->versionExecutor = new DbalExecutor(
            $this->metadataStorage,
            $this->eventDispatcher,
            $this->connection,
            $this->schemaDiffProvider,
            $this->logger,
            $this->parameterFormatter,
            $this->stopwatch,
        );

        $this->version = new Version('test');

        $this->migration = new VersionExecutorTestMigration($this->connection, $this->logger);

        $stopwatchEvent = $this->createMock(StopwatchEvent::class);

        $this->stopwatch->method('start')
            ->willReturn($stopwatchEvent);

        $stopwatchEvent->method('stop');

        $stopwatchEvent->method('getDuration')
            ->willReturn(100);

        $stopwatchEvent->method('getMemory')
            ->willReturn(100);

        $stopWatchPeriod = $this->createMock(StopwatchPeriod::class);
        $stopWatchPeriod->method('getDuration')
            ->willReturn(100);
        $stopWatchPeriod->method('getMemory')
            ->willReturn(100);

        $stopwatchEvent->method('getPeriods')
            ->willReturn([$stopWatchPeriod]);
    }
}

interface FutureMetadataStorage extends MetadataStorage
{
    /** @return iterable<Query> */
    public function getSql(ExecutionResult $result): iterable;
}
