<?php

namespace App\Support;

class Sql
{
    public static function identifier(string $name, string $quote = '`'): string
    {
        return $quote.str_replace($quote, $quote.$quote, $name).$quote;
    }

    public static function literal(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'";
    }

    /**
     * A PostgreSQL connection string, because clients read a bare name with "=" in it as one.
     */
    public static function postgresConnection(string $database): string
    {
        return "dbname='".addcslashes($database, "'\\")."'";
    }
}
