<?php

namespace App\Http\Controllers\Operations;

use App\Livewire\Operations\StaffTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

class StaffTimelineReadController
{
    /** Independent reads use the displayed timeline's signed scope and never commit component changes. */
    public function __invoke(Request $request): JsonResponse
    {
        // The sort key must match the database value, including spaces in imported names.
        $body = json_decode($request->getContent(), true);
        $input = Validator::make(is_array($body) ? $body : [], [
            'snapshot' => ['required', 'string', 'json'],
            'read' => ['required', 'in:rows,preview'],
            'after' => ['required_if:read,rows', 'array:name,id'],
            'after.id' => ['required_if:read,rows', 'integer', 'min:1'],
            'after.name' => ['present_if:read,rows', 'string', 'max:255'],
            'user' => ['required_if:read,preview', 'integer', 'min:1'],
            'date' => ['required_if:read,preview', 'date_format:Y-m-d'],
        ])->validate();
        $snapshot = json_decode($input['snapshot'], true, flags: JSON_THROW_ON_ERROR);
        abort_unless(data_get($snapshot, 'memo.name') === 'operations.staff-timeline'
            && is_string($snapshot['checksum'] ?? null), 422);
        try {
            [$timeline] = Livewire::fromSnapshot($snapshot);
        } catch (CorruptComponentPayloadException) {
            abort(419);
        }
        abort_unless($timeline instanceof StaffTimeline && $timeline->readerId === (int) $request->user()->getKey(), 403);

        $data = $input['read'] === 'rows'
            ? $timeline->staffRowsAfter($input['after']['name'], (int) $input['after']['id'])
            : $timeline->previewCell((int) $input['user'], $input['date']);

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
