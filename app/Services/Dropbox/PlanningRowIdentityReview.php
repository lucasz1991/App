<?php

namespace App\Services\Dropbox;

use App\Models\DropboxConflict;
use App\Models\DropboxConnection;
use App\Models\DropboxSource;

class PlanningRowIdentityReview
{
    /** Keep a proposed re-identification and its new workbook copies together for review. */
    public function screen(DropboxConnection $connection, DropboxSource $source, array &$bound, array &$unbound): int
    {
        $heldRecords = [];
        $heldIdentities = [];
        foreach ($bound as $pair) {
            $entry = $pair['entry'];
            if ($entry['domain'] !== 'planning' || ! empty($pair['manual']) || ! $this->contradicts($pair['appearance']->last_excel, $entry['values'])) {
                continue;
            }
            $heldIdentities[WorkbookReader::identityHash($entry['values'])] = true;
            $heldRecords[$pair['appearance']->record_id] = true;
        }
        $count = 0;
        foreach ($bound as $i => $pair) {
            if (isset($heldRecords[$pair['appearance']->record_id])) {
                $this->flag($connection, $source, $pair['entry']);
                unset($bound[$i]);
                $count++;
            }
        }
        foreach ($unbound as $i => $entry) {
            if ($entry['domain'] === 'planning' && isset($heldIdentities[WorkbookReader::identityHash($entry['values'])])) {
                $this->flag($connection, $source, $entry);
                unset($unbound[$i]);
                $count++;
            }
        }

        return $count;
    }

    public function awaitingRecord(DropboxSource $source): array
    {
        return DropboxConflict::where('source_id', $source->id)->where('reason', 'ambiguous_row')->whereIn('state', ['open', 'rechecking'])
            ->where('snapshot->identity_review', true)->get(['snapshot'])
            ->mapWithKeys(fn ($conflict) => [$conflict->snapshot['sheet'].'!'.$conflict->snapshot['fingerprint'] => true])->all();
    }

    private function flag(DropboxConnection $connection, DropboxSource $source, array $entry): void
    {
        $snapshot = app(RowMapping::class)->snapshot($connection, $entry);
        $snapshot['identity_review'] = true;
        $snapshot['messages'] = ['sync' => ['Mit der erstmaligen Besatzung widersprechen mehrere bisher belegte Einsatzmerkmale der alten Zeile. Die betroffene Schicht bitte ausdrücklich zuordnen.']];
        app(ConflictStore::class)->put($connection, $source, null, 'ambiguous_row', $snapshot, $entry['sheet'].'!'.$entry['slot']);
    }

    private function contradicts(array $old, array $new): bool
    {
        if (filled($old['employee'] ?? null) || blank($new['employee'] ?? null)) {
            return false;
        }
        $reference = WorkbookReader::normalize((string) ($old['service_reference'] ?? ''));
        if ($reference !== '' && $reference === WorkbookReader::normalize((string) ($new['service_reference'] ?? ''))) {
            return false;
        }
        $different = function (string $field) use ($old, $new): bool {
            $a = WorkbookReader::normalize((string) ($old[$field] ?? ''));
            $b = WorkbookReader::normalize((string) ($new[$field] ?? ''));

            return $a !== '' && $b !== '' && $a !== $b;
        };
        $timeChanged = $different('starts') || $different('ends');

        return count(array_filter(['train_reference', 'location', 'role', 'customer'], $different)) + (int) $timeChanged >= 2;
    }
}
