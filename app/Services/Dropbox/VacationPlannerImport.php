<?php

namespace App\Services\Dropbox;

use App\Models\DropboxConnection;
use App\Models\DropboxIdentity;
use App\Models\DropboxSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class VacationPlannerImport
{
    public const VERSION = '2026-12-04-vacation-v1';

    public static function matches(string $filename): bool
    {
        return preg_match('/^Urlaubsplaner_20\d{2}\.xlsx$/iuD', $filename) === 1;
    }

    public static function enabled(DropboxConnection $connection): bool
    {
        return in_array('assignments', (array) $connection->option('domains'), true);
    }

    public function identityFingerprint(DropboxConnection $connection): string
    {
        return $this->identityIndex($connection)['fingerprint'];
    }

    public function sync(DropboxConnection $connection, DropboxSource $source, string $rev, array $parsed, bool $preview, bool $replacementPreview = false): array
    {
        return DB::transaction(function () use ($connection, $source, $rev, $parsed, $preview, $replacementPreview) {
            $guard = app(SyncGuard::class);
            $fresh = $guard->current($connection, preview: $preview, lock: true);
            $current = DropboxSource::where('connection_id', $connection->id)->lockForUpdate()->findOrFail($source->id);
            $guard->assertSourceAvailable($connection, $source);
            if (! $replacementPreview && ($current->file_id !== $source->file_id || $current->path !== $source->path
                || $current->profile !== 'vacation' || in_array($current->state, ['excluded', 'missing'], true)
                || ($current->rev !== $source->getRawOriginal('rev') && $current->rev !== $rev))) {
                throw new DropboxApiException('source_unavailable');
            }

            $disabled = ! self::enabled($fresh);
            $coverage = $disabled ? ['publishable' => false, 'domain_disabled' => true] : $parsed['coverage'];
            $valid = $coverage['publishable'] === true;
            $rows = $valid ? $parsed['rows'] : [];
            $index = $rows ? $this->identityIndex($fresh) : [];
            $users = $rows ? $this->matchedUsers($index, array_unique(array_column($rows, 'subject'))) : [];
            $entries = [];
            $unassigned = 0;
            foreach ($rows as $row) {
                $userId = $users[$row['subject']] ?? null;
                $unassigned += $userId === null ? 1 : 0;
                $entries[] = ['source_id' => $source->id, 'revision' => $rev, 'sheet' => $row['sheet'], 'cell' => $row['cell'],
                    'cells' => json_encode($row['cells'] ?? [$row['cell']], JSON_THROW_ON_ERROR),
                    'day' => $row['date'], 'code' => $row['code'], 'kind' => $row['kind'], 'meaning' => $row['meaning'], 'user_id' => $userId];
            }
            $missing = [];
            $examples = [];
            foreach ($disabled ? [] : $parsed['issues'] as $issue) {
                $reason = $issue['reason'];
                $missing[$reason] = ($missing[$reason] ?? 0) + ($issue['count'] ?? 1);
                $examples[] = array_intersect_key($issue, array_flip(['reason', 'sheet', 'row', 'cell', 'cells', 'count']));
            }
            if ($unassigned) {
                $missing['vacation_person_unresolved'] = $unassigned;
            }
            $total = count($entries);
            $hash = hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
            $summary = ['rows' => $total, 'imported' => 0, 'new' => 0, 'exported' => 0, 'outgoing' => 0,
                'conflicts' => array_sum($missing), 'preview' => $preview];
            $report = ['schema' => 1, 'parser_version' => self::VERSION, 'generated_at' => now()->toIso8601String(),
                'rev' => $rev, 'complete' => true, 'preview' => $preview, 'processed' => $total, 'total' => $total,
                'detected' => ['vacation_markers' => $total],
                'stored' => ['vacation_markers' => $preview ? 0 : $total, 'vacation_matched' => $preview ? 0 : $total - $unassigned],
                'missing' => $missing, 'issue_examples' => array_slice($examples, 0, 20),
                'vacation' => $coverage, 'vacation_issues' => $examples, 'evidence_hash' => $hash,
                'identity_fingerprint' => $index['fingerprint'] ?? null];
            if ($preview) {
                if (! $replacementPreview && ! $current->processed_rev) {
                    $current->update(['state' => 'preview', 'last_report' => $report]);
                }

                return $summary;
            }
            // Replace one valid revision atomically, including corrections and cleared cells.
            // A structurally invalid revision hides the last successful evidence without erasing it.
            if ($disabled) {
                DB::table('dropbox_vacation_entries')->where('source_id', $source->id)->delete();
            } elseif ($valid && ($rev !== $current->processed_rev || ! ($current->last_report['vacation']['publishable'] ?? false)
                || ($current->last_report['evidence_hash'] ?? null) !== $hash)) {
                DB::table('dropbox_vacation_entries')->where('source_id', $source->id)->delete();
                foreach (array_chunk($entries, 100) as $chunk) {
                    DB::table('dropbox_vacation_entries')->insert($chunk);
                }
                $summary['imported'] = $total;
            }
            $current->update(['rev' => $rev, 'processed_rev' => $rev, 'progress' => null, 'weeks' => [],
                'state' => $missing ? 'conflicts' : 'synchronized', 'last_report' => $report]);
            if ($summary['imported']) {
                DropboxConnection::whereKey($connection->id)->update(['imported_at' => now()]);
            }
            DB::table('dropbox_runs')->insert(['connection_id' => $connection->id, 'kind' => 'file',
                'status' => $missing ? 'attention' : 'ok', 'summary' => json_encode(['source_id' => $source->id, ...$summary], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now()]);

            return $summary;
        }, 3);
    }

    private function identityIndex(DropboxConnection $connection): array
    {
        $resolver = app(EmployeeIdentityResolver::class);
        $candidates = $providers = [];
        $staff = User::where('role', 'staff')->with('profile:id,user_id,first_name,last_name')->orderBy('id')->get(['id', 'name'])->keyBy('id');
        foreach ($staff as $user) {
            $names = [$user->name];
            if (filled($user->profile?->first_name) && filled($user->profile?->last_name)) {
                $names[] = $user->profile->first_name.' '.$user->profile->last_name;
                $names[] = $user->profile->last_name.' '.$user->profile->first_name;
            }
            foreach ($names as $name) {
                foreach ($resolver->nameKeys($name) as $key) {
                    $candidates[$key][$user->id] = true;
                }
            }
        }
        foreach (DropboxIdentity::where('connection_id', $connection->id)->whereIn('kind', ['employee', 'provider'])->orderBy('id')->get() as $identity) {
            foreach ([$identity->alias, $identity->details['display_name'] ?? ''] as $name) {
                if ($name === '') {
                    continue;
                }
                foreach ([WorkbookReader::normalize($name), ...$resolver->nameKeys($name)] as $key) {
                    if ($identity->kind === 'provider') {
                        $providers[$key] = true;
                    } elseif ($staff->has($identity->user_id)) {
                        $candidates[$key][$identity->user_id] = true;
                    }
                }
            }
        }

        return ['candidates' => $candidates, 'providers' => $providers,
            'fingerprint' => hash_hmac('sha256', serialize([$candidates, $providers]), (string) config('app.key'))];
    }

    /** A provider or a namesake blocks a match even if there is an employee alias. */
    private function matchedUsers(array $index, array $subjects): array
    {
        $resolver = app(EmployeeIdentityResolver::class);
        $matched = [];
        foreach ($subjects as $subject) {
            $keys = [WorkbookReader::normalize($subject), ...$resolver->nameKeys($subject)];
            $ids = [];
            foreach ($keys as $key) {
                if (isset($index['providers'][$key])) {
                    continue 2;
                }
                $ids += $index['candidates'][$key] ?? [];
            }
            if (count($ids) === 1) {
                $matched[$subject] = array_key_first($ids);
            }
        }

        return $matched;
    }
}
