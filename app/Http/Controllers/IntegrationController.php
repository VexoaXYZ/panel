<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Support\Integrations\IntegrationCatalogue;
use App\Support\Integrations\WorkspaceIntegrations;
use App\Support\Monitors\AlertKinds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class IntegrationController extends Controller
{
    public function index(Request $request, Workspace $workspace, WorkspaceIntegrations $integrations): Response
    {
        $user = $request->user();
        $alerts = Gate::allows(WorkspaceIntegrations::MACHINES, $workspace);

        return Inertia::render('workspace/Integrations', [
            'workspace' => $workspace->toPageProps(),
            'categories' => IntegrationCatalogue::categories(),
            ...$integrations->props($workspace, $user),
            'alerts' => $alerts ? AlertKinds::props($workspace, true) : null,
        ]);
    }
}
