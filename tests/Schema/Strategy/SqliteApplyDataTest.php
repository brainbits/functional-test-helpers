<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema\Strategy;

use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\IdentifierQuoter;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SchemaStatements;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteFileBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteFileDamaBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteMemoryBasedSchemaStrategy;
use Brainbits\FunctionalTestHelpers\Schema\Strategy\SqliteTables;
use Brainbits\FunctionalTestHelpers\Tests\Schema\Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function dirname;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Applies schemas to real SQLite connections.
 */
#[CoversClass(IdentifierQuoter::class)]
#[CoversClass(SchemaStatements::class)]
#[CoversClass(SqliteFileBasedSchemaStrategy::class)]
#[CoversClass(SqliteFileDamaBasedSchemaStrategy::class)]
#[CoversClass(SqliteMemoryBasedSchemaStrategy::class)]
#[CoversClass(SqliteTables::class)]
final class SqliteApplyDataTest extends TestCase
{
    public function testSecondFixtureOnTheSameMemoryConnection(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id']), $connection);
        $strategy->applySchema($this->schemaBuilder(['id']), $connection);

        $tables = $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'");
        $this->assertSame(['item'], $tables);
    }

    public function testSqliteFileStrategyRebuildsTheDatabaseForChangedTableDefinitions(): void
    {
        $directory = sys_get_temp_dir() . '/functional-test-helpers-' . uniqid() . '/nested/dir';
        $path = $directory . '/test.db';
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

        try {
            $strategy = new SqliteFileBasedSchemaStrategy();
            $strategy->applySchema($this->schemaBuilder(['id']), $connection);
            $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);

            $columns = $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('item')");
            $this->assertSame(['id', 'name'], $columns);
        } finally {
            $connection->close();
            (new Filesystem())->remove(dirname($directory, 2));
        }
    }

    public function testSqliteFileStrategyRebuildsTheDatabaseForRemovedIndexes(): void
    {
        $directory = sys_get_temp_dir() . '/functional-test-helpers-' . uniqid() . '/nested/dir';
        $path = $directory . '/test.db';
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

        try {
            $strategy = new SqliteFileBasedSchemaStrategy();
            $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'name'), $connection);
            $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);

            $this->assertSame([], $this->indexes($connection));
        } finally {
            $connection->close();
            (new Filesystem())->remove(dirname($directory, 2));
        }
    }

    public function testSameDefinitionKeepsTheTableAndItsRows(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'name'), $connection);
        $connection->insert('item', ['id' => 1, 'name' => 'foo']);
        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'name'), $connection);

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testSameDefinitionKeepsTablesWithKeysAndReservedNames(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schemaBuilder = function (string $default): SchemaBuilder {
            $owner = Table::editor()
                ->setUnquotedName('owner')
                ->setColumns(Tables::column('id', 'integer', autoincrement: true))
                ->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
                ->create();
            $order = Table::editor()
                ->setQuotedName('Order')
                ->setColumns(
                    Tables::column('id', 'integer'),
                    Tables::column('owner_id', 'integer'),
                    Column::editor()
                        ->setQuotedName('group')
                        ->setTypeName('string')
                        ->setLength(20)
                        ->setDefaultValue($default)
                        ->create(),
                )
                ->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
                ->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('fk_owner')
                        ->setUnquotedReferencingColumnNames('owner_id')
                        ->setUnquotedReferencedTableName('owner')
                        ->setUnquotedReferencedColumnNames('id')
                        ->create(),
                )
                ->create();

            $schemaBuilder = $this->createStub(SchemaBuilder::class);
            $schemaBuilder->method('getSchema')->willReturn(
                (new Schema())->edit()->addTable($owner)->addTable($order)->create(),
            );

            return $schemaBuilder;
        };

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($schemaBuilder('Foo'), $connection);
        $connection->insert('owner', ['id' => 1]);
        $connection->insert('"Order"', ['id' => 1, 'owner_id' => 1]);

        $strategy->applySchema($schemaBuilder('Foo'), $connection);
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM owner'));
        $this->assertSame('Foo', $connection->fetchOne('SELECT "group" FROM "Order"'));

        // only the case of the default value differs
        $strategy->applySchema($schemaBuilder('foo'), $connection);
        $connection->insert('"Order"', ['id' => 1, 'owner_id' => 1]);
        $this->assertSame('foo', $connection->fetchOne('SELECT "group" FROM "Order"'));
    }

    public function testChangedTableIsReplacedWhileForeignKeysAreEnforced(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->executeStatement('CREATE TABLE child (item_id INTEGER REFERENCES item (id))');

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id'], uniqueColumn: 'id'), $connection);
        $connection->insert('item', ['id' => 1]);
        $connection->insert('child', ['item_id' => 1]);

        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'id'), $connection);

        $this->assertSame(['id', 'name'], $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('item')"));
        $this->assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testChangedTableIsKeptIfATransactionPreventsReplacingIt(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->executeStatement('CREATE TABLE child (item_id INTEGER REFERENCES item (id))');

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id'], uniqueColumn: 'id'), $connection);
        $connection->insert('item', ['id' => 1]);
        $connection->insert('child', ['item_id' => 1]);

        $connection->beginTransaction();
        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'id'), $connection);
        $connection->commit();

        $this->assertSame(['id'], $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('item')"));
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testWhitespaceOnlyMattersInsideOfLiterals(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $schemaBuilder = function (string $default): SchemaBuilder {
            $name = Column::editor()
                ->setUnquotedName('name')
                ->setTypeName('string')
                ->setLength(20)
                ->setDefaultValue($default)
                ->create();

            $schemaBuilder = $this->createStub(SchemaBuilder::class);
            $schemaBuilder->method('getSchema')->willReturn(Tables::add(new Schema(), 'item', $name));

            return $schemaBuilder;
        };

        // a table that was created by hand, with the same statement but other whitespace
        $strategy->applySchema($schemaBuilder('a b'), $connection);
        $created = (string) $connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'item'");
        $connection->executeStatement('DROP TABLE item');
        $connection->executeStatement(str_replace('CREATE TABLE item (', "CREATE TABLE item\n  (", $created));
        $connection->insert('item', ['name' => 'foo']);

        $strategy->applySchema($schemaBuilder('a b'), $connection);
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM item'));

        $strategy->applySchema($schemaBuilder('a  b'), $connection);
        $connection->executeStatement('INSERT INTO item DEFAULT VALUES');
        $this->assertSame(['a  b'], $connection->fetchFirstColumn('SELECT name FROM item'));
    }

    public function testSameDefinitionKeepsTableQualifiedWithMain(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schemaBuilder = $this->qualifiedSchemaBuilder('main');

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($schemaBuilder, $connection);
        $connection->insert('item', ['id' => 1]);
        $strategy->applySchema($schemaBuilder, $connection);

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testTableOfAnAttachedDatabaseDoesNotReplaceTheOneInMain(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement("ATTACH DATABASE ':memory:' AS other");

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);
        $connection->insert('item', ['id' => 1]);
        $strategy->applySchema($this->qualifiedSchemaBuilder('other'), $connection);

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM main.item'));
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM other.item'));
    }

    public function testLeftoverTableWithOtherColumnsIsReplaced(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id']), $connection);
        $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);

        $this->assertSame(['id', 'name'], $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('item')"));
    }

    public function testLeftoverTableWithOtherIndexesIsReplaced(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $strategy = new SqliteMemoryBasedSchemaStrategy();
        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'name'), $connection);
        $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);
        $this->assertSame([], $this->indexes($connection));

        $strategy->applySchema($this->schemaBuilder(['id', 'name'], uniqueColumn: 'id'), $connection);
        $this->assertSame(['CREATE UNIQUE INDEX uniq_item ON item (id)'], $this->indexes($connection));
    }

    public function testSqliteFileDamaStrategyReplacesLeftoverTableWithOtherDefinition(): void
    {
        $directory = sys_get_temp_dir() . '/functional-test-helpers-' . uniqid();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $directory . '/test.db']);

        try {
            $strategy = new SqliteFileDamaBasedSchemaStrategy();
            $strategy->applySchema($this->schemaBuilder(['id']), $connection);
            $strategy->applySchema($this->schemaBuilder(['id', 'name']), $connection);

            $columns = $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('item')");
            $this->assertSame(['id', 'name'], $columns);
        } finally {
            $connection->close();
            (new Filesystem())->remove($directory);
        }
    }

    private function qualifiedSchemaBuilder(string $qualifier): SchemaBuilder
    {
        $table = Table::editor()
            ->setUnquotedName('item', $qualifier)
            ->setColumns(Tables::column('id', 'integer'))
            ->addIndex(Index::editor()->setUnquotedName('idx_item')->setUnquotedColumnNames('id')->create())
            ->create();

        $schemaBuilder = $this->createStub(SchemaBuilder::class);
        $schemaBuilder->method('getSchema')->willReturn((new Schema())->edit()->addTable($table)->create());

        return $schemaBuilder;
    }

    /** @return list<mixed> */
    private function indexes(Connection $connection): array
    {
        return $connection->fetchFirstColumn("SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL");
    }

    /** @param list<string> $columns */
    private function schemaBuilder(array $columns, string|null $uniqueColumn = null): SchemaBuilder
    {
        $table = Table::editor()
            ->setUnquotedName('item')
            ->setColumns(...array_map(
                static fn (string $column) => Tables::column(
                    $column,
                    $column === 'id' ? 'integer' : 'string',
                    notNull: false,
                ),
                $columns,
            ));

        if ($uniqueColumn !== null) {
            $table->addIndex(
                Index::editor()
                    ->setUnquotedName('uniq_item')
                    ->setType(IndexType::UNIQUE)
                    ->setUnquotedColumnNames($uniqueColumn)
                    ->create(),
            );
        }

        $schema = (new Schema())->edit()->addTable($table->create())->create();

        $schemaBuilder = $this->createStub(SchemaBuilder::class);
        $schemaBuilder->method('getSchema')->willReturn($schema);

        return $schemaBuilder;
    }
}
