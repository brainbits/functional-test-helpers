<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Schema\Strategy;

use ArrayObject;
use Brainbits\FunctionalTestHelpers\Schema\DataBuilder;
use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Throwable;

use function array_map;
use function count;
use function sprintf;
use function trigger_error;

use const E_USER_WARNING;

final class MysqlDamaBasedSchemaStrategy implements SchemaStrategy
{
    /** @var ArrayObject<string, int|string> */
    public static ArrayObject $executedStatements;

    public function __construct(bool $resetExecutedStatements = false)
    {
        if ($resetExecutedStatements) {
            self::$executedStatements = new ArrayObject();
        }

        self::$executedStatements ??= new ArrayObject();
    }

    public function applySchema(SchemaBuilder $schemaBuilder, Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();

        $existingTables = array_map(
            static fn (OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(),
            $connection->createSchemaManager()->introspectTableNames(),
        );

        $this->warnAboutDiscardedWrites($connection);
        StaticDriver::rollBack();

        $statements = $schemaBuilder->getSchema()->toSql($platform);
        $isConflicting = SchemaStatements::hasConflictingTables(self::$executedStatements->getArrayCopy(), $statements);

        if (count($existingTables) > 0) {
            if (count(self::$executedStatements) === 0 || $isConflicting) {
                $this->dropTables($existingTables, $connection);

                self::$executedStatements = new ArrayObject();
            }
        }

        foreach ($statements as $sql) {
            if (self::$executedStatements->offsetExists($sql)) {
                continue;
            }

            self::$executedStatements[$sql] = $connection->executeStatement($sql);
        }

        StaticDriver::beginTransaction();
    }

    public function deleteData(Connection $connection): void
    {
        // data is deleted by DAMA DoctrineTestBundle
    }

    public function resetSequences(Connection $connection): void
    {
        $this->disableStatisticsCache($connection);

        $tablesWithAutoIncrements = $connection->executeQuery(
            'SELECT `TABLE_NAME` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :table AND `AUTO_INCREMENT` > 1',
            ['table' => $connection->getDatabase()],
        )->fetchFirstColumn();

        if (!$tablesWithAutoIncrements) {
            return;
        }

        StaticDriver::rollBack();

        $platform = $connection->getDatabasePlatform();

        foreach ($tablesWithAutoIncrements as $table) {
            $connection->executeStatement(
                sprintf('ALTER TABLE %s AUTO_INCREMENT = 1', $platform->quoteSingleIdentifier((string) $table)),
            );
        }

        StaticDriver::beginTransaction();
    }

    public function applyData(DataBuilder $dataBuilder, Connection $connection): void
    {
        try {
            $connection->executeStatement('SET foreign_key_checks = 0');

            foreach ($dataBuilder->getData() as $table => $rows) {
                $table = $this->quoteIdentifier($connection, $table);

                foreach ($rows as $row) {
                    $row = $this->quoteKeys($connection, $row);

                    $connection->insert($table, $row);
                }
            }
        } finally {
            $connection->executeStatement('SET foreign_key_checks = 1');
        }
    }

    /** @param list<string> $tableNames */
    private function dropTables(array $tableNames, Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();

        try {
            // with foreign key checks disabled, tables can be dropped in any order without dropping the keys first
            $connection->executeStatement('SET foreign_key_checks = 0');

            foreach ($tableNames as $tableName) {
                $connection->executeStatement(
                    sprintf('DROP TABLE %s', $platform->quoteSingleIdentifier((string) $tableName)),
                );
            }
        } finally {
            $connection->executeStatement('SET foreign_key_checks = 1');
        }
    }

    private function quoteIdentifier(Connection $connection, string $identifier): string
    {
        return IdentifierQuoter::quote($connection->getDatabasePlatform(), $identifier);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     *
     * @interal
     */
    private function quoteKeys(Connection $connection, mixed $row): array
    {
        $quotedRow = [];

        foreach ($row as $key => $value) {
            $quotedRow[$this->quoteIdentifier($connection, $key)] = $value;
        }

        return $quotedRow;
    }

    /**
     * DDL statements commit implicitly, so the fixture rolls back the transaction of DAMA first. That discards
     * what the test wrote before the fixture.
     *
     * The locks of the transaction tell whether there is something to discard. INFORMATION_SCHEMA.INNODB_TRX
     * has the number of modified rows, but answers from a cache that is up to 100 ms old. The check needs
     * MySQL 8.0.16 and the right to read the performance schema, and is skipped without them. It only sees the
     * connection of the fixture, while the rollback affects all connections of DAMA.
     */
    private function warnAboutDiscardedWrites(Connection $connection): void
    {
        if ($connection->getDatabasePlatform() instanceof MariaDBPlatform) {
            return;
        }

        try {
            $locks = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM performance_schema.data_locks WHERE THREAD_ID = PS_CURRENT_THREAD_ID()',
            );
        } catch (Throwable) {
            return;
        }

        if ($locks === 0) {
            return;
        }

        trigger_error(
            'The schema fixture rolled back the transaction of the DAMA DoctrineTestBundle, which held locks.'
            . ' Rows that were written or locked earlier in this test are gone. Set up the fixture once per test,'
            . ' before the test writes.',
            E_USER_WARNING,
        );
    }

    /**
     * MySQL 8 caches INFORMATION_SCHEMA.TABLES.AUTO_INCREMENT for up to 24 hours, which would skip tables
     * whose counter was increased since. MariaDB doesn't know the variable and doesn't need it.
     */
    private function disableStatisticsCache(Connection $connection): void
    {
        try {
            $connection->executeStatement('SET SESSION information_schema_stats_expiry = 0');
        } catch (Throwable) {
        }
    }
}
