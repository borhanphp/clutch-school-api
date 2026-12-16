<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sign-in account management for admins: every login in one place.
 * Teacher, student and parent profiles are still created from their own pages;
 * here you can create admin accounts, activate or deactivate any login and reset passwords.
 */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query()
            ->with(['teacher:id,user_id,employee_no', 'student:id,user_id,admission_no', 'guardian:id,user_id'])
            ->withCount('tokens')
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->query('role')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('role')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name', 'email', 'phone']), $request);
    }

    /** Only admin accounts are created here; other roles come with their profile. */
    public function store(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8'],
            'is_active' => ['boolean'],
        ]);

        return response()->json(User::create([...$data, 'role' => 'admin']), 201);
    }

    public function update(Request $request, User $user): User
    {
        $request->merge(['email' => strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);

        $self = $request->user()->is($user);
        abort_if($self && array_key_exists('is_active', $data) && ! $data['is_active'], 422, 'You cannot deactivate your own account.');

        $user->update($data);
        if (! $user->is_active) {
            $user->tokens()->delete(); // signs them out everywhere
        }

        return $user->loadCount('tokens');
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'confirmed']]);

        $user->update(['password' => $data['password']]);
        if (! $request->user()->is($user)) {
            $user->tokens()->delete();
        }

        return response()->json(['message' => "Password reset for {$user->name}. They have been signed out of other sessions."]);
    }

    /** End every session of a user. */
    public function signOut(Request $request, User $user): JsonResponse
    {
        abort_if($request->user()->is($user), 422, 'Use "Sign out" to end your own session.');
        $user->tokens()->delete();

        return response()->json(['message' => "{$user->name} has been signed out everywhere."]);
    }

    /** Remove a login. Teacher logins carry the teacher profile, so they are removed from Teachers instead. */
    public function destroy(Request $request, User $user): JsonResponse
    {
        abort_if($request->user()->is($user), 422, 'You cannot delete your own account.');
        abort_if($user->role === 'teacher', 422, 'Teacher accounts are removed from the Teachers page, together with the teacher profile.');
        abort_if(
            $user->role === 'admin' && User::where('role', 'admin')->where('is_active', true)->whereKeyNot($user->id)->doesntExist(),
            422,
            'At least one active admin account is required.',
        );

        // Student and guardian profiles stay; only their portal login goes.
        $user->delete();

        return response()->json(null, 204);
    }
}
