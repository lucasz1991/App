<?php

namespace App\Support\Operations;

use App\Models\AvailabilityPeriod;
use App\Models\EmployeeAvailability;
use App\Models\OperationWorkflow;
use App\Models\Shift;
use App\Models\ShiftOffer;
use App\Models\User;
use App\Services\Operations\PersonnelScopeService;
use App\Services\Operations\PlanningCapacityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Kennzahlen für die Übersicht „Ressourcen & Kapazität“.
 *
 * Liefert nur Zahlen aus vorhandenen Daten: Fehlt das Schema einer Erweiterung
 * oder darf der Nutzer die Zielansicht nicht öffnen, entfällt die Kennzahl.
 * Jede Kennzahl nennt ihre Zielansicht (view/section), damit die Kachel dorthin führt.
 */
final class PlanningOverview
{
    /** Reisen, die auf eine Entscheidung, Buchung oder Abrechnung der Disposition warten. */
    public const OPEN_TRAVEL_STATES = ['draft', 'approved', 'cancel_requested', 'expense_submitted'];

    /**
     * Zeitraum der Übersicht: dieselben vier Wochen, mit denen „Bedarf & Kapazität“ startet.
     *
     * @return array{0: string, 1: string} Von und Bis als Y-m-d
     */
    public static function period(): array
    {
        return [now()->startOfWeek()->toDateString(), now()->startOfWeek()->addWeeks(4)->subDay()->toDateString()];
    }

    /**
     * @return list<array{key: string, label: string, value: int, icon: string, tone: string, alert: bool, view: ?string, section: ?string, hint: string}>
     */
    public static function metrics(User $actor): array
    {
        // views() prüft Konto, Recht „operations.manage“ und das Kernschema.
        $views = OperationsPages::views($actor, 'planning');
        if ($views === []) {
            return [];
        }

        [$from, $until] = self::period();
        $capacity = app(PlanningCapacityService::class);
        [$start, $end] = $capacity->range($from, $until);
        $periodLabel = CarbonImmutable::parse($from)->format('d.m.').' – '.CarbonImmutable::parse($until)->format('d.m.Y');
        $capacityReady = isset($views['capacity']) && PlanningEnhancementSchema::ready();
        $metrics = [];

        $metrics[] = self::metric('duties', 'Dienste in 4 Wochen', Shift::notCancelled()->during($start, $end)->count(), 'fa-calendar-check', 'slate',
            $capacityReady ? 'capacity' : null, $capacityReady ? 'capacity' : null, 'Nicht abgesagte Dienste, '.$periodLabel);

        if ($capacityReady) {
            $duties = $capacity->duties($from, $until, [], $actor);
            $summary = PlanningCapacityService::summarize($duties['rows']);
            $hint = $summary['missing'] > 0
                ? $summary['missing'].' '.($summary['missing'] === 1 ? 'Platz' : 'Plätze').' ohne geeignetes freies Personal in '.$summary['short_duties'].' '.($summary['short_duties'] === 1 ? 'Dienst' : 'Diensten')
                : 'Für jeden offenen Platz gibt es geeignetes freies Personal';
            $metrics[] = self::metric('shortfall', 'Unterdeckung', $summary['missing'], 'fa-user-minus', 'red', 'capacity', 'capacity',
                $hint.($duties['limited'] ? ' (erste 500 Dienste)' : ''), $summary['missing'] > 0);
        }

        if (isset($views['staff']) && WorkforcePlanningSchema::ready()) {
            $today = now(config('operations.display_timezone', 'Europe/Berlin'))->toDateString();
            $metrics[] = self::metric('offers', 'Offene Dienstangebote', ShiftOffer::where('status', 'open')->where('expires_at', '>', now()->utc())->count(),
                'fa-bullhorn', 'blue', 'staff', 'offers', 'Angebote, auf die Mitarbeiter noch antworten können');
            $metrics[] = self::metric('periods', 'Laufende Abgabefristen', AvailabilityPeriod::where('due_at', '>', now()->utc())->count(),
                'fa-hourglass-half', 'slate', 'staff', 'periods', 'Wunschabgaben, deren Frist noch nicht abgelaufen ist');
            $metrics[] = self::metric('wishes', 'Wünsche in 4 Wochen', EmployeeAvailability::where('from', '<=', $until)->where('until', '>=', max($from, $today))->count(),
                'fa-comment-alt-check', 'slate', 'staff', 'wishes', 'Eingereichte Wünsche bis '.CarbonImmutable::parse($until)->format('d.m.Y'));
        }

        // Reisen und Partneranfragen zeigt die Zielansicht nur mit Einblick in die Mitarbeiterdaten.
        if (isset($views['logistics']) && OperationsEnhancementsSchema::ready() && Gate::forUser($actor)->allows('employees.master-data.view')) {
            $workflows = fn (string $kind, array $states) => app(PersonnelScopeService::class)
                ->applyRelatedQuery(OperationWorkflow::where('kind', $kind)->whereIn('status', $states), $actor, 'employees.master-data.view')->count();
            $travel = $workflows('travel', self::OPEN_TRAVEL_STATES);
            $metrics[] = self::metric('travel', 'Offene Reisen', $travel, 'fa-route', 'amber', 'logistics', 'travel',
                'Anträge, Buchungen und Abrechnungen, die auf die Disposition warten', $travel > 0);
            $metrics[] = self::metric('partners', 'Offene Partneranfragen', $workflows('partner', ['draft']), 'fa-handshake', 'slate', 'logistics', 'partners',
                'Anfragen, die noch nicht zur Übergabe vorbereitet sind');
        }

        return $metrics;
    }

    private static function metric(string $key, string $label, int $value, string $icon, string $tone, ?string $view, ?string $section, string $hint, bool $alert = false): array
    {
        return compact('key', 'label', 'value', 'icon', 'tone', 'alert', 'view', 'section', 'hint');
    }
}
