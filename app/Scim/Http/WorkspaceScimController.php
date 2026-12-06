<?php

namespace App\Scim\Http;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Workspace;
use App\Scim\Models\ScimGroup;
use App\Scim\Models\ScimUser;
use App\Scim\Models\WorkspaceScimToken;
use App\Scim\Scim;
use App\Scim\ScimMembership;
use App\Support\Activity\ActivityLine;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Workspaces\RoleChoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class WorkspaceScimController extends Controller
{
    /** @return array<string, mixed> */
    public static function props(Workspace $workspace): array
    {
        $tokens = WorkspaceScimToken::forWorkspace($workspace)->active()->with('creator:id,name')->latest('id')->get();

        $events = Activity::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn (Builder $q) => $q->where('action', 'like', 'scim.%')->orWhere('meta->via', 'scim'))
            ->with('machine')
            ->latest('id')
            ->limit(10)
            ->get();

        return [
            'available' => $workspace->hasScim(),
            'baseUrl' => Scim::baseUrl($workspace),
            'tokens' => $tokens->map(fn (WorkspaceScimToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'prefix' => $token->token_prefix,
                'createdBy' => $token->creator?->name,
                'createdAt' => $token->created_at?->toIso8601String(),
                'lastUsedAt' => $token->last_used_at?->toIso8601String(),
            ])->values()->all(),
            'defaultRole' => RoleChoice::value($workspace->scim_default_role, $workspace->hasCustomRoles() ? $workspace->scim_default_custom_role_id : null),
            'verifiedDomains' => $workspace->emailDomains()->whereNotNull('verified_at')->pluck('domain')->all(),
            'users' => ScimUser::forWorkspace($workspace)->where('active', true)->count(),
            'groups' => ScimGroup::forWorkspace($workspace)->count(),
            'events' => $events->map(fn (Activity $a) => [
                'id' => $a->id,
                'text' => ActivityLine::sentence($a),
                'tone' => ActivityLine::describe($a, false)['tone'],
                'at' => $a->created_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('manageMembers', $workspace);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);

        if (! $workspace->hasScim()) {
            return response()->json(['errors' => ['name' => ['Provisioning with SCIM needs a plan. Choose one first.']]], 422);
        }
        if (WorkspaceScimToken::forWorkspace($workspace)->active()->count() >= WorkspaceScimToken::MAX) {
            return response()->json(['errors' => ['name' => ['There are '.WorkspaceScimToken::MAX.' SCIM tokens here. Revoke one you no longer use first.']]], 422);
        }

        $joinAs = ScimMembership::defaultRole($workspace);
        if (! $workspace->canGrant($request->user(), $joinAs->permissions())) {
            return response()->json(['errors' => ['name' => ["People provisioned with SCIM join as {$joinAs->label()}, which has more access than your role. Pick a lower provisioning role first, or ask someone with that access to make the token."]]], 422);
        }

        [$token, $secret] = WorkspaceScimToken::issue($workspace, $request->user(), trim($data['name']));
        Activity::record($workspace, 'scim.token_create', $token->name);

        return response()->json(['id' => $token->id, 'secret' => $secret, 'baseUrl' => Scim::baseUrl($workspace)], 201);
    }

    #[Audited]
    public function destroy(Workspace $workspace, WorkspaceScimToken $token): RedirectResponse
    {
        Gate::authorize('manageMembers', $workspace);
        abort_unless($token->workspace_id === $workspace->id, 404);

        if ($token->revoked_at !== null) {
            AuditContext::nothingChanged();

            return back();
        }

        $token->revoke();
        Activity::record($workspace, 'scim.token_revoke', $token->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Revoked {$token->name}."]);

        return back();
    }

    #[Audited]
    public function updateRole(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMembers', $workspace);
        $request->validate(['role' => ['required', 'string']]);

        if (! $workspace->hasScim()) {
            throw ValidationException::withMessages(['role' => 'Provisioning with SCIM needs a plan. Choose one first.']);
        }
        $choice = RoleChoice::parse($workspace, $request->input('role'));
        if (is_string($choice)) {
            throw ValidationException::withMessages(['role' => $choice]);
        }
        if (! $workspace->canGrant($request->user(), $choice->permissions())) {
            throw ValidationException::withMessages(['role' => 'You can’t give a role with more access than your own.']);
        }

        $workspace->forceFill(['scim_default_role' => $choice->role->value, 'scim_default_custom_role_id' => $choice->custom?->id]);
        if (! $workspace->isDirty()) {
            AuditContext::nothingChanged();

            return back();
        }

        $workspace->save();
        Activity::record($workspace, 'scim.default_role', meta: ['role' => $choice->label()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "People provisioned with SCIM now join as {$choice->label()}."]);

        return back();
    }
}
