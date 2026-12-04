<?php

namespace App\Services\Dropbox;

use App\Models\DropboxConflict;
use App\Models\DropboxConnection;
use App\Models\DropboxRecord;
use App\Models\DropboxSource;
use Illuminate\Validation\ValidationException;

class PlanningRowIdentityReview
{
    private const IDENTITY_MESSAGE = 'Mit der erstmaligen Besatzung widersprechen mehrere bisher belegte Einsatzmerkmale der alten Zeile. Die betroffene Schicht bitte ausdrücklich zuordnen.';

    private const CANCELLATION_MESSAGE = 'Die Hauptliste meldet für diese Personalkopie ein prüfpflichtiges Storno. Die Besatzung und den Leistungsnachweis bitte zusammen mit der bestehenden Schicht prüfen.';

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
        $heldCancellationCopies = $this->cancellationCopies($bound, $unbound);
        $count = 0;
        foreach ($bound as $i => $pair) {
            if (isset($heldRecords[$pair['appearance']->record_id])) {
                $this->flag($connection, $source, $pair['entry'], self::IDENTITY_MESSAGE);
                unset($bound[$i]);
                $count++;
            }
        }
        foreach ($unbound as $i => $entry) {
            if ($entry['domain'] !== 'planning') {
                continue;
            }
            $identity = WorkbookReader::identityHash($entry['values']);
            $cancellation = isset($heldCancellationCopies[$entry['sheet'].'!'.$entry['slot']]);
            if (isset($heldIdentities[$identity]) || $cancellation) {
                $this->flag($connection, $source, $entry, $cancellation ? self::CANCELLATION_MESSAGE : self::IDENTITY_MESSAGE);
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

    /** Evaluate the current master before an unbound personal copy can create an active shift in any chunk. */
    private function cancellationCopies(array $bound, array $unbound): array
    {
        $copies = [];
        foreach ($unbound as $entry) {
            if ($entry['domain'] === 'planning' && ! ($entry['locator']['master'] ?? false)) {
                $copies[WorkbookReader::identityHash($entry['values'])][$entry['sheet'].'!'.$entry['slot']] = $entry['values'];
            }
        }
        $held = [];
        if (! $copies) {
            return $held;
        }
        foreach ($bound as $pair) {
            $entry = $pair['entry'];
            $appearance = $pair['appearance'];
            if ($entry['domain'] !== 'planning' || ! ($entry['locator']['master'] ?? false) || ! ($entry['values']['cancelled'] ?? false)
                || ($appearance->last_excel['cancelled'] ?? false)) {
                continue;
            }
            $identity = WorkbookReader::identityHash($entry['values']);
            $reference = WorkbookReader::normalize((string) ($entry['values']['service_reference'] ?? ''));
            $matching = array_filter($copies[$identity] ?? [], function (array $copy) use ($reference): bool {
                $other = WorkbookReader::normalize((string) ($copy['service_reference'] ?? ''));

                return $reference === '' || $other === '' || $reference === $other;
            });
            if (! $matching) {
                continue;
            }
            $record = DropboxRecord::findOrFail($appearance->record_id);
            try {
                $local = app(DomainAdapter::class)->current($record);
                $versions = [['baseline' => $appearance->baseline, 'excel' => $entry['values']]];
                foreach ($matching as $excel) {
                    $versions[] = ['baseline' => [], 'excel' => $excel];
                }
                app(PlanningCancellationGuard::class)->validate($record, $local, array_replace($local, $entry['values']), $versions);
            } catch (ValidationException) {
                $held += array_fill_keys(array_keys($matching), true);
            }
        }

        return $held;
    }

    private function flag(DropboxConnection $connection, DropboxSource $source, array $entry, string $message): void
    {
        $snapshot = app(RowMapping::class)->snapshot($connection, $entry);
        $snapshot['identity_review'] = true;
        $snapshot['messages'] = ['sync' => [$message]];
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
