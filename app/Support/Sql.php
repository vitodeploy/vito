<?php

namespace App\Support;

class Sql
{
    public static function identifier(string $name, string $quote = '`'): string
    {
        return $quote.str_replace($quote, $quote.$quote, $name).$quote;
    }

    public static function clickhouseIdentifier(string $name): string
    {
        return '`'.addcslashes($name, '\\`').'`';
    }

    public static function literal(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'";
    }

    /**
     * The database name for GRANT and REVOKE in MySQL and MariaDB, which read "_" and "%" in it as wildcards. They refuse
     * more than 64 characters there, so a longer name keeps its "_", which only matches names of the same length.
     */
    public static function grantPattern(string $database): string
    {
        $escaped = addcslashes($database, '\\_%');

        return self::identifier(mb_strlen($escaped) > 64 ? addcslashes($database, '\\%') : $escaped);
    }

    /**
     * The names that are too long for GRANT in MySQL and MariaDB even when "_" stays unescaped.
     *
     * @param  array<string>  $databases
     * @return array<string>
     */
    public static function tooLongToGrant(array $databases): array
    {
        return array_values(array_filter($databases, fn (string $database): bool => mb_strlen(addcslashes($database, '\\%')) > 64));
    }

    /**
     * A PostgreSQL connection string, because clients read a bare name with "=" in it as one.
     */
    public static function postgresConnection(string $database): string
    {
        return "dbname='".addcslashes($database, "'\\")."'";
    }
}
