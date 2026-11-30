<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Edition;
use App\Support\Updates\PanelBackups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class PanelBackupController extends Controller
{
    public static function visible(Request $request, Workspace $workspace): bool
    {
        return (bool) config('serveros.install.docker') && Edition::installAdmin($request->user(), $workspace);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace): RedirectResponse
    {
        abort_unless(self::visible($request, $workspace), 404);

        $validated = $request->validate([
            'frequency' => ['required', Rule::in(['daily', 'weekly'])],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:0,6'],
            'keep' => ['required', 'integer', 'between:1,365'],
        ], [
            'time.regex' => __('Enter a time like 03:17.'),
        ]);

        $before = PanelBackups::settings();
        PanelBackups::save($validated);
        $after = PanelBackups::settings();

        if ($before !== $after) {
            Activity::record($workspace, 'panel.backups', 'ServerOS', meta: ['from' => $before, 'to' => $after]);
        } else {
            AuditContext::nothingChanged();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Backup schedule saved.')]);

        return back();
    }
}
