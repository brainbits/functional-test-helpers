<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;

/**
 * Builds the schemas of the tests with the editors of DBAL 4.5.
 */
final class Tables
{
    public static function column(
        string $name,
        string $type,
        int|null $length = null,
        bool $notNull = true,
        bool $autoincrement = false,
    ): Column {
        return Column::editor()
            ->setUnquotedName($name)
            ->setTypeName($type)
            ->setLength($length)
            ->setNotNull($notNull)
            ->setAutoincrement($autoincrement)
            ->create();
    }

    public static function add(Schema $schema, string $table, Column $firstColumn, Column ...$otherColumns): Schema
    {
        return $schema->edit()
            ->addTable(
                Table::editor()
                    ->setUnquotedName($table)
                    ->setColumns($firstColumn, ...$otherColumns)
                    ->create(),
            )
            ->create();
    }
}
