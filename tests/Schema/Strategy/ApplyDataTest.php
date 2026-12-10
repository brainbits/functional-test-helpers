<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema\Strategy;

use Brainbits\FunctionalTestHelpers\Schema\DataBuilder;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\IdentifierQuoter;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\MysqlBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\MysqlDamaBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteFileBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteFileDamaBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteMemoryBasedSchemaStrategy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Applies data with bracketed and keyword identifiers through each strategy.
 */
#[CoversClass(IdentifierQuoter::class)]
#[CoversClass(MysqlBasedSchemaStrategy::class)]
#[CoversClass(MysqlDamaBasedSchemaStrategy::class)]
#[CoversClass(SqliteFileBasedSchemaStrategy::class)]
#[CoversClass(SqliteFileDamaBasedSchemaStrategy::class)]
#[CoversClass(SqliteMemoryBasedSchemaStrategy::class)]
final class ApplyDataTest extends TestCase
{
    /** @return iterable<string, array{SchemaStrategy}> */
    public static function provideSqliteStrategies(): iterable
    {
        yield 'sqlite memory' => [new SqliteMemoryBasedSchemaStrategy()];
        yield 'sqlite file' => [new SqliteFileBasedSchemaStrategy()];
        yield 'sqlite file dama' => [new SqliteFileDamaBasedSchemaStrategy()];
    }

    #[DataProvider('provideSqliteStrategies')]
    public function testSqliteStrategiesInsertQuotedIdentifiers(SchemaStrategy $strategy): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE "Foo Bar" ("order" INTEGER, "Name" TEXT)');

        $strategy->applyData($this->dataBuilder(), $connection);

        $this->assertSame(
            [['order' => 1, 'Name' => 'peter']],
            $connection->fetchAllAssociative('SELECT "order", "Name" FROM "Foo Bar"'),
        );
    }

    /** @return iterable<string, array{SchemaStrategy}> */
    public static function provideMysqlStrategies(): iterable
    {
        yield 'mysql' => [new MysqlBasedSchemaStrategy()];
        yield 'mysql dama' => [new MysqlDamaBasedSchemaStrategy()];
    }

    #[DataProvider('provideMysqlStrategies')]
    public function testMysqlStrategiesInsertQuotedIdentifiers(SchemaStrategy $strategy): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects($this->once())
            ->method('insert')
            ->with('`Foo Bar`', ['`order`' => 1, '`Name`' => 'peter']);

        $strategy->applyData($this->dataBuilder(), $connection);
    }

    private function dataBuilder(): DataBuilder
    {
        $dataBuilder = $this->createStub(DataBuilder::class);
        $dataBuilder->method('getData')->willReturn([
            '[Foo Bar]' => [['order' => 1, '[Name]' => 'peter']],
        ]);

        return $dataBuilder;
    }
}
