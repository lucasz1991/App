<?php

namespace App\Support\Operations;

use DateTimeImmutable;

final class IntakePositionLabels
{
    /** @param array<int, array> $demands Position ID (or preview index) => demand, in display order. */
    public static function forDemands(array $demands): array
    {
        $labels = [];
        $times = [];
        foreach ($demands as $id => $demand) {
            $raw = $demand['starts_at'] ?? null;
            $date = is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $raw)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw) : null;
            $valid = $date && $date->format('Y-m-d\TH:i') === $raw;
            $place = is_string($demand['location_name'] ?? null) ? trim($demand['location_name']) : '';
            $title = is_string($demand['title'] ?? null) ? trim($demand['title']) : '';
            $label = $place ?: $title;
            $labels[$id] = implode(' · ', array_filter([$valid ? $date->format('d.m.') : '', $label], 'strlen')) ?: 'Leistung '.(count($labels) + 1);
            $times[$id] = $valid ? $date->format('H:i') : null;
        }
        $counts = array_count_values($labels);
        foreach ($labels as $id => $label) {
            if ($counts[$label] > 1 && $times[$id]) {
                $labels[$id] .= ' · '.$times[$id];
            }
        }
        $counts = array_count_values($labels);
        foreach (array_keys($labels) as $index => $id) {
            if ($counts[$labels[$id]] > 1) {
                $labels[$id] = ($index + 1).' · '.$labels[$id];
            }
        }
        return $labels;
    }
}
