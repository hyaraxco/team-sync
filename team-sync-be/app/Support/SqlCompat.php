<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class SqlCompat
{
    public static function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    public static function monthExpression(string $column): string
    {
        return self::isSqlite()
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    public static function elapsedHoursExpression(string $start, string $end): string
    {
        return self::isSqlite()
            ? "CAST((strftime('%s', {$end}) - strftime('%s', {$start})) / 3600 AS INTEGER)"
            : "TIMESTAMPDIFF(HOUR, {$start}, {$end})";
    }

    public static function minuteDiffExpression(string $start, string $end): string
    {
        return self::isSqlite()
            ? "(strftime('%s', {$end}) - strftime('%s', {$start})) / 60"
            : "TIMESTAMPDIFF(MINUTE, {$start}, {$end})";
    }

    public static function yearDiffExpression(string $start, string $end): string
    {
        return self::isSqlite()
            ? "(CAST(strftime('%Y', {$end}) AS INTEGER) - CAST(strftime('%Y', {$start}) AS INTEGER) - CASE WHEN strftime('%m-%d', {$end}) < strftime('%m-%d', {$start}) THEN 1 ELSE 0 END)"
            : "TIMESTAMPDIFF(YEAR, {$start}, {$end})";
    }

    public static function monthDiffExpression(string $start, string $end): string
    {
        return self::isSqlite()
            ? "((CAST(strftime('%Y', {$end}) AS INTEGER) - CAST(strftime('%Y', {$start}) AS INTEGER)) * 12 + (CAST(strftime('%m', {$end}) AS INTEGER) - CAST(strftime('%m', {$start}) AS INTEGER)) - CASE WHEN CAST(strftime('%d', {$end}) AS INTEGER) < CAST(strftime('%d', {$start}) AS INTEGER) THEN 1 ELSE 0 END)"
            : "TIMESTAMPDIFF(MONTH, {$start}, {$end})";
    }

    public static function dateDiffDaysExpression(string $start, string $end): string
    {
        return self::isSqlite()
            ? "CAST(julianday(date({$end})) - julianday(date({$start})) AS INTEGER)"
            : "DATEDIFF({$end}, {$start})";
    }

    public static function isoWeekExpression(string $column): string
    {
        return self::isSqlite()
            ? "date({$column}, 'weekday 0')"
            : "YEARWEEK({$column}, 1)";
    }

    public static function dayOfWeekExpression(string $column): string
    {
        return self::isSqlite()
            ? "(CAST(strftime('%w', {$column}) AS INTEGER) + 1)"
            : "DAYOFWEEK({$column})";
    }
}
