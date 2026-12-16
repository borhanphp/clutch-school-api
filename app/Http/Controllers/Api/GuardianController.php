<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GuardianController extends Controller
{
    public function index(Request $request)
    {
        $query = Guardian::query()->withCount('students')->with('user:id,email')->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name', 'phone', 'email']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $guardian = DB::transaction(function () use ($data) {
            $guardian = Guardian::create($data);
            $this->syncLogin($guardian, $data);

            return $guardian;
        });

        return response()->json($guardian->load('user:id,email'), 201);
    }

    public function show(Guardian $guardian): Guardian
    {
        return $guardian->load(['user:id,email', 'students.section.schoolClass:id,name']);
    }

    public function update(Request $request, Guardian $guardian): Guardian
    {
        $data = $this->validated($request, $guardian);

        DB::transaction(function () use ($guardian, $data) {
            $guardian->update($data);
            $this->syncLogin($guardian, $data);
        });

        return $guardian->load('user:id,email');
    }

    public function destroy(Guardian $guardian): JsonResponse
    {
        DB::transaction(function () use ($guardian) {
            $user = $guardian->user;
            $guardian->delete();
            $user?->delete();
        });

        return response()->json(null, 204);
    }

    /** Create or update the parent-portal login when a password is supplied. */
    private function syncLogin(Guardian $guardian, array $data): void
    {
        if (empty($data['password']) || empty($data['email'])) {
            if ($guardian->user && ! empty($data['email'])) {
                $guardian->user->update(['email' => $data['email'], 'name' => $data['name']]);
            }

            return;
        }

        if ($guardian->user) {
            $guardian->user->update(['email' => $data['email'], 'name' => $data['name'], 'password' => $data['password']]);

            return;
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'],
            'role' => 'parent',
        ]);
        $guardian->update(['user_id' => $user->id]);
    }

    private function validated(Request $request, ?Guardian $guardian = null): array
    {
        if ($request->filled('email')) {
            $request->merge(['email' => strtolower($request->input('email'))]);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'relation' => ['required', 'string', 'max:30'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => [
                Rule::requiredIf($request->filled('password')), 'nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($guardian?->user_id),
            ],
            'password' => ['nullable', 'string', 'min:8'],
            'occupation' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
        ]);
    }
}
