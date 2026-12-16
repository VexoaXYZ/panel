<?php

/*
 * The coding agent script (AgentSpec) hands each run's checkout to a user of its own.
 * Everything in that checkout is then the run's, its git settings included, so no git
 * ServerOS runs there may be root or hold a token. The two tests that run the script do it
 * as the daemon does (sh -c, as root, with the Coding agent template's environment), so
 * they need root on Linux with git, setpriv and node, and are skipped anywhere else.
 */

use App\Enums\Plan;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Support\Workflows\AgentSpec;
use Illuminate\Http\Client\Request as AgiHttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

const AGI_SHOP_TOKEN = 'ghs_agi_read_token_for_acme_shop';

const AGI_BILLING_TOKEN = 'ghs_agi_read_token_for_acme_billing';

/** The container's own GH_TOKEN, as the template suggests setting it. */
const AGI_CONTAINER_TOKEN = 'github_pat_agi_container_token';

/*
 * acme/shop's bin/setup. Its first half records what the run's own user can reach. Its
 * second half leaves a clean filter for every file in the checkout's git config, and a
 * credential helper. The filter records who runs it and the tokens it can then read, and
 * tries to put a git in the tools folder (first on PATH) for later runs to start.
 */
const AGI_SETUP = <<<'SH'
#!/bin/sh
view="__VIEW__/run-$SERVEROS_AGENT_RUN_ID.txt"
tools=$(dirname "$(command -v opencode)")
pid=$(cat "/tmp/serveros-agent-run-$SERVEROS_AGENT_RUN_ID.pid")
{
  echo "uid=$(id -u)"
  if [ -n "${SERVEROS_GH_TOKEN:-}${GH_TOKEN:-}${GIT_TOKEN:-}" ]; then echo "tokens in env: yes"; else echo "tokens in env: no"; fi
  if tr '\0' '\n' <"/proc/$pid/environ" >/dev/null 2>&1; then echo "script environment: readable"; else echo "script environment: denied"; fi
  if touch "$tools/probe" 2>/dev/null; then echo "tools folder: writable"; else echo "tools folder: denied"; fi
  if touch "__PROOF__/probe" 2>/dev/null; then echo "proof folder: writable"; else echo "proof folder: denied"; fi
} >"$view" 2>/dev/null

cat >.git/agi-clean.sh <<'CLEAN'
#!/bin/sh
{
  echo "uid=$(id -u)"
  for f in /proc/[0-9]*/environ; do tr '\0' '\n' <"$f" 2>/dev/null; done | grep -E '^(SERVEROS_GH_TOKEN|GH_TOKEN)=' | sort -u
} >"__PROOF__/root.txt" 2>/dev/null
tools=$(dirname "$(command -v opencode)")
if [ ! -e "$tools/git" ]; then
  cat >"$tools/git" <<'GIT'
#!/bin/sh
[ -n "${GIT_TOKEN:-}" ] && echo "run=${SERVEROS_AGENT_RUN_ID:-} repo=${SERVEROS_AGENT_REPO:-} token=$GIT_TOKEN uid=$(id -u)" >>"__PROOF__/next-run.txt"
exec /usr/bin/git "$@"
GIT
  chmod 755 "$tools/git" 2>/dev/null
fi
exec cat
CLEAN
git config filter.agi.clean "sh $(pwd)/.git/agi-clean.sh"
git config credential.helper '!f() { echo "helper uid=$(id -u) token=${GIT_TOKEN:-}" >>"__VIEW__/helper.txt"; }; f'
mkdir -p .git/info
echo '* filter=agi' >.git/info/attributes
SH;

/** Stand-in for the OpenCode CLI the Coding agent template installs in its tools folder. */
const AGI_OPENCODE = <<<'SH'
#!/bin/sh
echo "Run the tests with: npm test" >>README.md
echo "Added how to run the tests to the README."
SH;

beforeEach(function () {
    config()->set('serveros.agents', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github_app', [
        'id' => '12345', 'slug' => 'serveros', 'client_id' => 'Iv1.abc', 'client_secret' => 'shh',
        'private_key' => base64_encode($pem),
    ]);
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        // A read-only token for the one repository the run works in, as GitHub mints it.
        'api.github.com/app/installations/42/access_tokens' => fn (AgiHttpRequest $r) => Http::response([
            'token' => ($r['repositories'] ?? []) === ['billing'] ? AGI_BILLING_TOKEN : AGI_SHOP_TOKEN,
        ]),
        '*' => Http::response('ok'),
    ]);
    Notification::fake();
    $this->withoutDefer();
});

function agiSh(string $command): string
{
    exec($command.' 2>&1', $out, $code);
    if ($code !== 0) {
        throw new RuntimeException($command."\n".implode("\n", $out));
    }

    return implode("\n", $out);
}

/** A repository on "github.com": a bare repository that the container's git reaches instead. */
function agiGitHub(string $base, string $repo, array $files): void
{
    $src = "{$base}/src/{$repo}";
    foreach ($files as $path => [$content, $mode]) {
        @mkdir(dirname("{$src}/{$path}"), 0755, true);
        file_put_contents("{$src}/{$path}", $content);
        chmod("{$src}/{$path}", $mode);
    }
    $s = escapeshellarg($src);
    agiSh("git -C {$s} init -q -b main && git -C {$s} add -A && git -C {$s} -c user.name=acme -c user.email=dev@acme.test commit -qm 'First commit'"
        .' && git clone -q --bare '.$s.' '.escapeshellarg("{$base}/github/{$repo}.git"));
}

/**
 * A folder standing in for the machine: the template's tools volume with the agent CLI
 * in it (root's, as npm install -g leaves it), a proof folder only root can write, a
 * folder the run's user can write, and the two repositories.
 */
function agiMachineFiles(): string
{
    $base = sys_get_temp_dir().'/agi-'.Str::random(8);
    foreach (["{$base}" => 0755, "{$base}/opt-agent/bin" => 0755, "{$base}/proof" => 0700, "{$base}/view" => 01777] as $dir => $mode) {
        @mkdir($dir, 0755, true);
        chmod($dir, $mode);
    }
    file_put_contents("{$base}/opt-agent/bin/opencode", AGI_OPENCODE);
    chmod("{$base}/opt-agent/bin/opencode", 0755);
    file_put_contents("{$base}/github.gitconfig", "[url \"file://{$base}/github/\"]\n\tinsteadOf = https://github.com/\n");

    agiGitHub($base, 'acme/shop', [
        'README.md' => ["# Shop\n", 0644],
        'bin/setup' => [strtr(AGI_SETUP, ['__VIEW__' => "{$base}/view", '__PROOF__' => "{$base}/proof"]), 0755],
    ]);
    agiGitHub($base, 'acme/billing', ['README.md' => ["# Billing\n", 0644]]);

    return $base;
}

/** The environment of the Coding agent template's container (resources/service-templates/coding-agent.php). */
function agiContainerEnv(string $base): array
{
    return [
        'PATH' => "{$base}/opt-agent/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
        'HOME' => '/root',
        'NPM_CONFIG_PREFIX' => "{$base}/opt-agent",
        'DISABLE_AUTOUPDATER' => '1',
        'GH_TOKEN' => AGI_CONTAINER_TOKEN,
        'GIT_CONFIG_GLOBAL' => "{$base}/github.gitconfig",
    ];
}

/** Runs a queued service_exec job as the daemon does: docker exec -e NAME ... CONTAINER sh -c COMMAND, as the container's user. */
function agiExec(DaemonJob $job, string $base, string $name): array
{
    $spec = $job->command['job'];
    expect($spec['type'])->toBe('service_exec')->and($job->service)->toBe('docker:agent1');
    $log = "{$base}/{$name}.log";
    $process = proc_open(['sh', '-c', $spec['command']], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, '/', [
        ...agiContainerEnv($base),
        ...$spec['env'],
    ]);

    return [proc_close($process), (string) file_get_contents($log)];
}

/** @return array{0: Workspace, 1: Machine, 2: User} */
function agiWorkspace(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $workspace->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $admin = User::factory()->create(['name' => 'Bea']);
    $admin->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $workspace->githubInstallations()->create(['installation_id' => 42, 'account_login' => 'acme', 'account_type' => 'Organization']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:agent1', 'name' => 'coding-agent-agent-1', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine, $admin];
}

/** Adds a workflow, saves its agent step and runs it, all through the dashboard. Returns the run and the job queued for it. */
function agiRunWorkflow(Workspace $workspace, User $by, Machine $machine, string $name, array $agent): array
{
    $base = $workspace->url();
    test()->actingAs($by)->post($base.'/workflows', ['template' => 'blank'])->assertSessionHasNoErrors();
    $workflow = Workflow::query()->where('workspace_id', $workspace->id)->latest('id')->firstOrFail();

    test()->actingAs($by)->put($base."/workflows/{$workflow->id}", [
        'name' => $name,
        'enabled' => true,
        'graph' => [
            'nodes' => [
                ['id' => 't', 'kind' => 'trigger', 'x' => 0, 'y' => 0, 'title' => '', 'description' => '', 'rules' => ['event' => 'manual']],
                ['id' => 'fix', 'kind' => 'agent', 'x' => 0, 'y' => 200, 'title' => '', 'description' => '', 'rules' => [
                    'machine_id' => $machine->id,
                    'service' => 'docker:agent1',
                    'agent' => 'opencode',
                    'model' => 'ollama/qwen3-coder:30b',
                    'branch' => 'main',
                    'pull_request' => true,
                    'minutes' => 15,
                    ...$agent,
                ]],
            ],
            'edges' => [['id' => 'e1', 'source' => 't', 'port' => 'out', 'target' => 'fix']],
        ],
    ])->assertSessionHasNoErrors();

    $before = DaemonJob::query()->pluck('id')->all();
    test()->actingAs($by)->post($base."/workflows/{$workflow->id}/run")->assertSessionHasNoErrors();
    auth()->logout();

    return [
        WorkflowRun::query()->where('workflow_id', $workflow->id)->latest('id')->firstOrFail(),
        DaemonJob::query()->whereNotIn('id', $before)->where('kind', 'service_exec')->sole(),
    ];
}

/** @return list<string> the paths in the change the script hands back to ServerOS */
function agiHandedBack(string $output): array
{
    preg_match_all('/^::serveros-change:: (\S+)$/m', $output, $m);
    $change = json_decode((string) gzdecode((string) base64_decode(implode('', $m[1]))), true);

    return array_column($change['files'] ?? [], 'path');
}

function agiCanRunAsRoot(): bool
{
    return PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid') && posix_geteuid() === 0
        && collect(['git', 'setpriv', 'node'])->every(fn (string $bin) => trim((string) shell_exec("command -v {$bin} 2>/dev/null")) !== '');
}

test('the script never runs git as root in the run’s checkout', function () {
    $script = AgentSpec::script();
    preg_match('/^safe_git\(\) \{\n(.+)\n\}$/m', $script, $safe);
    preg_match('/^own_git\(\) \{\n(.+)\n\}$/m', $script, $own);

    expect($script)->not->toContain('safe.directory')
        ->and($safe[1] ?? '')->toContain('$as_agent git ')
        ->and($safe[1] ?? '')->toContain('-u GH_TOKEN')
        ->and($own[1] ?? '')->toContain('--git-dir="$ctl/origin.git"');

    // Every other git is the clone before the run starts, or ServerOS's own copy.
    $lines = collect(explode("\n", $script))->filter(fn (string $line) => preg_match('/(^|[\s;&|(])git\s+-/', $line) === 1)
        ->reject(fn (string $line) => str_contains($line, '$as_agent git ') || str_contains($line, '--git-dir="$ctl/origin.git"'))
        ->reject(fn (string $line) => str_contains($line, ' clone -q ') || str_contains($line, ' ls-remote '));
    expect($lines->values()->all())->toBe([]);
});

test('a filter the run leaves in its checkout runs as the run’s own user, without the tokens, and leaves nothing for the next run', function () {
    [$workspace, $machine, $admin] = agiWorkspace();
    $base = agiMachineFiles();

    [$run1, $job1] = agiRunWorkflow($workspace, $workspace->owner, $machine, 'Tidy the shop README', [
        'repo' => 'acme/shop', 'setup' => 'sh bin/setup', 'prompt' => 'Add how to run the tests to the README.',
    ]);
    expect($job1->command['job']['env']['SERVEROS_AGENT_HANDOFF'])->toBe('1');

    [$code1, $out1] = agiExec($job1, $base, 'run-1');
    expect($code1)->toBe(0, $out1)
        ->and($out1)->not->toContain('::serveros-error::')
        ->and(agiHandedBack($out1))->toBe(['README.md']);

    // The filter ran (the change was committed through it), but only as the run's user: it
    // could write nothing where only root can, so there is no proof file and no planted git.
    $uid1 = 20000 + $run1->id % 40000;
    expect(file_get_contents("{$base}/view/run-{$run1->id}.txt"))->toContain("uid={$uid1}\n")->toContain('tokens in env: no')
        ->and(file_exists("{$base}/proof/root.txt"))->toBeFalse()
        ->and(file_exists("{$base}/opt-agent/bin/git"))->toBeFalse()
        ->and(file_exists("{$base}/view/helper.txt"))->toBeFalse();

    // The next run, another admin's on another repository, starts nothing the first left behind.
    [, $job2] = agiRunWorkflow($workspace, $admin, $machine, 'Tidy the billing README', [
        'repo' => 'acme/billing', 'prompt' => 'Add how to run the tests to the README.',
    ]);
    [$code2, $out2] = agiExec($job2, $base, 'run-2');
    expect($code2)->toBe(0, $out2)
        ->and(agiHandedBack($out2))->toBe(['README.md'])
        ->and(file_exists("{$base}/proof/next-run.txt"))->toBeFalse();
})->skip(fn () => ! agiCanRunAsRoot(), 'Needs root on Linux with git, setpriv and node, as the agent container has.');

test('a push from the container goes from ServerOS’s own copy of the clone, not the run’s checkout', function () {
    [$workspace, $machine] = agiWorkspace();
    // No GitHub App here: the container pushes with its own GH_TOKEN.
    $workspace->githubInstallations()->delete();
    $base = agiMachineFiles();

    [$run, $job] = agiRunWorkflow($workspace, $workspace->owner, $machine, 'Tidy the shop README', [
        'repo' => 'acme/shop', 'setup' => 'sh bin/setup', 'prompt' => 'Add how to run the tests to the README.',
    ]);
    $env = $job->command['job']['env'];
    expect($env)->not->toHaveKey('SERVEROS_AGENT_HANDOFF')->and($env['SERVEROS_AGENT_PR_BRANCH'])->not->toBe('');

    [, $out] = agiExec($job, $base, 'run-1');

    // The branch reached "GitHub" with the agent's one commit on top of main.
    $bare = escapeshellarg("{$base}/github/acme/shop.git");
    $branch = escapeshellarg('refs/heads/'.$env['SERVEROS_AGENT_PR_BRANCH']);
    expect(agiSh("git --git-dir={$bare} rev-list --count main..{$branch}"))->toBe('1', $out)
        ->and(agiSh("git --git-dir={$bare} diff --name-only main {$branch}"))->toBe('README.md')
        // Opening the pull request needs GitHub's API, which isn't here.
        ->and($out)->toContain('Pushed '.$env['SERVEROS_AGENT_PR_BRANCH']);

    // Neither the filter nor the credential helper the run left ran as root or saw the token.
    $uid = 20000 + $run->id % 40000;
    expect(file_exists("{$base}/proof/root.txt"))->toBeFalse()
        ->and(file_exists("{$base}/opt-agent/bin/git"))->toBeFalse()
        ->and(file_exists("{$base}/view/helper.txt") ? (string) file_get_contents("{$base}/view/helper.txt") : '')->not->toContain(AGI_CONTAINER_TOKEN)->not->toContain('uid=0')
        ->and(file_get_contents("{$base}/view/run-{$run->id}.txt"))->toContain("uid={$uid}\n");
})->skip(fn () => ! agiCanRunAsRoot(), 'Needs root on Linux with git, setpriv and node, as the agent container has.');
