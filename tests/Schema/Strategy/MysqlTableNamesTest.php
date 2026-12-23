<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema\Strategy;

use ArrayObject;
use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\MysqlBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\MysqlDamaBasedSchemaStrategy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\MySQLSchemaManager;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Table names read from the database are single identifiers, their dots and quote characters are part of the name.
 */
#[CoversClass(MysqlBasedSchemaStrategy::class)]
#[CoversClass(MysqlDamaBasedSchemaStrategy::class)]
final class MysqlTableNamesTest extends TestCase
{
    private const string TABLE = 'foo.b"a`r';
    private const string QUOTED_TABLE = '`foo.b"a``r`';

    /** @return iterable<string, array{class-string<MysqlBasedSchemaStrategy|MysqlDamaBasedSchemaStrategy>}> */
    public static function provideStrategies(): iterable
    {
        yield 'mysql' => [MysqlBasedSchemaStrategy::class];
        yield 'mysql dama' => [MysqlDamaBasedSchemaStrategy::class];
    }

    /** @param class-string<MysqlBasedSchemaStrategy|MysqlDamaBasedSchemaStrategy> $strategyClass */
    #[DataProvider('provideStrategies')]
    public function testDropTables(string $strategyClass): void
    {
        $schemaBuilder = $this->createStub(SchemaBuilder::class);
        $schemaBuilder->method('getSchema')->willReturn(new Schema());

        /** @var ArrayObject<int, string> $statements */
        $statements = new ArrayObject();
        // the executed statements are static, so other tests may have left some
        $strategy = new $strategyClass(resetExecutedStatements: true);
        $strategy->applySchema($schemaBuilder, $this->connection($statements));

        $this->assertContains('DROP TABLE ' . self::QUOTED_TABLE, $statements);
    }

    /** @param class-string<MysqlBasedSchemaStrategy|MysqlDamaBasedSchemaStrategy> $strategyClass */
    #[DataProvider('provideStrategies')]
    public function testResetSequences(string $strategyClass): void
    {
        /** @var ArrayObject<int, string> $statements */
        $statements = new ArrayObject();
        $strategy = new $strategyClass();
        $strategy->resetSequences($this->connection($statements));

        $this->assertContains('ALTER TABLE ' . self::QUOTED_TABLE . ' AUTO_INCREMENT = 1', $statements);
    }

    public function testDeleteData(): void
    {
        /** @var ArrayObject<int, string> $statements */
        $statements = new ArrayObject();
        (new MysqlBasedSchemaStrategy())->deleteData($this->connection($statements));

        $this->assertContains('DELETE FROM ' . self::QUOTED_TABLE, $statements);
    }

    /** @param ArrayObject<int, string> $statements */
    private function connection(ArrayObject $statements): Connection
    {
        $schemaManager = $this->createStub(MySQLSchemaManager::class);
        $schemaManager->method('introspectTableNames')->willReturn([OptionallyQualifiedName::quoted(self::TABLE)]);

        $result = $this->createStub(Result::class);
        $result->method('fetchFirstColumn')->willReturn([self::TABLE]);

        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use ($statements): int {
                $statements[] = $sql;

                return 0;
            },
        );

        return $connection;
    }
}
