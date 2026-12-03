<?php

namespace Tests\Unit;

use App\Support\Operations\IntakePositionLabels;
use PHPUnit\Framework\TestCase;

final class IntakePositionLabelsTest extends TestCase
{
    public function test_duplicate_dates_and_places_stay_distinguishable_and_missing_data_has_a_label(): void
    {
        $demand = ['location_name' => 'Hamburg', 'starts_at' => '2027-06-08T16:00'];
        $this->assertSame([
            12 => '1 · 08.06. · Hamburg · 16:00',
            15 => '08.06. · Hamburg · 17:00',
            27 => '3 · 08.06. · Hamburg · 16:00',
            30 => 'Berlin',
            31 => 'Leistung 5',
        ], IntakePositionLabels::forDemands([
            12 => $demand, 15 => array_replace($demand, ['starts_at' => '2027-06-08T17:00']),
            27 => $demand, 30 => ['starts_at' => '2027-02-31T12:15', 'title' => 'Berlin'], 31 => [],
        ]));
    }
}
