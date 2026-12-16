<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NoticeController extends Controller
{
    public function index(Request $request)
    {
        $query = Notice::query()
            ->visibleTo($request->user())
            ->with('author:id,name')
            ->orderByRaw('published_at IS NULL DESC')
            ->latest('published_at')
            ->latest('id');

        return $this->paginate($this->applySearch($query, $request, ['title', 'body']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $notice = Notice::create([...$this->validated($request), 'created_by' => $request->user()->id]);

        return response()->json($notice->load('author:id,name'), 201);
    }

    public function show(Request $request, int $notice): Notice
    {
        return Notice::visibleTo($request->user())->with('author:id,name')->findOrFail($notice);
    }

    public function update(Request $request, Notice $notice): Notice
    {
        $notice->update($this->validated($request));

        return $notice->load('author:id,name');
    }

    public function destroy(Notice $notice): JsonResponse
    {
        $notice->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'audience' => ['required', Rule::in(Notice::AUDIENCES)],
            'published_at' => ['nullable', 'date'],
        ]);
    }
}
