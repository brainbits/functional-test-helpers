<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Schema\Strategy;

use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

use function array_map;
use function Safe\preg_replace;
use function sort;
use function sprintf;
use function strtolower;
use function trim;

/** @internal */
final class SqliteTables
{
    /**
     * Creates the tables of the schema that don't exist yet. An existing table is kept if it was created with the
     * same statements. Otherwise it is a leftover with another definition and is replaced, if SQLite allows it.
     */
    public static function createMissing(SchemaBuilder $schemaBuilder, Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $existingTables = self::existingTables($connection);

        foreach ($schemaBuilder->getSchema()->getTables() as $table) {
            $name = $table->getObjectName()->getUnqualifiedName()->getValue();
            $database = strtolower($table->getObjectName()->getQualifier()?->getValue() ?? 'main');
            $statements = $platform->getCreateTableSQL($table);
            // the existing tables are those of the main database, not of attached ones
            $existingStatements = $database === 'main' ? $existingTables[strtolower($name)] ?? null : null;

            if ($existingStatements !== null) {
                if ($existingStatements === self::normalize($statements)) {
                    continue;
                }

                if (!self::drop($platform->quoteSingleIdentifier($name), $connection)) {
                    continue;
                }
            }

            foreach ($statements as $sql) {
                $connection->executeStatement($sql);
            }
        }
    }

    /**
     * With enforced foreign keys, SQLite refuses to drop a table that rows of other tables reference. The pragma
     * has no effect inside a transaction, so the drop can still fail there, or because of an unfinished query on
     * the table. The old table is kept then.
     */
    private static function drop(string $quotedName, Connection $connection): bool
    {
        $foreignKeys = (bool) $connection->fetchOne('PRAGMA foreign_keys');

        if ($foreignKeys) {
            $connection->executeStatement('PRAGMA foreign_keys = OFF');
        }

        try {
            $connection->executeStatement(sprintf('DROP TABLE main.%s', $quotedName));

            return true;
        } catch (DriverException) {
            return false;
        } finally {
            if ($foreignKeys) {
                $connection->executeStatement('PRAGMA foreign_keys = ON');
            }
        }
    }

    /** @return array<string, list<string>> the statements that created each table and its indexes */
    private static function existingTables(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            "SELECT tbl_name, sql FROM sqlite_master WHERE type IN ('table', 'index') AND sql IS NOT NULL",
        );

        $statements = [];
        foreach ($rows as $row) {
            $statements[strtolower((string) $row['tbl_name'])][] = (string) $row['sql'];
        }

        return array_map(self::normalize(...), $statements);
    }

    /**
     * SQLite stores the statements as they were executed, but without the qualifier of the table or index. Tables
     * that were not created by DBAL may differ in whitespace, which only matters inside of quotes.
     *
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private static function normalize(array $statements): array
    {
        $statements = array_map(
            static fn (string $sql): string => trim(preg_replace(
                [
                    '/(?:\'[^\']*\'|"[^"]*")(*SKIP)(*FAIL)|\s+/',
                    '/^(CREATE (?:TABLE|(?:UNIQUE )?INDEX) )(?:main|"main")\./i',
                ],
                [' ', '$1'],
                $sql,
            )),
            $statements,
        );
        sort($statements);

        return $statements;
    }
}
