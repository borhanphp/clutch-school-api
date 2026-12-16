<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubjectController extends Controller
{
    public function index(Request $request)
    {
        $query = Subject::query()->withCount('classes')->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name', 'code']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Subject::create($this->validated($request)), 201);
    }

    public function show(Subject $subject): Subject
    {
        return $subject->load('classes:id,name');
    }

    public function update(Request $request, Subject $subject): Subject
    {
        $subject->update($this->validated($request, $subject));

        return $subject;
    }

    public function destroy(Subject $subject): JsonResponse
    {
        $subject->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Subject $subject = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:30', Rule::unique('subjects')->ignore($subject)],
            'type' => ['required', Rule::in(['theory', 'practical'])],
        ]);
    }
}
