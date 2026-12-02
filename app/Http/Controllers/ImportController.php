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

        $machine = isset($data['machine']) ? $workspace->machines()->whereKey($data['machine'])->first() : null;
        $import = Imports::start($workspace, $request->user(), $machine, $data['source'], $label, $credentials);
        Activity::record($workspace, 'import.create', $import->label, meta: ['platform' => 'dokploy', 'source' => $import->source]);

        return to_route('workspace.imports.show', [$workspace, $import]);
    }

    public function show(Workspace $workspace, Import $import): Response
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);

        return Inertia::render('workspace/ImportShow', [
            'workspace' => $workspace->toPageProps(),
            'summary' => Imports::present($import),
            'preview' => fn () => Imports::preview($import),
            'moves' => fn () => Imports::moves($import),
            // Moved apps whose domains Switch domains would send to ServerOS (not those behind basic auth).
            'switchable' => fn () => $import->machine === null || $import->status !== Import::READY ? 0 : count(app(DokploySwitch::class)->targets($import, $import->machine)),
            // Moved apps Hand over ports would give their domains to ServerOS's proxy (with those behind basic auth).
            'handable' => fn () => $import->machine === null || $import->status !== Import::READY ? 0 : count(app(DokployHandoff::class)->plan($import, $import->machine)['targets']),
            // What has to be sorted out before Hand over ports can run: shown with it, or instead of it.
            'handoffProblems' => fn () => $import->machine === null || $import->status !== Import::READY ? [] : app(DokployHandoff::class)->plan($import, $import->machine)['problems'],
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
        // What's moved is on that machine: the rest has to go there too.
        if ($import->items()->whereNotNull('service')->exists() && ($data['machine'] ?? null) !== $import->machine_id) {
            throw ValidationException::withMessages(['machine' => __('Services have moved to this machine already, so the rest move there too.')]);
        }

        $import->forceFill(['machine_id' => $data['machine'] ?? null])->save();
        $import->load('machine');
        Activity::record($workspace, 'import.update', $import->label, meta: ['machine' => $import->machine?->name]);

        return back();
    }

    #[Audited]
    public function move(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        if ($import->status !== Import::READY) {
            throw ValidationException::withMessages(['import' => __('Wait until it’s read, then move it.')]);
        }
        if ($import->machine === null) {
            throw ValidationException::withMessages(['machine' => __('Choose the machine to move it to first.')]);
        }

        Activity::record($workspace, 'import.move', $import->label, $import->machine);
        MoveImport::dispatch($import->id, (int) $request->user()?->id);

        return back();
    }

    #[Audited]
    public function copyData(Request $request, Workspace $workspace, Import $import, DokployData $data): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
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
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        $back = $request->boolean('back');

        try {
            $back ? $switch->back($import, $request->user()) : $switch->start($import, $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }
        Activity::record($workspace, $back ? 'import.switch_back' : 'import.switch', $import->label, $import->machine);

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
        // Its routes in Traefik can only be taken out from here. Checked under the row's lock, so a switch can't start in between.
        $discarded = DB::transaction(function () use ($import) {
            $locked = Import::query()->whereKey($import->id)->lockForUpdate()->first();
            if ($locked !== null && DokploySwitch::live($locked)) {
                return false;
            }
            $locked?->delete();

            return true;
        });
        if (! $discarded) {
            throw ValidationException::withMessages(['import' => __('Its domains are switched to ServerOS. Switch them back before discarding it.')]);
        }
        Activity::record($workspace, 'import.delete', $import->label);

        return to_route('workspace.projects.index', $workspace);
    }

    private function owned(Workspace $workspace, Import $import): void
    {
        abort_unless($import->workspace_id === $workspace->id, 404);
    }
}
