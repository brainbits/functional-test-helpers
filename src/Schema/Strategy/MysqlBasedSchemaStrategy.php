<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Schema\Strategy;

use ArrayObject;
use Brainbits\FunctionalTestHelpers\Schema\DataBuilder;
use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Throwable;

use function array_map;
use function count;
use function sprintf;

final class MysqlBasedSchemaStrategy implements SchemaStrategy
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
    }

    public function deleteData(Connection $connection): void
    {
        $tablesWithRows = $connection->executeQuery(
            'SELECT `TABLE_NAME` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :table',
            ['table' => $connection->getDatabase()],
        )->fetchFirstColumn();

        if (!$tablesWithRows) {
            return;
        }

        $platform = $connection->getDatabasePlatform();

        try {
            $connection->executeStatement('SET foreign_key_checks = 0');

            foreach ($tablesWithRows as $table) {
                $connection->executeStatement(
                    sprintf('DELETE FROM %s', $platform->quoteSingleIdentifier((string) $table)),
                );
            }
        } finally {
            $connection->executeStatement('SET foreign_key_checks = 1');
        }
    }

    public function resetSequences(Connection $connection): void
    {
        $this->disableStatisticsCache($connection);

        $tablesWithAutoIncrements = $connection->executeQuery(
            'SELECT `TABLE_NAME` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :table AND `AUTO_INCREMENT` > 1',
            ['table' => $connection->getDatabase()],
        )->fetchFirstColumn();

        $platform = $connection->getDatabasePlatform();

        foreach ($tablesWithAutoIncrements as $table) {
            $connection->executeStatement(
                sprintf('ALTER TABLE %s AUTO_INCREMENT = 1', $platform->quoteSingleIdentifier((string) $table)),
            );
        }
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
