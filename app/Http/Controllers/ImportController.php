<?php

namespace App\Http\Controllers;

use App\Jobs\MoveImport;
use App\Models\Activity;
use App\Models\Import;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Dokploy\DokployBundle;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Dokploy\DokployMove;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Moving another platform's projects into ServerOS, starting with reading
 * them: a Dokploy install through its API, or a project it exported. For
 * now an import shows what would move and changes nothing on any machine.
 * Reading takes a workspace admin, since it brings in every app's secrets.
 */
class ImportController extends Controller
{
    /** The props the import page asks for every few seconds while something runs: cheap ones only. */
    public const POLLED = ['summary', 'moves'];

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $data = $request->validate([
            'source' => ['required', Rule::in(['api', 'file'])],
            'url' => ['required_if:source,api', 'nullable', 'string', 'max:500'],
            'api_key' => ['required_if:source,api', 'nullable', 'string', 'max:500'],
            'file' => ['required_if:source,file', 'nullable', 'file', 'max:'.DokployBundle::MAX_UPLOAD_KB],
            'passphrase' => ['required_if:source,file', 'nullable', 'string', 'min:12', 'max:500'],
            'machine' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
        ], [
            'passphrase.min' => __('Dokploy’s export passphrases are at least 12 characters.'),
        ]);

        if ($data['source'] === 'api') {
            $url = DokployApi::normalise((string) $data['url']);
            if ($url === null) {
                throw ValidationException::withMessages(['url' => __('Enter the address you open Dokploy at, like https://dokploy.example.com.')]);
            }
            // It's kept as the import's label, to read it again from.
            if (mb_strlen($url) > 255) {
                throw ValidationException::withMessages(['url' => __('That address is too long. Use the one Dokploy opens at, like https://dokploy.example.com.')]);
            }
            $credentials = ['url' => $url, 'key' => trim((string) $data['api_key'])];
            $label = $url;
        } else {
            /** @var UploadedFile $file */
            $file = $data['file'];
            $contents = (string) file_get_contents($file->getRealPath());
            if (! DokployBundle::looksLikeOne($contents)) {
                throw ValidationException::withMessages(['file' => __('That isn’t a Dokploy export. In Dokploy, open the project and choose Export to get a .dokploy file.')]);
            }
            $credentials = ['bundle' => $contents, 'passphrase' => (string) $data['passphrase']];
            $label = $file->getClientOriginalName();
        }

        // One read at a time: each can be large.
        if (Imports::reading($workspace)) {
            throw ValidationException::withMessages(['source' => __('An import is still being read. Wait for it to finish, then start another.')]);
        }
        $machine = isset($data['machine']) ? $workspace->machines()->whereKey($data['machine'])->first() : null;
        $import = Imports::start($workspace, $request->user(), $machine, $data['source'], $label, $credentials);
        Activity::record($workspace, 'import.create', $import->label, meta: ['platform' => 'dokploy', 'source' => $import->source]);

        return to_route('workspace.imports.show', [$workspace, $import]);
    }

    public function show(Workspace $workspace, Import $import): Response
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // What Hand over ports would do, worked out once for the props that show it.
        $handoff = null;
        $plan = function () use ($import, &$handoff): array {
            if ($handoff !== null) {
                return $handoff;
            }
            $machine = $import->machine;
            if ($machine === null || $import->status !== Import::READY || ! DokployHandoff::enabled()) {
                return $handoff = ['targets' => [], 'problems' => [], 'warnings' => [], 'minutes' => 0];
            }
            $plan = app(DokployHandoff::class)->plan($import, $machine);

            return $handoff = [...$plan, 'minutes' => app(DokployHandoff::class)->minutes($machine, $plan['targets'])];
        };

        return Inertia::render('workspace/ImportShow', [
            'workspace' => $workspace->toPageProps(),
            'summary' => Imports::present($import),
            'preview' => fn () => Imports::preview($import),
            'moves' => fn () => Imports::moves($import),
            'canCopyData' => DokployData::enabled(),
            // Whether Switch domains is on here: off, the page has no button to start one. Switch back stays for one started before.
            'switches' => DokploySwitch::on(),
            // Moved apps whose domains Switch domains would send to ServerOS, with the ones waiting for a copy of their data, which it says to copy first.
            'switchable' => function () use ($import) {
                if (! DokploySwitch::on() || $import->machine === null || $import->status !== Import::READY) {
                    return 0;
                }
                $plan = app(DokploySwitch::class)->plan($import, $import->machine);

                return count($plan['targets']) + count($plan['waiting']);
            },
            // Each moved app that stays on Dokploy when the domains switch, and why, or whose domains are on ServerOS.
            'routes' => fn () => (! DokploySwitch::on() && $import->switch_state === null) || $import->status !== Import::READY ? (object) [] : (object) app(DokploySwitch::class)->rows($import),
            // Moved apps Hand over ports would give their domains to ServerOS's proxy (with those behind basic auth).
            'handable' => fn () => count($plan()['targets']),
            // What has to be sorted out before Hand over ports can run: shown with it, or instead of it.
            'handoffProblems' => fn () => $plan()['problems'],
            // What to know before: Dokploy's own page going offline with Traefik, say.
            'handoffWarnings' => fn () => $plan()['warnings'],
            // About how long the sites are down while the apps are deployed again.
            'handoffMinutes' => fn () => $plan()['minutes'],
            // Whether Hand over ports is turned on for this panel. Off, Hand back stays while ServerOS's proxy may have the ports.
            'handoffEnabled' => DokployHandoff::enabled(),
            // What the page asks for again while something runs: what changes as it runs, and none of what's worked out
            // from what was read (each move, switch or handoff plan). Those come again when a state changes.
            'polled' => self::POLLED,
            'machines' => $workspace->machines()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Machine $machine) => ['id' => $machine->id, 'name' => $machine->name])->values(),
        ]);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        $data = $request->validate([
            'machine' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
        ]);
        if ($import->status === Import::READING) {
            throw ValidationException::withMessages(['machine' => __('Wait until it’s read, then change it.')]);
        }
        // What's moved is on that machine: the rest has to go there too.
        if ($import->items()->whereNotNull('service')->exists() && ($data['machine'] ?? null) !== $import->machine_id) {
            throw ValidationException::withMessages(['machine' => __('Services have moved to this machine already, so the rest move there too.')]);
        }

        $import->forceFill(['machine_id' => $data['machine'] ?? null])->save();
        $import->load('machine');
        Activity::record($workspace, 'import.update', $import->label, meta: ['machine' => $import->machine?->name]);

        return back();
    }

    /**
     * Reads it again, from the same Dokploy or a new export of the same
     * project: what's read isn't kept with what it was read with, so the key,
     * or the file and its passphrase, come again.
     */
    #[Audited]
    public function read(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        $data = $request->validate($import->source === 'api' ? [
            'api_key' => ['required', 'string', 'max:500'],
        ] : [
            'file' => ['required', 'file', 'max:'.DokployBundle::MAX_UPLOAD_KB],
            'passphrase' => ['required', 'string', 'min:12', 'max:500'],
        ], [
            'passphrase.min' => __('Dokploy’s export passphrases are at least 12 characters.'),
        ]);
        if ($import->status === Import::READING || Imports::reading($workspace)) {
            throw ValidationException::withMessages(['import' => __('An import is still being read. Wait for it to finish, then start another.')]);
        }
        // What it read says which apps the routes in Traefik are for: not swapped while they're in, or being written or taken out.
        if (($refusal = Imports::readRefusal($import)) !== null) {
            throw ValidationException::withMessages(['import' => $refusal]);
        }

        if ($import->source === 'api') {
            $url = DokployApi::normalise($import->label) ?? throw ValidationException::withMessages(['import' => __('ServerOS can’t read that address again. Import it again from the Projects page.')]);
            $credentials = ['url' => $url, 'key' => trim((string) $data['api_key'])];
        } else {
            /** @var UploadedFile $file */
            $file = $data['file'];
            $contents = (string) file_get_contents($file->getRealPath());
            if (! DokployBundle::looksLikeOne($contents)) {
                throw ValidationException::withMessages(['file' => __('That isn’t a Dokploy export. In Dokploy, open the project and choose Export to get a .dokploy file.')]);
            }
            $credentials = ['bundle' => $contents, 'passphrase' => (string) $data['passphrase']];
        }
        if (Imports::readAgain($import, $credentials) === null) {
            throw ValidationException::withMessages(['import' => Imports::readRefusal($import->refresh()) ?? __('The domains are switching. Wait for it to finish, then read it again.')]);
        }
        Activity::record($workspace, 'import.read', $import->label, meta: ['source' => $import->source]);

        return back();
    }

    #[Audited]
    public function move(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It deploys onto a machine, which takes what deploying does.
        Gate::authorize('manageMachines', $workspace);
        if ($import->status !== Import::READY) {
            throw ValidationException::withMessages(['import' => __('Wait until it’s read, then move it.')]);
        }
        if (Imports::cleared($import)) {
            throw ValidationException::withMessages(['import' => Imports::clearedMessage()]);
        }
        if ($import->machine === null) {
            throw ValidationException::withMessages(['machine' => __('Choose the machine to move it to first.')]);
        }
        try {
            DokployMove::assertOwnMachine($import, $import->machine);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['machine' => $e->getMessage()]);
        }

        // On the page it's the person's own Compose file going onto their own machine.
        if (! MoveImport::start($import, $request->user(), compose: true)) {
            throw ValidationException::withMessages(['import' => __('It’s already moving. Move it again once that’s done.')]);
        }
        Activity::record($workspace, 'import.move', $import->label, $import->machine);

        return back();
    }

    #[Audited]
    public function copyData(Request $request, Workspace $workspace, Import $import, DokployData $data): RedirectResponse
    {
        abort_unless(DokployData::enabled(), 404);
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It runs in containers on the machine, which takes what managing machines does.
        Gate::authorize('manageMachines', $workspace);
        if (! $import->items()->where('state', 'done')->whereNotNull('service')->exists()) {
            throw ValidationException::withMessages(['import' => __('Move the services first, then copy their data.')]);
        }

        try {
            $started = $data->start($import, $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }
        if ($started === 0) {
            // Each database's row says why: skipped, already copying, or what's missing.
            throw ValidationException::withMessages(['import' => __('No copy started. Each database’s row says why.')]);
        }
        Activity::record($workspace, 'import.copy', $import->label, $import->machine, meta: ['databases' => $started]);

        return back();
    }

    #[Audited]
    public function switchDomains(Request $request, Workspace $workspace, Import $import, DokploySwitch $switch): RedirectResponse
    {
        $back = $request->boolean('back');
        // Turned off, a switch can't start, but one started before can always be switched back: it's the way out.
        abort_unless(DokploySwitch::on() || $back, 404);
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It runs on the machine, which takes what managing machines does.
        Gate::authorize('manageMachines', $workspace);
        // Switch back even where Dokploy's apps don't answer: the dialog asks a second time for it.
        $force = $back && $request->boolean('force');

        try {
            $back ? $switch->back($import, $request->user(), $force) : $switch->start($import, $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }
        Activity::record($workspace, $back ? 'import.switch_back' : 'import.switch', $import->label, $import->machine, meta: $force ? ['force' => true] : []);

        return back();
    }

    #[Audited]
    public function handoff(Request $request, Workspace $workspace, Import $import, DokployHandoff $handoff): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It stops and starts containers and the machine's proxy, as root on the machine.
        Gate::authorize('manageMachines', $workspace);
        $back = $request->boolean('back');
        // Turned off, it isn't there, but for handing back what may be on ServerOS's proxy still.
        abort_unless(DokployHandoff::enabled() || ($back && $handoff->givesBack($import)), 404);

        try {
            $done = $back ? $handoff->back($import, $request->user()) : $handoff->start($import, $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }
        // Stopping a stuck check gives nothing back: it hadn't changed anything.
        Activity::record($workspace, match (true) {
            $done === 'cancelled' => 'import.handoff_cancel',
            $back => 'import.handoff_back',
            default => 'import.handoff',
        }, $import->label, $import->machine);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // Checked under the row's lock, so a switch or a copy can't start in between. Its routes in Traefik can only be taken
        // out from here, and its items are what lets go of a Dokploy container a copy adopted: deleted, it would stay
        // ServerOS's. So is it what lets go of Traefik after a switch back, and takes the apps off Dokploy's network.
        // Without its machine, there's nothing left to let go of.
        $live = DB::transaction(function () use ($import) {
            $locked = Import::query()->whereKey($import->id)->lockForUpdate()->first();
            if ($locked !== null && DokploySwitch::live($locked)) {
                // Its ports go back first: switching its domains back waits for that.
                return in_array($locked->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $locked->handed_at !== null
                    ? __('Its ports 80 and 443 are handed over to ServerOS’s proxy, or being handed over. Hand them back before discarding it.')
                    : __('Its domains are switched to ServerOS. Switch them back before discarding it.');
            }
            if ($locked !== null && $locked->items()->where(fn ($q) => $q->whereIn('data_state', DokployData::BUSY)
                ->when($locked->machine_id !== null, fn ($q) => $q->orWhereNotNull('data_adopted')))->exists()) {
                throw ValidationException::withMessages(['import' => __('Wait until its data has copied and ServerOS has let go of Dokploy’s database containers, then discard it.')]);
            }
            // A take-over of Traefik its handoff sent may still take: only the import knows to let go of it.
            if ($locked !== null && ($why = app(DokployHandoff::class)->unfinished($locked)) !== null) {
                throw ValidationException::withMessages(['import' => $why]);
            }
            if ($locked !== null && ($why = DokploySwitch::unfinished($locked)) !== null) {
                throw ValidationException::withMessages(['import' => $why]);
            }
            $locked?->delete();

            return null;
        });
        if ($live !== null) {
            throw ValidationException::withMessages(['import' => $live]);
        }
        Activity::record($workspace, 'import.delete', $import->label);

        return to_route('workspace.projects.index', $workspace);
    }

    private function owned(Workspace $workspace, Import $import): void
    {
        abort_unless($import->workspace_id === $workspace->id, 404);
    }
}
