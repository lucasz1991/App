<?php

namespace App\Services\Dropbox;

use App\Models\DropboxRecord;
use App\Models\ShiftAssignment;
use Illuminate\Validation\ValidationException;

class PlanningCancellationGuard
{
    /** A cancellation of an existing service must agree with its identity and recorded work. */
    public function validate(DropboxRecord $record, array $local, array $incoming, array $appearances): void
    {
        if ($record->model_type !== 'Shift' || ($local['cancelled'] ?? false) || ! ($incoming['cancelled'] ?? false)) {
            return;
        }

        $assignments = ShiftAssignment::where('shift_id', $record->model_id);
        $onlyAllocation = $record->assignment_id && (clone $assignments)->where('id', '!=', $record->assignment_id)->whereNotIn('status', ['cancelled', 'declined'])->exists();
        if ($onlyAllocation) {
            $assignments->whereKey($record->assignment_id);
        }
        $changed = $this->changedIdentifiers($local, $incoming);
        // An unchanged service end on a shared shift does not prove that this particular allocation worked.
        $actual = ! $onlyAllocation && (filled($local['actual_end'] ?? null) || filled($incoming['actual_end'] ?? null));
        foreach ($appearances as $appearance) {
            $excel = $appearance['excel'];
            $baseline = $appearance['baseline'] ?? [];
            if (array_key_exists('actual_end', $excel) && (! $onlyAllocation || ($excel['actual_end'] ?? null) !== ($baseline['actual_end'] ?? null))) {
                $actual = $actual || filled($baseline['actual_end'] ?? null) || filled($excel['actual_end']);
            }
            if ($excel['cancelled'] ?? false) {
                $changed += $this->changedIdentifiers($baseline, $excel);
            }
        }

        $messages = [];
        if ($changed) {
            $messages[] = 'Mit dem Storno ändert sich auch die Zuordnung ('.implode(', ', $changed).'). Die betroffene Schicht bitte in der Einsatzplanung prüfen.';
        }
        if ($actual || $assignments->withRecordedTime()->exists()) {
            $messages[] = 'Für die zu stornierende Schicht ist ein Ist-Ende oder eine Arbeitszeit erfasst. Den Leistungsnachweis bitte vor der Stornierung prüfen.';
        }
        if ($messages) {
            throw ValidationException::withMessages(['sync' => $messages]);
        }
    }

    private function changedIdentifiers(array $before, array $after): array
    {
        $fields = ['employee' => 'Besatzung', 'train_reference' => 'Zugreferenz', 'service_reference' => 'Leistungs-ID'];

        return array_filter($fields, fn (string $key) => array_key_exists($key, $before) && array_key_exists($key, $after)
            && WorkbookReader::normalize((string) $before[$key]) !== WorkbookReader::normalize((string) $after[$key]), ARRAY_FILTER_USE_KEY);
    }
}
