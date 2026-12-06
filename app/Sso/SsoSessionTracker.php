<?php

namespace App\Sso;

use App\Models\Activity;
use App\Models\User;
use App\Sso\Models\TrackedSsoSession;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class SsoSessionTracker
{
    public function __construct(private readonly SessionKiller $killer) {}

    /** @param  array{saml_name_id?: string|null, saml_name_id_format?: string|null, saml_session_index?: string|null, oidc_sid?: string|null, oidc_sub?: string|null, id_token?: string|null}  $ids */
    public function start(Request $request, WorkspaceSsoConnection $connection, User $user, array $ids): TrackedSsoSession
    {
        $tracked = TrackedSsoSession::query()->create([
            'connection_id' => $connection->id,
            'user_id' => $user->id,
            'session_id' => $request->session()->getId(),
            ...array_map(fn ($value) => is_string($value) && $value !== '' ? $value : null, $ids),
        ]);
        $request->session()->put(SsoSession::TRACKED, $tracked->id);

        return $tracked;
    }

    public function carry(Request $request, int $trackedId, int $userId): void
    {
        $from = TrackedSsoSession::query()->whereKey($trackedId)->where('user_id', $userId)->first();
        if ($from === null || self::ended($trackedId)) {
            return;
        }
        $copy = $from->replicate();
        $copy->session_id = $request->session()->getId();
        $copy->save();
        $request->session()->put(SsoSession::TRACKED, $copy->id);
    }

    public function current(Request $request): ?TrackedSsoSession
    {
        $id = $request->hasSession() ? $request->session()->get(SsoSession::TRACKED) : null;

        return is_int($id) ? TrackedSsoSession::query()->with('connection.workspace')->find($id) : null;
    }

    public function forget(TrackedSsoSession $tracked): void
    {
        TrackedSsoSession::query()->where('session_id', $tracked->session_id)->delete();
        $tracked->delete();
    }

    /** @param  callable(Builder<TrackedSsoSession>): mixed  $match */
    public function endAtIdp(WorkspaceSsoConnection $connection, callable $match, string $via): int
    {
        $query = $connection->sessions()->getQuery();
        $match($query);
        $sessions = $query->with('user')->get();

        $ended = 0;
        foreach ($sessions as $tracked) {
            $this->end($tracked);
            $ended++;
        }
        foreach ($sessions->groupBy('user_id') as $own) {
            $user = $own->first()?->user;
            if ($user instanceof User) {
                Activity::record($connection->workspace, 'sso.logout_by_idp', $connection->name, user: $user, meta: [
                    'via' => $via,
                    'sessions' => $own->count(),
                ]);
            }
        }

        return $ended;
    }

    public function end(TrackedSsoSession $tracked): void
    {
        $this->killer->destroy($tracked->session_id);
        Cache::put(self::markerKey($tracked->id), true, now()->addMinutes(max(60, (int) config('session.lifetime', 120) * 2)));
        $tracked->delete();
    }

    public static function ended(int $trackedId): bool
    {
        return Cache::has(self::markerKey($trackedId));
    }

    private static function markerKey(int $trackedId): string
    {
        return 'sso:session-ended:'.$trackedId;
    }
}
