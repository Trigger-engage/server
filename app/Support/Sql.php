<?php

namespace TriggerEngage\Server\Support;

use Illuminate\Support\Facades\DB;

/**
 * The few expressions MySQL and SQLite spell differently. Column names and
 * keys passed here are always written in the code, never taken from input.
 */
class Sql
{
    /** `$column` plus a number of days. */
    public static function addDays(string $column, int $days): string
    {
        return self::mysql()
            ? "date_add({$column}, interval {$days} day)"
            : "datetime({$column}, '+{$days} days')";
    }

    /** `$column` minus a number of days. */
    public static function subDays(string $column, int $days): string
    {
        return self::mysql()
            ? "date_sub({$column}, interval {$days} day)"
            : "datetime({$column}, '-{$days} days')";
    }

    /** Whole seconds from `$from` to `$to`. */
    public static function secondsBetween(string $from, string $to): string
    {
        return self::mysql()
            ? "timestampdiff(second, {$from}, {$to})"
            : "(cast(strftime('%s', {$to}) as integer) - cast(strftime('%s', {$from}) as integer))";
    }

    /** The hour of day, 0 to 23, in the timezone the app stores times in. */
    public static function hour(string $column): string
    {
        return self::mysql() ? "hour({$column})" : "cast(strftime('%H', {$column}) as integer)";
    }

    /** A key of a JSON column as text; a missing key and a JSON null are both null. */
    public static function jsonText(string $column, string $key): string
    {
        $path = "json_extract({$column}, '$.\"{$key}\"')";

        return self::mysql() ? "nullif(json_unquote({$path}), 'null')" : "cast({$path} as text)";
    }

    /** A key of a JSON column as a whole number. */
    public static function jsonInteger(string $column, string $key): string
    {
        return 'cast('.self::jsonText($column, $key).' as '.(self::mysql() ? 'signed' : 'integer').')';
    }

    protected static function mysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
