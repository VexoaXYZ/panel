<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Present;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppDomainChange;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\AppSchedules;
use App\Support\Deploys\AppVersions;
use App\Support\Deploys\BuildSettings;
use App\Support\Deploys\DeployHooks;
use App\Support\Deploys\DeployOnPush;
use App\Support\Deploys\SiteSwitches;
use App\Support\Projects\AppSettings;

final class GetApp extends Tool
{
    public function name(): string
    {
        return 'get_app';
    }

    public function title(): string
    {
        return 'Get a deployed app';
    }

    public function description(): string
    {
        return 'Shows an app (or template stack) ServerOS deployed on a machine: the live version (its deploy id, commit, when and by whom), where its code comes from (a Git repository’s address, or an uploaded .zip and whether it’s still on hand), its domains and URL, port and health check, the names of its settings (never their values) and which of them mention its domain, its running containers as list_services shows them, its earlier versions (successful deploys, newest first, and whether each one’s container is still kept on the machine for rollback), `rollback` (the versions rollback_app can switch to, and whether their data can go back too: withData, from a snapshot taken at dataFrom), snapshotBeforeDeploy (whether deploys snapshot its data first), deployOnPush (whether each push to a branch of its GitHub repository deploys it, and onlyNewest: whether pushes that come in while it deploys wait, with a newer one replacing them), `site` (its site switches: maintenance page, password, www redirect and path redirects, which update_site_settings changes), `limits` (the CPU and memory limits set for its container, the ones its machine reports the live container runs with as applied, why they can’t be set when they can’t, and the machine’s CPUs and memory as max), `database` (the database snapshotted with it: setting auto follows its settings like DATABASE_URL, current is the one that comes to now), `build` (how it’s built and run, from its latest deploy even if that failed: method, Dockerfile, Railpack commands, port, health check, volumes, release and post-deploy commands, and each setting’s name with whether the build and the running app get it; update_app_settings changes them), `branch` (the branch it follows), `lastFailure` (why its latest deploy failed, in plain words, while that’s still the last word), `deployHook` (whether it has a deploy address, never the address), `schedules` (its scheduled commands and how each last ran), and its latest deploys with their state. '
            .'Use it before deploy_new_version, rollback_app, redeploy_app (an earlier version’s id builds it again) or set_app_domain. app is the name it was deployed as (list_deploys shows them), app:<name>, or one of its services.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), app:<name>, or one of its services’ keys or names.', maxLength: 300),
        ], ['machine', 'app']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', Deploys::reference()],
            'app' => ['required', Deploys::reference()],
        ]);
        $machine = $context->machine($data['machine']);
        $app = Deploys::appName($context, $machine, $data['app']);

        $live = Deploys::lastDeploy($machine, $app);
        $recent = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', $app)
            ->with('user:id,name')->latest()->limit(5)->get();
        $recent->each(fn (DaemonJob $job) => $job->setRelation('machine', $machine));
        $spec = ($live ?? $recent->first())?->command['job'] ?? [];
        $repo = (string) ($spec['repo'] ?? '');
        $fromCode = $repo !== '';
        $upload = Deploys::upload($repo);
        $domains = array_values($spec['domains'] ?? []);
        $port = isset($spec['port']) ? (int) $spec['port'] : null;

        $liveIds = $live === null ? [] : [$app => $live->id];

        return [
            'app' => $app,
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'kind' => $fromCode ? 'app' : 'stack',
            'live' => $live === null ? null : [
                'deployId' => $live->id,
                'commit' => $fromCode ? ($live->command['job']['commit'] ?? null) : null,
                'deployedAt' => $live->created_at?->toIso8601String(),
                'by' => $live->startedByName(),
            ],
            'source' => match (true) {
                ! $fromCode => null,
                Deploys::fromUpload($repo) => [
                    'type' => 'upload',
                    'filename' => $upload?->filename,
                    'stillOnHand' => $upload?->usable() ?? false,
                ],
                default => ['type' => 'git', 'repo' => $repo],
            },
            'domains' => $domains,
            'url' => $domains !== [] ? "https://{$domains[0]}" : ($port !== null ? $machine->localAddress($port) : null),
            'port' => $port,
            'healthPath' => $spec['health']['path'] ?? null,
            'settings' => array_map('strval', array_keys((array) ($spec['env'] ?? []))),
            'settingsMentioningDomain' => $live !== null && $fromCode ? AppVersionController::mentions($live) : [],
            'canDeployNewVersion' => $fromCode && $live !== null,
            'canChangeDomain' => $live !== null && AppDeploys::isApp($live->command['job'] ?? null) && AppDomainChange::possible((array) $live->command['job'], $context->workspace->id),
            'services' => $this->services($context, $machine, $app, $fromCode),
            'versions' => $fromCode ? $this->versions($machine, $app, $live) : [],
            'snapshotBeforeDeploy' => $machine->snapshotsBeforeDeploy($app),
            'deployOnPush' => DeployOnPush::setting($machine, $app),
            'site' => $fromCode ? array_diff_key(SiteSwitches::props($machine, $app, $domains), ['job' => true]) : null,
            'limits' => $fromCode && $live !== null ? AppVersionController::limitsProps($machine, $live) : null,
            'database' => $fromCode && $live !== null ? AppVersionController::databaseProps($machine, $live) : null,
            'rollback' => $fromCode ? array_map(fn (array $v) => [
                'commit' => $v['commit'],
                'live' => $v['live'],
                'withData' => $v['restore'] !== [],
                'dataFrom' => $v['dataAt'],
            ], AppVersions::for($machine, $app)) : [],
            'recentDeploys' => $recent->map(fn (DaemonJob $job) => Deploys::present($job, $context, $liveIds))->values()->all(),
            'build' => ($latest = AppDeploys::spec($machine, $app)) === null ? null : BuildSettings::fromSpec($latest)->toArray(AppSettings::managedNames($machine, $app)),
            'branch' => $fromCode && ! Deploys::fromUpload($repo) ? DeployOnPush::setting($machine, $app)['branch'] : null,
            'lastFailure' => AppDeploys::lastFailure($machine, $app),
            'deployHook' => AppDeploys::isApp($latest) && ! Deploys::fromUpload($repo) ? array_diff_key(DeployHooks::props($machine, $app), ['hint' => true]) : null,
            'schedules' => AppSchedules::props($machine, $app),
            'pageUrl' => $context->url($fromCode ? "/machines/{$machine->id}/services/app:{$app}" : "/machines/{$machine->id}"),
            'note' => $live === null ? 'No deploy of it has succeeded yet: recentDeploys shows how the latest went.' : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function services(McpContext $context, Machine $machine, string $app, bool $fromCode): array
    {
        if ($fromCode) {
            $found = AppReleases::find($machine, $app);

            return $found === null ? [] : [Present::service($machine, $context->describeService($machine, $found), $context)];
        }

        return array_values($context->services($machine)
            ->filter(fn (array $s) => ($s['details']['compose_project'] ?? null) === "serveros-{$app}")
            ->map(fn (array $s) => Present::service($machine, $context->describeService($machine, $s), $context))
            ->all());
    }

    /** @return list<array<string, mixed>> */
    private function versions(Machine $machine, string $app, ?DaemonJob $live): array
    {
        $containers = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            $release = is_array($service) ? AppReleases::parse($service['name'] ?? null) : null;
            if ($release !== null && $release['app'] === $app) {
                $containers[$release['commit']] = $service['status'] ?? 'unknown';
            }
        }

        return array_values(DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', $app)->where('state', 'succeeded')
            ->with('user:id,name')->latest()->limit(10)->get()
            ->filter(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null))
            ->map(function (DaemonJob $job) use ($containers, $live): array {
                $commit = (string) ($job->command['job']['commit'] ?? '');
                $repo = (string) ($job->command['job']['repo'] ?? '');

                return [
                    'deployId' => $job->id,
                    'commit' => $commit,
                    'live' => $job->id === $live?->id,
                    'deployedAt' => $job->created_at?->toIso8601String(),
                    'by' => $job->startedByName(),
                    'source' => Deploys::fromUpload($repo) ? 'upload' : 'git',
                    'repo' => Deploys::publicRepo($repo),
                    'domains' => array_values($job->command['job']['domains'] ?? []),
                    'container' => $containers[substr($commit, 0, 12)] ?? null,
                ];
            })->all());
    }
}
