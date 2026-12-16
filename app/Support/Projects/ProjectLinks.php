<?php

namespace App\Support\Projects;

use App\Mcp\Tools\Deploy\Deploys;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Project;
use App\Models\ProjectLink;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\DaemonFacts;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Integrations\OpenBao\SecretReferences;
use RuntimeException;

class ProjectLinks
{
    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly Connections $connections,
    ) {}

    public function connect(ProjectLink $link, User $user): void
    {
        $link->loadMissing(['app.machine', 'resource.machine', 'project']);
        $app = $link->app;
        $resource = $link->resource;
        if ($app->machine->workspace_id !== $link->project->workspace_id || $resource->machine->workspace_id !== $link->project->workspace_id) {
            $link->forceFill(['state' => 'failed', 'error' => 'One of its machines moved to another workspace.'])->save();

            return;
        }

        if ($this->lastDeploy($app) === null) {
            $link->forceFill(['state' => 'pending', 'error' => null])->save();

            return;
        }

        $resourceDeploy = $this->lastDeploy($resource);
        $template = $resource->template ?? ($resourceDeploy !== null ? $this->connections->templateOf($resourceDeploy) : null);
        if ($resourceDeploy === null || $template === null) {
            $link->forceFill(['state' => 'pending', 'error' => null])->save();

            return;
        }

        $host = $this->host($link->project, $app, $resource, $template);
        if ($host === null) {
            $link->forceFill(['state' => 'pending', 'error' => null])->save();

            return;
        }

        $spec = (array) $resourceDeploy->command['job'];
        $current = (array) (Placement::latestDeploy($app->machine, $app->name)?->command['job']['env'] ?? []);
        try {
            $set = $this->connections->env($template, $spec, $host, SecretReferences::usedBy($link->project->workspace), $current);
        } catch (RuntimeException $e) {
            $link->forceFill(['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return;
        }
        // A URL left out because it would be built from a secret reference goes, so the app never keeps an older one.
        // One the app holds as a reference of its own stays: that's how it gets the whole URL from OpenBao.
        $leftOut = array_values(array_filter(
            array_diff(array_keys($this->connections->env($template, $spec, $host)), array_keys($set)),
            fn (string $name) => ! SecretReferences::isReference($current[$name] ?? null),
        ));
        $this->write($link, $app, $set, $leftOut, $user, array_keys($set));
    }

    /**
     * What an applied link left out, for the project page: a connection URL
     * can't be built when the database's login is a reference to a secret in
     * OpenBao, so the link takes any such URL off the app (one the app set
     * by hand included) and says applied all the same. Nothing when the app
     * holds each one as a reference of its own, or when nothing was left out.
     */
    public function note(ProjectLink $link, bool $openBao): ?string
    {
        if ($link->state !== 'applied' || ! $openBao) {
            return null;
        }
        $link->loadMissing(['app.machine', 'resource.machine']);
        $resourceDeploy = $this->lastDeploy($link->resource);
        $template = $link->resource->template ?? ($resourceDeploy !== null ? $this->connections->templateOf($resourceDeploy) : null);
        if ($resourceDeploy === null || $template === null) {
            return null;
        }
        $spec = (array) $resourceDeploy->command['job'];
        $current = (array) (Placement::latestDeploy($link->app->machine, $link->app->name)?->command['job']['env'] ?? []);
        try {
            $built = array_keys($this->connections->env($template, $spec, 'host', true, $current));
            $left = array_diff(array_keys($this->connections->env($template, $spec, 'host')), $built);
        } catch (RuntimeException) {
            return null;
        }
        $left = array_values(array_filter($left, fn (string $name) => ! SecretReferences::isReference($current[$name] ?? null)));

        if ($left === []) {
            return null;
        }
        $text = ':urls for :app can’t be built, because the database’s login is kept in OpenBao, which ServerOS never reads. Give :app the whole value as a reference to a secret (bao://…), or give the database a plain login.';

        return is_string($line = __($text, ['urls' => implode(', ', $left), 'app' => $link->app->name])) ? $line : $text;
    }

    public function disconnect(ProjectLink $link, User $user): void
    {
        $link->loadMissing(['app.machine']);
        $names = (array) ($link->env ?? []);
        if ($link->state === 'applied' && $names !== []) {
            try {
                $this->write($link, $link->app, [], $names, $user, []);
            } catch (RuntimeException $e) {
                report($e);
            }
        }
    }

    public function retry(Project $project, User $user): void
    {
        foreach ($project->links()->where('state', '!=', 'applied')->get() as $link) {
            $this->connect($link, $user);
        }
    }

    public function deployFinished(DaemonJob $job): void
    {
        if ($job->kind !== 'deploy' || $job->state !== 'succeeded' || ! is_string($job->service) || $job->user === null) {
            return;
        }

        $nodes = ProjectNode::query()
            ->where('machine_id', $job->machine_id)
            ->where('name', $job->service)
            ->get();

        foreach ($nodes as $node) {
            $column = $node->isApp() ? 'app_node_id' : 'resource_node_id';
            foreach (ProjectLink::query()->where($column, $node->id)->where('state', '!=', 'applied')->get() as $link) {
                $this->connect($link, $job->user);
            }
        }
    }

    /**
     * The port a project's database or service listens on, from its own
     * deploy: an app's deploy under the same name never says, and a port
     * the machine keeps for itself is never one.
     */
    public function port(ProjectNode $resource): ?int
    {
        $deploy = $resource->isApp()
            ? Placement::latestDeploy($resource->machine, $resource->name)
            : DaemonJob::query()
                ->where('machine_id', $resource->machine_id)
                ->where('kind', 'deploy')
                ->where('service', $resource->name)
                ->whereIn('state', ['queued', 'running', 'succeeded'])
                ->latest()
                ->limit(20)
                ->get()
                ->first(fn (DaemonJob $job) => ! AppDeploys::isApp($job->command['job'] ?? null));
        $spec = $deploy?->command['job'] ?? null;
        $port = $spec['port'] ?? $spec['env']['PORT'] ?? null;

        return is_numeric($port) && ProjectNetwork::offers((int) $port) ? (int) $port : null;
    }

    private function lastDeploy(ProjectNode $node): ?DaemonJob
    {
        return Deploys::lastDeploy($node->machine, $node->name);
    }

    private function host(Project $project, ProjectNode $app, ProjectNode $resource, string $template): ?string
    {
        if ($app->machine_id === $resource->machine_id && (Connections::TEMPLATES[$template]['bridge'] ?? false)) {
            return DaemonFacts::dockerBridge($resource->machine->facts ?? []);
        }

        $provider = $project->members()->where('machine_id', $resource->machine_id)->first();
        if ($provider === null || $provider->state !== 'up') {
            return null;
        }
        if (! ProjectNetwork::isUp($project, $app->machine)) {
            return null;
        }

        return $provider->setRelation('project', $project)->address();
    }

    /**
     * @param  array<string, string>  $set
     * @param  list<string>  $remove
     * @param  list<string>  $remember
     */
    private function write(ProjectLink $link, ProjectNode $app, array $set, array $remove, User $user, array $remember): void
    {
        $machine = $app->machine;
        if ($machine->workspace_id !== $link->project->workspace_id) {
            return;
        }
        $last = Placement::latestDeploy($machine, $app->name);
        if ($last === null || ! $last->isRetryable()) {
            $link->forceFill(['state' => 'failed', 'error' => "{$app->name} has no deploy to change yet. Deploy it, then connect it again."])->save();

            return;
        }

        $spec = $last->command['job'];
        $repo = (string) ($spec['repo'] ?? '');
        if (Deploys::fromUpload($repo) && ! (DeploySource::fromRepoUrl($repo)?->usable() ?? false)) {
            $link->forceFill(['state' => 'failed', 'error' => "The code uploaded for {$app->name}’s live version has been cleared. Upload it again, then connect it again."])->save();

            return;
        }

        $env = (array) ($spec['env'] ?? []);
        // A connection URL the app holds as an OpenBao reference of its own is never the link's: an older link
        // may have set a plain one there before the app swapped it, so it's neither removed nor remembered as the link's.
        // Anything else the link set, a reference to the database's password included, goes with it.
        $urls = $this->connections->urlSettings();
        $own = fn (string $name) => in_array($name, $urls, true) && SecretReferences::isReference($env[$name] ?? null);
        $remove = array_values(array_filter($remove, fn (string $name) => ! $own($name)));
        $next = array_diff_key([...$env, ...$set], array_flip($remove));
        if ($next == $env) {
            $link->forceFill(['state' => 'applied', 'error' => null, 'env' => $remember ?: array_values(array_filter((array) $link->env, fn (string $name) => ! $own($name)))])->save();

            return;
        }

        if (($reason = $this->queue->unavailable($machine, 'deploy')) !== null) {
            $link->forceFill(['state' => 'pending', 'error' => $reason])->save();

            return;
        }

        $spec['env'] = (object) $next;
        try {
            $this->queue->deploy($machine, $user, $spec);
        } catch (RuntimeException $e) {
            $link->forceFill(['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return;
        }
        $link->forceFill(['state' => 'applied', 'error' => null, 'env' => $remember])->save();
    }
}
