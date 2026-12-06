<?php

namespace Modules\Identity\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Modules\Identity\Enums\Ability;
use Modules\Identity\Enums\CompanyRole;
use Modules\Identity\Models\Company;

/** The people who work in a company: for owner pickers, BD filters, and adding a BD from the hub. */
class MemberController
{
    public function index(Request $request, Company $company): JsonResponse
    {
        if (! $request->user()->canIn($company, Ability::CrmView) && ! $request->user()->canIn($company, Ability::ProjectsView)) {
            abort(403);
        }

        return response()->json(['data' => $company->members()->orderBy('name')->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->pivot->role,
        ])->values()]);
    }

    /** Adds a new or existing user to the company with a role. Only owners and admins manage members. */
    public function store(Request $request, Company $company): JsonResponse
    {
        $request->user()->authorizeIn($company, Ability::MembersManage);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:200'],
            'role' => ['required', Rule::enum(CompanyRole::class)],
            'password' => ['nullable', Password::min(10)],
        ]);
        // Only a group owner may hand out the owner role.
        if ($data['role'] === CompanyRole::Owner->value && $request->user()->roleIn($company) !== CompanyRole::Owner) {
            abort(403);
        }

        $user = User::firstOrNew(['email' => strtolower($data['email'])]);
        if (! $user->exists) {
            if (empty($data['password'])) {
                return response()->json(['message' => 'A password is required for a new user.', 'errors' => ['password' => ['A password is required for a new user.']]], 422);
            }
            $user->name = $data['name'];
            $user->password = $data['password'];
            $user->save();
        }
        $user->companies()->syncWithoutDetaching([$company->id => ['role' => $data['role']]]);

        return response()->json(['data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $data['role']]], 201);
    }
}
