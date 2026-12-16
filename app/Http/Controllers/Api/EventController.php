<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** School calendar: holidays, events, exams and meetings. */
class EventController extends Controller
{
    /** ?from=&to= returns every event overlapping the range (used by the calendar). */
    public function index(Request $request)
    {
        $query = Event::query()
            ->visibleTo($request->user())
            ->when($request->filled('to'), fn ($q) => $q->whereDate('start_date', '<=', $request->date('to')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('end_date', '>=', $request->date('from')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->orderBy('start_date')
            ->orderBy('start_time');

        return $this->paginate($this->applySearch($query, $request, ['title', 'description', 'venue']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $event = Event::create([...$this->validated($request), 'created_by' => $request->user()->id]);

        return response()->json($event, 201);
    }

    public function update(Request $request, Event $event): Event
    {
        $event->update($this->validated($request));

        return $event;
    }

    public function destroy(Event $event): JsonResponse
    {
        $event->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['required', Rule::in(Event::TYPES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'end_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'venue' => ['nullable', 'string', 'max:255'],
            'audience' => ['required', Rule::in(Event::AUDIENCES)],
        ]);
        $data['end_date'] ??= $data['start_date'];

        return $data;
    }
}
