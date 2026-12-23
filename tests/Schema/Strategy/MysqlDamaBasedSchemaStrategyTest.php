<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema\Strategy;

use ArrayObject;
use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\IdentifierQuoter;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\MysqlDamaBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SchemaStatements;
use Brainbits\FunctionalTestHelpers\Snapshot\SnapshotTrait;
use Brainbits\FunctionalTestHelpers\Tests\Schema\Tables;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\MySQLSchemaManager;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_values;
use function func_get_arg;
use function func_get_args;
use function restore_error_handler;
use function Safe\preg_match;
use function set_error_handler;
use function str_starts_with;

use const E_USER_WARNING;

#[CoversClass(MysqlDamaBasedSchemaStrategy::class)]
#[CoversClass(IdentifierQuoter::class)]
#[CoversClass(SchemaStatements::class)]
final class MysqlDamaBasedSchemaStrategyTest extends TestCase
{
    use SnapshotTrait;

    private MySQLPlatform $platform;
    private MySQLSchemaManager&Stub $schemaManager;
    private SchemaBuilder $schemaBuilder;

    protected function setUp(): void
    {
        $this->platform = new MySQLPlatform();
        $this->schemaManager = $this->createStub(MySQLSchemaManager::class);

        $this->schemaBuilder = $this->createSchemaBuilder();
        $this->schemaBuilder->foo();
    }

    public function testApplySchema(): void
    {
        /** @phpstan-var ArrayObject<string, mixed[]> $queryLog */
        $queryLog = new ArrayObject();

        $this->schemaManager->method('introspectTableNames')
            ->willReturnCallback(
                static function () use ($queryLog) {
                    $result = [];

                    $queryLog[] = [
                        'function' => 'introspectTableNames()',
                        'parameters' => func_get_args(),
                        'result' => $result,
                    ];

                    return $result;
                },
            );

        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')
            ->willReturn(['driver' => 'pdo_mysql']);
        $connection->method('getDatabasePlatform')
            ->willReturn($this->platform);
        $connection->method('createSchemaManager')
            ->willReturn($this->schemaManager);
        $connection->method('executeStatement')
            ->willReturnCallback(
                static function () use ($queryLog): int {
                    $queryLog[] = ['statement' => func_get_arg(0)];

                    return 0;
                },
            );
        $connection->method('executeQuery')
            ->willReturnCallback(
                static function () use ($queryLog, $connection) {
                    $query = func_get_arg(0);
                    $parameters = func_get_arg(1);
                    $result = [];

                    $queryLog[] = ['query' => $query, 'parameters' => $parameters, 'result' => $result];

                    return new Result(self::createArrayResult($result), $connection);
                },
            );

        $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
        $strategy->applySchema($this->schemaBuilder, $connection);

        $this->assertMatchesArraySnapshot($queryLog->getArrayCopy());
    }

    public function testExistingTablesAreDroppedBeforeCreatingFreshSchema(): void
    {
        $schemaManager = $this->createMock(MySQLSchemaManager::class);
        $this->schemaManager = $schemaManager;

        /** @phpstan-var ArrayObject<string, mixed[]> $queryLog */
        $queryLog = new ArrayObject();

        $schemaManager->expects($this->once())
            ->method('introspectTableNames')
            ->willReturnCallback(static function () use ($queryLog) {
                $result = ['old_table_1', 'old_table_2'];

                $queryLog[] = [
                    'function' => 'introspectTableNames()',
                    'parameters' => func_get_args(),
                    'result' => $result,
                ];

                return array_map(OptionallyQualifiedName::unquoted(...), $result);
            });

        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')
            ->willReturn(['driver' => 'pdo_mysql']);
        $connection->method('getDatabasePlatform')
            ->willReturn($this->platform);
        $connection->method('createSchemaManager')
            ->willReturn($schemaManager);
        $connection->method('executeStatement')
            ->willReturnCallback(
                static function () use ($queryLog): int {
                    $queryLog[] = ['statement' => func_get_arg(0)];

                    return 0;
                },
            );
        $connection->method('executeQuery')
            ->willReturnCallback(
                static function () use ($queryLog, $connection) {
                    $query = func_get_arg(0);
                    $parameters = func_get_arg(1);
                    $result = [];

                    if (str_starts_with($query, 'SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')) {
                        // two old tables exists
                        $result = [['name' => 'old_table_1'], ['name' => 'old_table_2']];
                    } elseif (preg_match('/SELECT.*CONSTRAINT_NAME.*old_table_1/', $query)) {
                        // "old_table_1" has two constraints
                        $result = [['name' => 'constraint_1'], ['name' => 'constraint_2']];
                    }

                    $queryLog[] = ['query' => $query, 'parameters' => $parameters, 'result' => $result];

                    return new Result(self::createArrayResult($result), $connection);
                },
            );

        $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
        $strategy->applySchema($this->schemaBuilder, $connection);

        $this->assertMatchesArraySnapshot($queryLog->getArrayCopy());
    }

    public function testSchemaIsReadFromCacheIfDatabaseAndCacheExists(): void
    {
        /** @phpstan-var ArrayObject<string, mixed[]> $queryLog */
        $queryLog = new ArrayObject();

        $this->schemaManager->method('introspectTableNames')
            ->willReturnCallback(
                static function () use ($queryLog) {
                    $result = [];

                    $queryLog[] = [
                        'function' => 'introspectTableNames()',
                        'parameters' => func_get_args(),
                        'result' => $result,
                    ];

                    return $result;
                },
            );

        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')
            ->willReturn(['driver' => 'pdo_mysql']);
        $connection->method('getDatabasePlatform')
            ->willReturn(new MySQLPlatform());
        $connection->method('createSchemaManager')
            ->willReturn($this->schemaManager);
        $connection->method('executeStatement')
            ->willReturnCallback(
                static function () use ($queryLog): int {
                    $queryLog[] = ['statement' => func_get_arg(0)];

                    return 0;
                },
            );
        $connection->method('executeQuery')
            ->willReturnCallback(
                static function () use ($queryLog, $connection) {
                    $query = func_get_arg(0);
                    $parameters = func_get_arg(1);
                    $result = [];

                    $queryLog[] = ['query' => $query, 'parameters' => $parameters, 'result' => $result];

                    return new Result(self::createArrayResult($result), $connection);
                },
            );

        $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
        $strategy->applySchema($this->schemaBuilder, $connection);

        $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: false);
        $strategy->applySchema($this->schemaBuilder, $connection);

        $this->assertMatchesArraySnapshot($queryLog->getArrayCopy());
    }

    public function testResetSequences(): void
    {
        /** @phpstan-var ArrayObject<string, mixed[]> $queryLog */
        $queryLog = new ArrayObject();

        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')
            ->willReturn(['driver' => 'pdo_mysql']);
        $connection->method('getDatabase')
            ->willReturn('database_name');
        $connection->method('getDatabasePlatform')
            ->willReturn($this->platform);
        $connection->method('executeStatement')
            ->willReturnCallback(
                static function () use ($queryLog): int {
                    $queryLog[] = ['statement' => func_get_arg(0)];

                    return 0;
                },
            );
        $connection->method('executeQuery')
            ->willReturnCallback(
                static function () use ($queryLog, $connection) {
                    $query = func_get_arg(0);
                    $parameters = func_get_arg(1);

                    $result = [];

                    // phpcs:ignore Generic.Files.LineLength.TooLong
                    if ($query === 'SELECT `TABLE_NAME` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :table AND `AUTO_INCREMENT` > 1') {
                        $result = [['TABLE_NAME' => 'foo']];
                    }

                    $queryLog[] = ['query' => $query, 'parameters' => $parameters, 'result' => $result];

                    return new Result(self::createArrayResult($result), $connection);
                },
            );

        $strategy = new MysqlDamaBasedSchemaStrategy();
        $strategy->resetSequences($connection);

        $this->assertMatchesArraySnapshot($queryLog->getArrayCopy());
    }

    public function testApplySchemaWarnsAboutWritesThatTheRollbackDiscards(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->platform);
        $connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $connection->method('fetchOne')->willReturn('2');

        $warnings = $this->collectWarnings(function () use ($connection): void {
            $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
            $strategy->applySchema($this->schemaBuilder, $connection);
        });

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('written or locked earlier in this test are gone', $warnings[0]);
    }

    public function testApplySchemaDoesNotWarnWithoutLocks(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->platform);
        $connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $connection->method('fetchOne')->willReturn('0');

        $warnings = $this->collectWarnings(function () use ($connection): void {
            $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
            $strategy->applySchema($this->schemaBuilder, $connection);
        });

        $this->assertSame([], $warnings);
    }

    public function testApplySchemaSkipsTheCheckWithoutAccessToThePerformanceSchema(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->platform);
        $connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $connection->method('fetchOne')->willThrowException(new RuntimeException('Access denied'));

        $warnings = $this->collectWarnings(function () use ($connection): void {
            $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
            $strategy->applySchema($this->schemaBuilder, $connection);
        });

        $this->assertSame([], $warnings);
    }

    public function testApplySchemaSkipsTheCheckOnMariaDb(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $connection->expects($this->never())->method('fetchOne');

        $strategy = new MysqlDamaBasedSchemaStrategy(resetExecutedStatements: true);
        $strategy->applySchema($this->schemaBuilder, $connection);
    }

    /** @return list<string> */
    private function collectWarnings(callable $callback): array
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        }, E_USER_WARNING);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    private function createSchemaBuilder(): SchemaBuilder
    {
        return new class implements SchemaBuilder {
            private Schema $schema;

            public function __construct()
            {
                $this->schema = new Schema();
            }

            public static function create(): SchemaBuilder
            {
                return new self();
            }

            public function getSchema(): Schema
            {
                return $this->schema;
            }

            public function foo(): void
            {
                $this->schema = Tables::add(
                    $this->schema,
                    'foo',
                    Tables::column('id', 'integer', autoincrement: true),
                    Tables::column('bar', 'string', length: 255),
                );
            }
        };
    }

    private function snapshotPath(): string
    {
        return __DIR__;
    }

    /** @param mixed[] $result */
    private static function createArrayResult(array $result): ArrayResult
    {
        $columnNames = array_keys($result[0] ?? []);
        $rows = array_map(array_values(...), $result);

        return new ArrayResult($columnNames, $rows);
    }
}
