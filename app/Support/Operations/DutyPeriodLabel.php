<?php

namespace App\Support\Operations;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Lesbare Zeitangabe für Dienste und Zeiträume in Listen und Prüfdialogen.
 * Ganztägige Zeiträume erscheinen als Datum, nie als „00:00 – 00:00“.
 */
final class DutyPeriodLabel
{
    private const DAYS = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];

    public static function make(DateTimeInterface $start, DateTimeInterface $end, ?string $timezone = null): string
    {
        $zone = $timezone ?: config('operations.display_timezone', 'Europe/Berlin');
        $from = CarbonImmutable::instance($start)->setTimezone($zone);
        $to = CarbonImmutable::instance($end)->setTimezone($zone);
        if (self::wholeDays($from, $to)) {
            // Ein Ende um Mitternacht gehört noch zum Vortag.
            $last = $to->format('H:i') === '00:00' ? $to->subDay() : $to;

            return ($from->isSameDay($last) ? self::day($from) : self::day($from).' – '.self::day($last)).' · ganztägig';
        }
        if ($from->isSameDay($to)) {
            return self::day($from).' · '.$from->format('H:i').'–'.$to->format('H:i');
        }

        return self::day($from).' '.$from->format('H:i').' – '.self::day($to).' '.$to->format('H:i');
    }

    public static function moment(DateTimeInterface $at, ?string $timezone = null): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($timezone ?: config('operations.display_timezone', 'Europe/Berlin'));

        return self::day($local).' · '.$local->format('H:i');
    }

    private static function wholeDays(CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $to->greaterThan($from) && $from->format('H:i') === '00:00' && in_array($to->format('H:i'), ['00:00', '23:59'], true);
    }

    private static function day(CarbonImmutable $day): string
    {
        return self::DAYS[$day->isoWeekday()].', '.$day->format('d.m.Y');
    }
}
