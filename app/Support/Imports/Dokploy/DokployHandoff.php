<?php

namespace App\Support\Imports\Dokploy;

use App\Enums\WorkspacePermission;
use App\Http\Middleware\TrustCloudflare;
use App\Mcp\Tools\Service\ServiceView;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\SiteSwitches;
use App\Support\Domains\DomainResolver;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Monitors\MonitorAlerts;
use App\Support\Projects\Placement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Hands ports 80 and 443 from Dokploy's Traefik to ServerOS's own proxy, once
 * the domains are switched (DokploySwitch) and every domain Traefik serves
 * belongs to a moved app.
 *
 * Before anything stops: each HTTPS domain has to point at the machine and
 * not at a proxy such as Cloudflare's (ServerOS's proxy gets its certificates
 * over ports 80 and 443), and every login has to be one ServerOS's proxy
 * takes. Then Traefik is asked, through its API, for every domain it routes,
 * how each gets its certificate and what each router does on the way: a
 * domain no moved app has, a certificate from a DNS challenge, a wildcard or
 * one Traefik was given, or a check (forward auth, an IP allow list) the
 * proxy wouldn't carry over, stops the handoff before anything changes.
 *
 * Then a one-off container sets Traefik not to restart and stops it, and each
 * moved app is deployed again with its domains, which puts them on the
 * machine's proxy (Caddy by default), and on the network it had before the
 * switch joined it to Dokploy's, so nothing it runs needs Dokploy after. An
 * app behind basic auth in Dokploy gets the same login, set while it's on a
 * placeholder domain, so it's never served without it. Last, every domain is
 * asked for from the machine itself: the ports count as handed over only
 * once each answers, over HTTPS with a valid certificate where it had one,
 * and without a server error.
 *
 * If an app doesn't take its domains, or a domain doesn't answer, everything
 * goes back: another one-off container stops ServerOS's proxy and starts
 * Traefik, restarting as it did before, and checks Traefik has the ports.
 * Handing back does the same, then puts the switched apps back on Dokploy's
 * network, where Traefik's routes reach them. Unless apps on the machine
 * have domains on ServerOS's proxy by then that Traefik has no route for
 * (other apps', or one the import's own apps were given since): the proxy
 * keeps the ports, and the handoff ends failed, saying
 * which, for a person to deal with and hand back. A handoff that stalls once
 * Traefik may be stopped is handed back by the watchdog
 * (imports:watch-handoffs), or as soon as the machine is back when it went
 * offline, and a hand back that didn't finish is tried again. The watchdog
 * runs in the panel: while the panel is down, nothing hands back.
 *
 * Off unless the panel turns it on (imports.dokploy.handoff). Turned off, a
 * handoff that may have stopped Traefik is still handed back.
 *
 * Each one-off container says it's done on the machine's loopback, where its
 * deploy's health check asks: a step that fails, or runs out of time, fails
 * its deploy, however long it took. Each runs once only, and is removed
 * once it's done.
 *
 * @phpstan-import-type Service from DokploySnapshot
 * @phpstan-import-type Domain from DokploySnapshot
 *
 * @phpstan-type Target array{item: ImportItem, name: string, appName: string, domains: list<string>, https: bool, auth: array{user: string, password: string}|null, deploy: array<string, mixed>, took: int|null}
 */
final class DokployHandoff
{
    /** Partway through handing the ports over, or back. */
    public const BUSY = ['checking', 'freeing', 'routing', 'verifying', 'restoring', 'awaiting'];

    /** The one-off containers' service names start with it. */
    public const HELPER_PREFIX = 'dokploy-handoff-';

    /** What a handoff's one-off step is sent as, so it's known for one once its import is discarded. */
    public const STEP_TRIGGER = 'dokploy-handoff';

    /**
     * What a hand back's app deploys are sent as (putting switched apps back on Dokploy's network, and taking the
     * handoff's domains off apps behind basic auth): clean-up, so a workspace whose plan has lapsed can still hand back.
     */
    public const BACK = 'dokploy-hand-back';

    /** Dokploy's Traefik container. */
    public const TRAEFIK = 'dokploy-traefik';

    /** Partway, with Traefik stopped or about to be: the watchdog hands these back once they stall. */
    private const STOPPED = ['freeing', 'routing', 'verifying'];

    /**
     * What runs the one-off steps: the Docker CLI, with the machine's Docker socket, privileged for the stop and a hand
     * back. Pinned to the multi-platform index docker:27-cli pointed at (27.5.1), so a tag that moves can't change what runs.
     */
    private const HELPER_IMAGE = 'docker:27-cli@sha256:851f91d241214e7c6db86513b270d58776379aacc5eb9c4a87e5b47115e3065c';

    /** Each proxy ServerOS runs, by its systemd unit. */
    private const UNITS = ['caddy' => 'caddy', 'nginx' => 'nginx', 'apache' => 'apache2', 'traefik' => 'traefik'];

    /** Where an app behind basic auth waits while its login is set, served over plain HTTP. */
    private const PLACEHOLDER = 'serveros-handoff.invalid';

    /** The longest the panel waits on a step before it counts as stuck, and on a handoff with Traefik stopped before it's handed back. */
    private const TIMEOUT = 1800;

    /** How long a machine is quiet, with Traefik stopped, before the restore waits for it to come back. */
    private const OFFLINE = 120;

    /**
     * How long after the machine says hello again a job sent before it, with no word since, counts as lost: a daemon that
     * restarted says what it had running within moments, and one still running a step logs every few seconds.
     */
    private const LOST_AFTER = 180;

    /** How long after each hand back that didn't finish the watchdog tries again, by itself, once Traefik may have stopped. */
    private const RETRY_AFTER = [60, 120, 300, 600, 1200, 1800];

    /**
     * How long past its own time a step may go without word, for the image to pull and its container to start. A
     * restore quiet for longer never reached the machine, or its word was lost, and goes again: as a deploy, it would
     * count as stuck only once a deploy's whole time was up, half an hour on.
     */
    private const STEP_GRACE = 180;

    /** How long after a handoff ends the watchdog still looks on its machine for a step's container left behind. */
    private const TIDY_FOR = 86400;

    /** Where each step leaves its mark on the machine, so a step run once never runs again. */
    private const MARKS = '/var/lib/serveros-dokploy-handoff';

    /** The line a hand back ends with when it didn't finish but left something serving the ports, so trying again won't help. */
    private const SETTLED = 'serveros-handoff: settled';

    /** Seconds each one-off step may take before its deploy fails. */
    private const STEP_SECONDS = ['stop' => 120, 'verify' => 240, 'restore' => 165];

    /** Where the one-off steps say they're done, on the machine's loopback. */
    private const SIGNAL_PORT = 47100;

    /** How Traefik's restart policies read, as docker update takes them. */
    private const RESTART = '/^(no|always|unless-stopped|on-failure(:\d{1,3})?)$/';

    /**
     * Public suffixes of two labels that people register domains under (each
     * name under one is a registered domain of its own), for counting
     * certificates by registered domain.
     */
    private const SUFFIXES = [
        'co.uk', 'org.uk', 'me.uk', 'ltd.uk', 'plc.uk', 'net.uk', 'ac.uk', 'gov.uk', 'sch.uk',
        'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au', 'id.au', 'asn.au',
        'co.nz', 'net.nz', 'org.nz', 'ac.nz', 'govt.nz', 'geek.nz',
        'co.jp', 'ne.jp', 'or.jp', 'ac.jp', 'go.jp', 'co.kr', 'or.kr', 'ne.kr',
        'com.cn', 'net.cn', 'org.cn', 'com.hk', 'org.hk', 'com.tw', 'org.tw', 'com.sg', 'com.my', 'co.th', 'co.id', 'com.ph', 'com.vn',
        'co.in', 'net.in', 'org.in', 'firm.in', 'gen.in', 'ind.in', 'com.pk',
        'com.br', 'net.br', 'org.br', 'com.mx', 'org.mx', 'com.ar', 'com.co', 'com.pe', 'com.uy', 'com.ve', 'com.ec',
        'co.za', 'org.za', 'co.ke', 'com.ng', 'com.eg', 'co.il', 'org.il', 'com.tr', 'com.sa', 'com.ua', 'com.pl', 'com.gr', 'com.cy', 'com.mt', 'co.at', 'or.at',
        // Each name under these is someone else's: they're on the public suffix list too.
        'nip.io', 'sslip.io', 'duckdns.org',
    ];

    /** Dokploy's redirect to HTTPS, in its file settings: the one middleware ServerOS's proxy does the same as, once it's checked. */
    private const REDIRECT = 'redirect-to-https@file';

    /** The logins ServerOS's proxy takes: the daemon refuses any other username. */
    private const LOGIN_USER = '/^[A-Za-z0-9._@-]{1,64}$/';

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Whether handing over is turned on for this panel (imports.dokploy.handoff).
     * Off, nothing new is handed over; a handoff that may have stopped Traefik
     * is still handed back, by the watchdog or with Hand back.
     */
    public static function enabled(): bool
    {
        return (bool) config('imports.dokploy.handoff');
    }

    /**
     * Whether a service of this name on the machine is a handoff's one-off
     * step: one a handoff sent there (marked by its trigger, so it stays the
     * handoff's once its import is discarded). Until a handoff sends one,
     * the name is anyone's, even on an import's machine: an app of someone's
     * own named so is theirs, and the handoff doesn't take it over.
     */
    public static function isStep(Machine|int $machine, ?string $service): bool
    {
        if ($service === null || preg_match('/^'.preg_quote(self::HELPER_PREFIX, '/').'\d+$/', $service) !== 1) {
            return false;
        }
        $machine = $machine instanceof Machine ? $machine->id : $machine;

        return DaemonJob::query()->where('machine_id', $machine)->where('kind', 'deploy')->where('service', $service)->where('trigger', self::STEP_TRIGGER)->exists();
    }

    /**
     * Why a handoff's steps can't go out to the machine under this name, or
     * null: an app of someone's own there has it already. The handoff never
     * deploys over it, nor removes it: it says so, and nothing changes.
     */
    private static function nameTaken(Machine $machine, string $service): ?string
    {
        if (self::isStep($machine, $service) || ! in_array($service, Placement::taken($machine)['services'], true)) {
            return null;
        }

        return self::t('An app on :machine is named :name, the name the handoff’s one-off steps run as, so ServerOS won’t send them there. Remove that app, or deploy it under another name, then hand the ports over.', ['machine' => $machine->name, 'name' => $service]);
    }

    /**
     * Why the machine can't leave its workspace now, if it can't: an import
     * there has its ports, or is handing them over or back. Only the import
     * hands them back, and it sends nothing to a machine that isn't its
     * workspace's, so Dokploy's Traefik would be left stopped.
     */
    public static function keepsMachine(Machine $machine): ?string
    {
        $import = Import::query()->where('machine_id', $machine->id)->where('workspace_id', $machine->workspace_id)
            ->where(fn ($q) => $q->whereNotNull('handed_at')->orWhereIn('handoff_state', self::BUSY))->first();

        return $import === null ? null : self::t(':machine’s ports 80 and 443 are handed over, or being handed over, for the import from :import. Hand them back on the import first.', ['machine' => $machine->name, 'import' => $import->label]);
    }

    /**
     * Why a deploy would take a moved app off ServerOS's proxy while the
     * proxy has the ports, or null. Once Traefik is stopped, an app the
     * handoff gave its domains to is reached only through them, and a
     * Compose app only through the port it publishes on the machine's
     * loopback, which the handoff added. A deploy without them (going back
     * to a version from before the handoff, say) would leave those domains
     * answering nothing, with the import still saying they're handed over.
     * A deploy that keeps them goes ahead, with more domains or without.
     * Every job is asked as it's sent to the machine.
     *
     * @param  array<string, mixed>  $job
     */
    public static function refusal(Machine $machine, string $kind, array $job): ?string
    {
        if ($kind !== 'deploy' || ! is_string($job['service'] ?? null) || $job['service'] === '') {
            return null;
        }
        $items = ImportItem::query()->where('service', $job['service'])->where('handoff_state', 'routed')->whereNotNull('handoff_job_id')
            ->whereHas('import', fn ($q) => $q->where('machine_id', $machine->id)->whereNotNull('handed_at'))->get();
        foreach ($items as $item) {
            $given = DaemonJob::query()->whereKey($item->handoff_job_id)->where('machine_id', $machine->id)->first()?->command['job'] ?? null;
            if (! is_array($given)) {
                continue;
            }
            $now = array_map('strtolower', array_values(array_filter((array) ($job['domains'] ?? []), 'is_string')));
            $dropped = array_values(array_filter((array) ($given['domains'] ?? []), fn ($domain) => is_string($domain) && ! in_array(strtolower($domain), $now, true)));
            if ($dropped !== []) {
                return self::t(':app has its domains on ServerOS’s proxy, which has ports 80 and 443 while Dokploy’s Traefik is stopped, and this would take :domains off it. Hand the ports back on the import first.', ['app' => $job['service'], 'domains' => implode(', ', $dropped)]);
            }
            $loopback = self::loopback($given);
            if ($loopback !== [] && (($job['port'] ?? null) !== $given['port'] || array_diff_assoc($loopback, self::loopback($job)) !== [])) {
                return self::t('ServerOS’s proxy reaches :app on :address since the ports were handed over, and this would take that away. Hand the ports back on the import first.', ['app' => $job['service'], 'address' => '127.0.0.1:'.$given['port']]);
            }
        }

        return null;
    }

    /**
     * The Compose services of a deploy that publish its port on the
     * machine's loopback, each with how: where the proxy reaches the app.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, string>
     */
    private static function loopback(array $job): array
    {
        $file = $job['files'][$job['compose_file'] ?? 'compose.yaml'] ?? null;
        if (! is_int($job['port'] ?? null) || ! is_string($file)) {
            return [];
        }
        try {
            $compose = Yaml::parse($file);
        } catch (ParseException) {
            return [];
        }
        $found = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            foreach (is_array($service['ports'] ?? null) ? $service['ports'] : [] as $port) {
                if (is_string($port) && str_starts_with($port, "127.0.0.1:{$job['port']}:")) {
                    $found[(string) $name] = $port;
                }
            }
        }

        return $found;
    }

    /**
     * What handing over would do: each moved app with its domains, anything
     * that has to be sorted out first, and what to know before (warnings).
     * Only what the panel knows: it's asked on every look at the page.
     *
     * @return array{targets: list<Target>, problems: list<string>, warnings: list<string>}
     */
    public function plan(Import $import, Machine $machine): array
    {
        $problems = [];
        $proxy = $machine->proxy ?? 'caddy';
        if (! isset(self::UNITS[$proxy])) {
            $problems[] = self::t(':machine is set to use no reverse proxy. Choose one for it first, and that one takes the ports.', ['machine' => $machine->name]);
        }
        $items = $import->items()->get()->keyBy('key');
        $targets = [];
        // Host ports given to Compose apps in this plan, so two don't get the same one.
        $reserved = [];
        foreach (self::services($import->snapshot ?? []) as $key => $service) {
            // Only the domains Dokploy routes, as a switch takes them: a disabled one isn't served now, and stays so.
            $service['domains'] = DokploySwitch::enabled($service['domains']);
            if ($service['domains'] === [] || ! in_array($service['kind'], ['application', 'compose'], true)) {
                continue;
            }
            $item = $items[$key] ?? null;
            if ($item === null || $item->state !== ImportItem::DONE || $item->service === null) {
                $problems[] = self::t(':name hasn’t moved, and its domains would go offline with Dokploy’s Traefik. Move it first.', ['name' => $service['name']]);

                continue;
            }
            $target = $this->target($import, $machine, $item, $service, $problems, $reserved);
            if ($target !== null) {
                $targets[] = $target;
            }
        }
        if ($targets === [] && $problems === []) {
            $problems[] = self::t('No moved app has a domain, so there’s nothing for ServerOS’s proxy to serve.');
        }
        if (($taken = self::nameTaken($machine, self::HELPER_PREFIX.$import->id)) !== null) {
            $problems[] = $taken;
        }
        // ServerOS's proxy gets a new certificate for every HTTPS domain at once, once Traefik stops.
        [$registered, $certificates] = self::mostCertificates($targets);
        $limit = max(1, (int) config('imports.dokploy.handoff_certificates', 20));
        if ($certificates > $limit) {
            $problems[] = self::t(':count HTTPS domains here are under :domain, more than ServerOS hands over at once (:limit). Its proxy gets a new Let’s Encrypt certificate for each, and Let’s Encrypt gives at most 50 a week for one registered domain: past that, certificates fail partway and the ports go back to Dokploy. Take some off in Dokploy and read the import again.', ['count' => (string) $certificates, 'domain' => $registered, 'limit' => (string) $limit]);
        }
        $warnings = [
            // Read at its domain, it goes offline; read at the machine's port 3000, or from an export, that's where it's reached.
            ($dashboard = self::dashboardDomain($import)) !== null
                ? self::dashboardWarning($machine, $dashboard)
                : self::t('While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://:address:3000.', ['address' => self::address($machine)]),
            ...($certificates > 0 ? [self::t('ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (:count under :domain). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.', ['count' => (string) $certificates, 'domain' => $registered])] : []),
            self::t('If a step stalls, the panel hands the ports back by itself. That needs the panel running: while it’s down, nothing does, and Dokploy’s Traefik stays stopped until it’s back.'),
        ];

        return ['targets' => $targets, 'problems' => $problems, 'warnings' => $warnings];
    }

    /**
     * @param  Service  $service
     * @param  list<string>  $problems
     * @param  list<int>  $reserved
     * @return Target|null
     */
    private function target(Import $import, Machine $machine, ImportItem $item, array $service, array &$problems, array &$reserved): ?array
    {
        $name = $service['name'];
        $deploy = Placement::latestDeploy($machine, (string) $item->service);
        $spec = is_array($deploy?->command['job'] ?? null) ? $deploy->command['job'] : null;
        if ($spec === null) {
            $problems[] = self::t(':name has no deploy on :machine to give its domains to. Move it again.', ['name' => $name, 'machine' => $machine->name]);

            return null;
        }
        // On the network it had before the switch joined it to Dokploy's: ServerOS's proxy doesn't reach it through
        // Dokploy's network, so once the ports are handed over nothing it runs needs Dokploy. A hand back joins it again.
        if (is_array($item->route_from) && ($left = DokploySwitch::unjoined($item->route_from, $spec)) !== null) {
            $spec = $left;
        }
        // Dokploy's redirects are middlewares on its routers, which ServerOS's proxy doesn't carry over.
        if ($service['redirects'] > 0) {
            $problems[] = self::t(':name has redirects in Dokploy, which ServerOS’s proxy wouldn’t carry over. Remove them in Dokploy and read the import again.', ['name' => $name]);

            return null;
        }
        $hosts = [];
        $ports = [];
        $https = false;
        $web = null;
        foreach ($service['domains'] as $domain) {
            $host = DokploySwitch::host($domain);
            if ($host === null) {
                $problems[] = self::t(':domain on :name isn’t a plain domain ServerOS’s proxy can serve.', ['domain' => $domain['host'], 'name' => $name]);

                continue;
            }
            if ($domain['path'] !== '/') {
                $problems[] = self::t(':domain:path on :name: ServerOS’s proxy serves whole domains, not paths. Give it a domain of its own in Dokploy and read it again.', ['domain' => $host, 'path' => $domain['path'], 'name' => $name]);

                continue;
            }
            $hosts[] = $host;
            $https = $https || $domain['https'];
            $ports[] = $domain['port'] ?? ($spec['port'] ?? null);
            $web ??= $domain['service'];
            if ($service['kind'] === 'compose' && $domain['service'] !== $web) {
                $problems[] = self::t(':name has domains on more than one of its services. ServerOS’s proxy sends an app’s domains to one of them.', ['name' => $name]);

                return null;
            }
        }
        $ports = array_values(array_unique($ports, SORT_REGULAR));
        if ($hosts === []) {
            return null;
        }
        if (count($ports) !== 1 || ! is_int($ports[0])) {
            $problems[] = self::t(':name’s domains go to more than one port. ServerOS’s proxy sends an app’s domains to one.', ['name' => $name]);

            return null;
        }
        $auth = null;
        if ($service['security'] > 0) {
            // Read before logins were kept: none.
            $logins = $service['auth'] ?? [];
            if ($logins === []) {
                $problems[] = $import->source === 'api'
                    ? self::t(':name is behind basic auth in Dokploy, and its login wasn’t read yet. Read the import again first.', ['name' => $name])
                    : self::t(':name is behind basic auth in Dokploy, and its login wasn’t read yet. Import the project’s file again first.', ['name' => $name]);

                return null;
            }
            if (count($logins) > 1) {
                $problems[] = self::t(':name has :count basic auth logins in Dokploy, and ServerOS’s proxy takes one. Keep one in Dokploy and read it again.', ['name' => $name, 'count' => (string) count($logins)]);

                return null;
            }
            $auth = $logins[0];
            // Checked here, before anything stops: once Traefik is down, a login the daemon refuses sends everything back.
            if (preg_match(self::LOGIN_USER, $auth['user']) !== 1) {
                $problems[] = self::t(':name’s basic auth username in Dokploy has characters ServerOS’s proxy doesn’t take: letters, digits and . _ - @, up to 64. Change it in Dokploy and read it again.', ['name' => $name]);

                return null;
            }
            // bcrypt reads no more than 72 bytes, and PHP refuses a longer password outright.
            if (strlen($auth['password']) > 72 || str_contains($auth['password'], "\0")) {
                $problems[] = self::t(':name’s basic auth password in Dokploy is longer than ServerOS’s proxy takes (72 bytes). Use a shorter one in Dokploy and read it again.', ['name' => $name]);

                return null;
            }
        }

        $hosts = array_values(array_unique($hosts));
        $job = [...$spec, 'domains' => $hosts, 'https' => $https];
        if ($service['kind'] === 'compose') {
            $job = $this->published($machine, $job, (string) $web, $ports[0], $name, $problems, $reserved);
            if ($job === null) {
                return null;
            }
        } elseif (($spec['port'] ?? null) !== $ports[0]) {
            $job['port'] = $ports[0];
        }
        // How long its last deploy took, for how long the sites are down.
        $took = $deploy?->state === 'succeeded' && $deploy->finished_at !== null && $deploy->created_at !== null
            ? (int) $deploy->created_at->diffInSeconds($deploy->finished_at, true) : null;

        return ['item' => $item, 'name' => $name, 'appName' => $service['appName'], 'domains' => $hosts, 'https' => $https, 'auth' => $auth, 'deploy' => $job, 'took' => $took];
    }

    /**
     * A Compose app's proxy reaches its web service on a port it publishes on
     * the machine (only to the machine itself), so that's added.
     *
     * @param  array<string, mixed>  $job
     * @param  list<string>  $problems
     * @param  list<int>  $reserved
     * @return array<string, mixed>|null
     */
    private function published(Machine $machine, array $job, string $web, int $port, string $name, array &$problems, array &$reserved): ?array
    {
        try {
            $compose = Yaml::parse((string) ($job['files']['compose.yaml'] ?? ''));
        } catch (ParseException) {
            $compose = null;
        }
        if (! is_array($compose) || ! is_array($compose['services'][$web] ?? null)) {
            $problems[] = self::t(':name’s Compose file has no :service service to send its domains to.', ['name' => $name, 'service' => $web]);

            return null;
        }
        // A port it has already stays its own; a new one isn't one another app in this plan has.
        $host = is_int($job['port'] ?? null) && $job['port'] > 0 && ! in_array($job['port'], $reserved, true) ? $job['port'] : Placement::freePort($machine, 20000);
        while (in_array($host, $reserved, true)) {
            $host = Placement::freePort($machine, $host + 1);
        }
        $reserved[] = $host;
        $mapping = "127.0.0.1:{$host}:{$port}";
        $ports = (array) ($compose['services'][$web]['ports'] ?? []);
        if (! in_array($mapping, $ports, true)) {
            $compose['services'][$web]['ports'] = [...$ports, $mapping];
        }
        $file = Yaml::dump($compose, 8, 2, Yaml::DUMP_NULL_AS_TILDE);

        return [...$job, 'port' => $host, 'files' => ['compose.yaml' => $file], 'commit' => sha1("dokploy-compose\n".$file)];
    }

    /**
     * Where each HTTPS domain points, asked before anything stops: ServerOS's
     * proxy gets its certificates over ports 80 and 443 (HTTP-01 or
     * TLS-ALPN), so each has to reach this machine, and not a proxy in front
     * of it.
     *
     * @param  list<Target>  $targets
     * @return list<string>
     */
    public function dnsProblems(Machine $machine, array $targets): array
    {
        $resolver = app(DomainResolver::class);
        $ours = CloudServers::addresses($machine);
        $where = $machine->ip_address ?: $machine->name;
        $problems = [];
        foreach ($targets as $target) {
            if (! $target['https']) {
                continue;
            }
            foreach ($target['domains'] as $domain) {
                $found = $resolver->addresses($domain);
                $proxied = array_filter($found, fn (string $address) => IpUtils::checkIp($address, TrustCloudflare::RANGES));
                $elsewhere = array_values(array_diff($found, $ours));
                $problems[] = match (true) {
                    $found === [] => self::t(':domain has no DNS record, so ServerOS’s proxy can’t get its certificate. Point it at :address first.', ['domain' => $domain, 'address' => $where]),
                    $proxied !== [] => self::t(':domain goes through Cloudflare’s proxy, so ServerOS’s proxy can’t get its certificate over ports 80 and 443. Set it to DNS only in Cloudflare, pointing at :address, first.', ['domain' => $domain, 'address' => $where]),
                    $elsewhere !== [] => self::t(':domain points at :found, not at :machine (:address), so ServerOS’s proxy can’t get its certificate. Point it at :address first.', ['domain' => $domain, 'found' => implode(', ', $elsewhere), 'machine' => $machine->name, 'address' => $where]),
                    default => '',
                };
            }
        }

        return array_values(array_filter($problems));
    }

    /**
     * The registered domain with the most HTTPS domains in the plan, and how
     * many: ServerOS's proxy gets a certificate for each, and Let's Encrypt
     * counts new certificates by registered domain.
     *
     * @param  list<Target>  $targets
     * @return array{0: string, 1: int}
     */
    private static function mostCertificates(array $targets): array
    {
        $by = [];
        foreach ($targets as $target) {
            if ($target['https']) {
                foreach ($target['domains'] as $domain) {
                    $by[self::registered($domain)][$domain] = true;
                }
            }
        }
        $counts = array_map('count', $by);
        arsort($counts);

        return $counts === [] ? ['', 0] : [(string) array_key_first($counts), (int) reset($counts)];
    }

    /**
     * The registered domain a domain is under, as Let's Encrypt counts it:
     * shop.example.com is under example.com, shop.example.co.uk under
     * example.co.uk. No public suffix list ships with the panel, so the
     * common suffixes of more than one label are listed here, and any other
     * domain is taken to be its last two labels. One under a suffix that
     * isn't listed counts with others under that suffix, so the limit is
     * met sooner, never later.
     */
    public static function registered(string $domain): string
    {
        $labels = explode('.', strtolower(rtrim($domain, '.')));
        $take = count($labels) > 2 && in_array(implode('.', array_slice($labels, -2)), self::SUFFIXES, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$take));
    }

    /**
     * About how long the sites are down, in minutes: from Traefik stopping
     * until the last app has its domains on the proxy and they answer. Each
     * app's last deploy says how long one takes; one behind basic auth is
     * deployed twice. They go one at a time, and with the proxy not
     * installed yet, the first installs it.
     *
     * @param  list<Target>  $targets
     */
    public function minutes(Machine $machine, array $targets): int
    {
        if ($targets === []) {
            return 0;
        }
        $deploys = (int) collect($targets)->sum(fn (array $t) => max(20, min(self::TIMEOUT, $t['took'] ?? 90)) * ($t['auth'] === null ? 1 : 2))
            + (self::proxyInstalled($machine) ? 0 : 60);

        // The stop before, and asking every domain after.
        return (int) ceil(($deploys + 30 + 30) / 60);
    }

    /**
     * Starts handing the ports over: Traefik is asked what it serves first.
     *
     * @return list<string> the domains ServerOS's proxy will serve
     */
    public function start(Import $import, User $user): array
    {
        if (! self::enabled()) {
            throw new RuntimeException(self::t('Handing the ports over is turned off on this panel.'));
        }
        // It works from what was read: not while that's being read again.
        if ($import->status !== Import::READY) {
            throw new RuntimeException(__('Wait until it’s read, then hand the ports over.'));
        }
        $machine = $this->machine($import);
        $stale = $this->stale($import);
        if (in_array($import->handoff_state, self::BUSY, true) && ! $stale) {
            throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
        }
        if ($import->handoff_state === 'handed') {
            throw new RuntimeException(__('ServerOS’s proxy has the ports already.'));
        }
        // Apps behind basic auth don't switch (they'd be served without it), so an import of only those goes straight to the handoff.
        $switchable = app(DokploySwitch::class)->targets($import, $machine) !== [];
        if ($switchable && $import->switch_state !== 'switched') {
            throw new RuntimeException(__('Switch the domains first, so each one has answered from ServerOS before Dokploy’s Traefik stops.'));
        }
        if (in_array($import->switch_state, DokploySwitch::BUSY, true)) {
            throw new RuntimeException(__('It’s switching the domains. Wait for it to finish.'));
        }
        // Once the ports move, ServerOS's databases take the writes: a copy still running would overwrite them.
        if (DokployData::copying($import)) {
            throw new RuntimeException(__('A database’s data is still copying. Wait for it to finish, then hand the ports over.'));
        }
        $traefik = DokploySwitch::traefik($machine);
        if ($traefik === null) {
            throw new RuntimeException(__('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to hand over.', ['machine' => $machine->name]));
        }
        $plan = $this->plan($import, $machine);
        foreach ($plan['targets'] as $target) {
            // A deploy of its own, finishing after the handoff's, would put the app back without its domains.
            // Held ones too (a push waiting its turn): their spec was taken before the handoff's.
            $held = DaemonJob::query()->where('machine_id', $machine->id)->where('service', (string) $target['item']->service)
                ->where('kind', 'deploy')->where('held', true)->whereIn('state', ['queued', 'running'])->exists();
            if ($held || AppDeploys::busy($machine, (string) $target['item']->service) !== null) {
                $plan['problems'][] = self::t(':name is deploying. Wait for it to finish, then hand the ports over.', ['name' => $target['name']]);
            }
        }
        // Their domains leave Dokploy with Traefik, so each moved database they may use needs its data from right before, as
        // a switch does. Apps held back from the switch for a copy, and apps behind basic auth (which don't switch), too.
        if (($copy = $this->copyFirst($import, $plan['targets'])) !== null) {
            $plan['problems'][] = $copy;
        }
        // Traefik has no route for other apps' domains on ServerOS's proxy, so a handoff that fails couldn't go back by itself.
        if (($others = $this->othersFirst($import, $machine)) !== null) {
            $plan['problems'][] = $others;
        }
        // What it restarts as now, so a hand back puts that back: the machine reports it with its services.
        $restart = (string) ($traefik['details']['restart_policy'] ?? '');
        if (preg_match(self::RESTART, $restart) !== 1) {
            $plan['problems'][] = self::t(':machine hasn’t said yet how Dokploy’s Traefik restarts, which a hand back puts back. Wait a minute for it to report its services, then try again.', ['machine' => $machine->name]);
        }
        if ($plan['problems'] === []) {
            $plan['problems'] = $this->dnsProblems($machine, $plan['targets']);
        }
        if ($plan['problems'] !== []) {
            throw new RuntimeException(implode("\n", $plan['problems']));
        }
        // Only while the domains stay as they were checked: a switch back starting at the same moment wins or loses as a whole.
        // And only from what the plan was made from: not while it's read again, nor after a read that finished meanwhile.
        $readAt = $import->read_at;
        $switched = fn ($q) => ($switchable ? $q->where('switch_state', 'switched') : $q->where(fn ($q) => $q->whereNull('switch_state')->orWhereNotIn('switch_state', DokploySwitch::BUSY)))
            ->where('status', Import::READY)
            ->where(fn ($q) => $readAt === null ? $q->whereNull('read_at') : $q->where('read_at', $readAt));
        if (! $this->claim($import, ['failed', 'restored'], 'checking', $stale, none: true, also: $switched, set: ['handoff_facts' => self::encodeFacts(['restart' => $restart, 'dashboard' => [], 'adopt' => self::facts($import)['adopt']])])) {
            throw new RuntimeException(__('It’s handing the ports over already, or the domains are switching. Wait for it to finish.'));
        }
        $import->items()->update(['handoff_state' => null, 'handoff_job_id' => null, 'handoff_note' => null]);
        try {
            $this->ask($import, $user, $machine);
        } catch (RuntimeException $e) {
            $this->record($import, null, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            throw $e;
        }

        return array_merge(...array_map(fn (array $t) => $t['domains'], $plan['targets']));
    }

    /**
     * Why it doesn't hand over while a moved database these apps may use
     * needs its data copied first (DokploySwitch's rule), or null.
     *
     * @param  list<Target>  $targets
     */
    private function copyFirst(Import $import, array $targets): ?string
    {
        $switch = app(DokploySwitch::class);
        $names = $switch->uncopiedFor($import, array_map(fn (array $t) => $t['item'], $targets));

        return $names === [] ? null : $switch->copyFirst($import, $names, handoff: true);
    }

    /**
     * Hands the ports back to Dokploy's Traefik.
     *
     * @return 'cancelled'|'restoring'|'rejoining' whether it only stopped a check that hadn't changed anything, is giving the
     *                                             ports back, or is putting apps a hand back left off Dokploy's network back on it
     */
    public function back(Import $import, User $user): string
    {
        // Handed back, with apps that didn't get back on Dokploy's network: only they go again.
        if ($this->unjoined($import)) {
            $this->machine($import);
            // Said again by each that doesn't make it this time.
            Import::query()->whereKey($import->id)->update(['handoff_note' => __('Dokploy’s Traefik has ports 80 and 443 again.'), 'updated_at' => now()]);
            $import->refresh();
            if ($this->rejoin($import, $user, 'unjoined') === 0 && $import->items()->where('handoff_state', 'unjoined')->exists()) {
                throw new RuntimeException((string) $import->refresh()->handoff_note);
            }

            return 'rejoining';
        }
        // A step on its way (asking Traefik, the stop, the apps, the check) is taken over as a stuck one is: whatever it
        // would send next finds the handoff no longer its own. The restore goes after a step still running on the machine,
        // since every step is the same service. One handing back already is left to finish, unless it's stuck.
        $takeover = $this->stale($import) || in_array($import->handoff_state, ['checking', ...self::STOPPED], true);
        if ($import->handoff_state === 'restoring' && ! $takeover) {
            throw new RuntimeException(__('It’s handing the ports back already. Wait for it to finish.'));
        }
        $from = ['handed', 'failed', 'awaiting'];
        if ((! in_array($import->handoff_state, $from, true) && ! $takeover) || ($import->handoff_state === 'failed' && $import->handed_at === null && ! $takeover)) {
            throw new RuntimeException(__('ServerOS’s proxy doesn’t have the ports, so there’s nothing to hand back.'));
        }
        // Still asking Traefik, before anything changed: there's nothing to give back, so nothing runs on the machine.
        if ($takeover && $import->handoff_state === 'checking' && $import->handed_at === null) {
            if (! $this->claim($import, [], 'restored', true, set: ['handoff_note' => self::t('Stopped before anything changed: Dokploy’s Traefik kept the ports.')])) {
                throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
            }

            return 'cancelled';
        }
        // Everything after this runs on the machine: refused before the claim, so it stays as it was to try again.
        $machine = $this->machine($import);
        // The ports go to one of them: Traefik doesn't know another app's domains, which would go offline with the proxy.
        if (($others = $this->otherDomains($import, $machine)) !== []) {
            throw new RuntimeException(__('Apps on :machine have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: :domains. Handing back would take them offline, since only one of the two can have ports 80 and 443. Take those domains off their apps first, then hand back.', ['machine' => $machine->name, 'domains' => implode(', ', $others)]));
        }
        // A person trying again: the watchdog's tries start over too, should this one not finish.
        $facts = self::facts($import);
        if (! $this->claim($import, $from, 'restoring', $takeover, set: ['handoff_facts' => self::encodeFacts(['restart' => $facts['restart'], 'dashboard' => $facts['dashboard'], 'adopt' => $facts['adopt']])])) {
            throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
        }
        // Kept as failed, to try again; said here too, since nothing was sent.
        $error = $this->restore($import, $user, null);
        if ($error !== null) {
            throw new RuntimeException($error);
        }

        return 'restoring';
    }

    /**
     * Domains on ServerOS's proxy that Dokploy's Traefik has no route for:
     * other apps' on the machine, any of the import's own apps has besides
     * the ones the handoff gives it (one added since the handoff, say), and
     * those of other machines' apps it's an edge proxy for.
     *
     * @return list<string>
     */
    private function otherDomains(Import $import, Machine $machine): array
    {
        $services = self::services($import->snapshot ?? []);
        // The handoff gives each of the import's apps its domains in Dokploy, which Traefik routes: any other is the proxy's alone.
        $given = [];
        foreach ($import->items()->whereNotNull('service')->get() as $item) {
            $given[(string) $item->service] = self::given($item, $services[$item->key]['domains'] ?? []);
        }
        $domains = [];
        foreach (array_unique([...Placement::taken($machine)['services'], ...array_keys($given)]) as $app) {
            if (self::isStep($machine, $app)) {
                continue;
            }
            foreach ((array) (Placement::latestDeploy($machine, $app)?->command['job']['domains'] ?? []) as $domain) {
                $domain = is_string($domain) ? strtolower($domain) : null;
                if ($domain !== null && ! str_ends_with($domain, '.'.self::PLACEHOLDER) && ! in_array($domain, $given[$app] ?? [], true)) {
                    $domains[] = $domain;
                }
            }
        }
        // Other machines' apps this one is an edge proxy for: load balancing gives the proxy their domains in a list of
        // upstreams, not a deploy, and the latest list for each app is what the proxy serves (an empty one took it off).
        $sent = fn () => DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'upstreams')->whereNotIn('state', ['refused', 'cancelled']);
        foreach ($sent()->whereNotNull('service')->distinct()->pluck('service') as $app) {
            $route = $sent()->where('service', $app)->latest()->first();
            if (($route?->command['job']['edge'] ?? false) !== true) {
                continue;
            }
            foreach ((array) ($route->command['job']['domains'] ?? []) as $domain) {
                if (is_string($domain)) {
                    $domains[] = strtolower($domain);
                }
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * Why it doesn't hand over while other apps on the machine have domains
     * on ServerOS's proxy, or null: Traefik has no route for them, so a
     * handoff that had to go back couldn't, by itself, without taking them
     * offline.
     */
    private function othersFirst(Import $import, Machine $machine): ?string
    {
        $others = $this->otherDomains($import, $machine);

        return $others === [] ? null : self::t('Apps on :machine have domains on ServerOS’s proxy that Dokploy’s Traefik has no route for: :domains. If the handoff failed, it couldn’t give the ports back by itself. Take those domains off their apps, or give them to Dokploy, then hand the ports over.', ['machine' => $machine->name, 'domains' => implode(', ', $others)]);
    }

    /**
     * Why the ports stay with ServerOS's proxy rather than go back to Traefik.
     *
     * @param  list<string>  $others  other apps' domains on the proxy
     */
    private static function keptNote(Machine $machine, array $others): string
    {
        return self::t('Apps on :machine have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: :domains. It wasn’t given the ports back, to keep them online. Take those domains off their apps, or give them to Dokploy, then hand back.', ['machine' => $machine->name, 'domains' => implode(', ', $others)]);
    }

    /**
     * Ends a hand back, before anything is sent, with ServerOS's proxy keeping
     * the ports: failed, and still counted as handed over, so Hand back stays
     * open. The watchdog doesn't try again by itself: a person hands back
     * once those domains are dealt with.
     *
     * @param  Builder<Import>  $row  the import, while it's still as it was when this was decided
     * @return bool whether it was this call that ended it
     */
    private function keepPorts(Builder $row, Import $import, Machine $machine, string $note): bool
    {
        $kept = $row->update(['handoff_state' => 'failed', 'handoff_note' => $note,
            'handoff_facts' => self::encodeFacts([...self::facts($import), 'settled' => true]), 'updated_at' => now()]) === 1;
        $import->refresh();
        if ($kept) {
            Activity::system($import->workspace_id, 'import.handoff_failed', $import->label, $machine);
        }

        return $kept;
    }

    /** One of the handoff's jobs finished. */
    public function jobFinished(DaemonJob $job): void
    {
        // A step that failed leaves its container too, but no fresh look at the machine follows a failed deploy as one follows
        // a deploy that worked: one is asked for, so its container shows up to be removed.
        if ($job->kind === 'deploy' && $job->state !== 'succeeded' && ! $job->isActive() && $job->trigger === self::STEP_TRIGGER) {
            Machine::query()->whereKey($job->machine_id)->whereNull('rescan_wanted_at')->update(['rescan_wanted_at' => now()]);
        }
        if (in_array($job->kind, ['deploy', 'site_options'], true)) {
            $item = ImportItem::query()->where('handoff_job_id', $job->id)->whereIn('handoff_state', ['guarding', 'locking', 'routing', 'rejoining'])->with('import')->first();
            if ($item !== null) {
                $item->handoff_state === 'rejoining' ? $this->rejoined($item, $job) : $this->itemFinished($item, $job);

                return;
            }
        }
        if (! in_array($job->kind, ['service_exec', 'deploy', 'adopt'], true)) {
            return;
        }
        // The handoff's own take-over of Traefik, to ask it: one that took is let go of once the handoff no longer needs it.
        if ($job->kind === 'adopt' && ! $job->isActive() && ($noted = $this->noted($job)) !== null) {
            $this->tookOver($noted, $job);
            // Stopped, or taken over by another try, while it ran: nothing asks Traefik with it, so it's let go of now.
            if ($noted->handoff_job_id !== $job->id) {
                $this->letGo($noted);

                return;
            }
        }
        $import = Import::query()->where('handoff_job_id', $job->id)->first();
        if ($import === null) {
            return;
        }
        $user = self::runner($import, $job->user);
        $ok = $job->state === 'succeeded' && ($job->kind !== 'service_exec' || (int) ($job->result['exit_code'] ?? -1) === 0);
        $why = self::why($job);

        // Turned off since it began, before anything changed: Traefik isn't stopped.
        if ($import->handoff_state === 'checking' && in_array($job->kind, ['adopt', 'service_exec'], true) && ! self::enabled()) {
            $this->record($import, $job, 'checking', ['handoff_state' => 'failed', 'handoff_note' => self::t('Nothing changed: handing the ports over was turned off on this panel.')]);

            return;
        }

        if ($import->handoff_state === 'checking' && $job->kind === 'adopt') {
            // Traefik is ServerOS's to run commands in now (changing nothing about it): ask it.
            if (! $ok || $user === null) {
                $this->record($import, $job, 'checking', ['handoff_state' => 'failed', 'handoff_note' => self::t('ServerOS couldn’t take over Dokploy’s Traefik to ask it: :why', ['why' => $why])]);
            } elseif ($this->record($import, $job, 'checking', ['handoff_job_id' => null])) {
                try {
                    $this->exec($import, $user, $this->machine($import), 'checking', self::routersCommand(), 60);
                } catch (RuntimeException $e) {
                    $this->record($import, null, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);
                }
            }

            return;
        }

        if ($import->handoff_state === 'checking' && $job->kind === 'service_exec') {
            $answer = implode("\n", ServiceView::output($job));
            $others = $ok ? $this->unknownDomains($import, $answer) : null;
            $served = $ok ? $this->traefikProblems($import, $answer) : null;
            // Again right before Traefik stops, as a switch checks again right before its routes go in: a copy counts for so long.
            $copy = $ok && ($machine = $import->machine) !== null ? $this->copyFirst($import, $this->plan($import, $machine)['targets']) : null;
            // And whether another app got a domain on ServerOS's proxy since it began, or the steps' name.
            $taken = $ok && ($machine = $import->machine) !== null ? ($this->othersFirst($import, $machine) ?? self::nameTaken($machine, self::HELPER_PREFIX.$import->id)) : null;
            if ($others === null || $served === null || $others !== [] || $served['problems'] !== [] || $copy !== null || $taken !== null || $user === null) {
                $note = match (true) {
                    $others === null || $served === null => __('Couldn’t ask Dokploy’s Traefik which domains it serves: :why', ['why' => $why]),
                    $others !== [] => __('Dokploy’s Traefik also serves :domains, which no moved app has, so nothing changed. Move them first.', ['domains' => implode(', ', $others)]),
                    $served['problems'] !== [] => __("Nothing changed: ServerOS’s proxy wouldn’t serve these as Dokploy’s Traefik does.\n:problems", ['problems' => implode("\n", $served['problems'])]),
                    $copy !== null => $copy,
                    $taken !== null => $taken,
                    default => __('Nobody to run it as.'),
                };
                $this->record($import, $job, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $note]);

                return;
            }
            // Recorded before the stop is sent: from the moment it may run, Traefik may be stopped, however the panel fares.
            $attempt = self::attempt();
            $facts = ['restart' => self::facts($import)['restart'], 'dashboard' => $served['dashboard'], 'adopt' => self::facts($import)['adopt']];
            if ($this->record($import, $job, 'checking', ['handoff_state' => 'freeing', 'handoff_job_id' => null, 'handed_at' => now(), 'handoff_attempt' => $attempt, 'handoff_facts' => self::encodeFacts($facts)])) {
                $this->free($import, $user, self::fingerprint($answer), $attempt);
            }

            return;
        }

        if ($import->handoff_state === 'freeing' && $job->kind === 'deploy') {
            if (! $ok || $user === null) {
                // It may have stopped Traefik before it failed: start it again.
                if ($this->record($import, $job, 'freeing', ['handoff_state' => 'restoring', 'handoff_job_id' => null, 'handed_at' => $import->handed_at ?? now()])) {
                    $note = self::t('Couldn’t stop Dokploy’s Traefik: :why', ['why' => $why]);
                    $this->restore($import, $user, $note, $note);
                }

                return;
            }
            // From here Traefik is stopped, so the ports count as handed over until it has them back, however this ends.
            if ($this->record($import, $job, 'freeing', ['handoff_state' => 'routing', 'handoff_job_id' => null, 'handed_at' => now()])) {
                $this->route($import, $user);
            }

            return;
        }

        if ($import->handoff_state === 'verifying' && $job->kind === 'deploy') {
            if ($ok) {
                $machine = $import->machine;
                $note = implode("\n", [
                    __('ServerOS’s proxy has ports 80 and 443, and every domain answered from the machine, over HTTPS with a valid certificate where it had one.'),
                    ...match (true) {
                        $machine === null => [],
                        self::facts($import)['dashboard'] === [] => [self::t('While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://:address:3000.', ['address' => self::address($machine)])],
                        default => array_map(fn (string $domain) => self::dashboardWarning($machine, $domain), self::facts($import)['dashboard']),
                    },
                ]);
                if ($this->record($import, $job, 'verifying', ['handoff_state' => 'handed', 'handoff_job_id' => null, 'handoff_note' => $note])) {
                    Activity::system($import->workspace_id, 'import.handed', $import->label, $import->machine);
                }

                return;
            }
            $unserved = self::unserved($job);
            $why = $unserved === [] ? $why : implode("\n", array_map(fn (string $domain, string $reason) => "{$domain}: {$reason}", array_keys($unserved), $unserved));
            if ($this->record($import, $job, 'verifying', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, self::t("These domains didn’t answer from ServerOS’s proxy, so Dokploy’s Traefik has the ports again:\n:domains", ['domains' => $why]),
                    self::t("These domains didn’t answer from ServerOS’s proxy:\n:domains", ['domains' => $why]));
            }

            return;
        }

        if ($import->handoff_state === 'restoring' && $job->kind === 'deploy') {
            $note = $import->handoff_note;
            // It didn't finish, but said something serves the ports: the watchdog doesn't try again by itself.
            $settled = ! $ok && self::said($job, self::SETTLED);
            $failed = trim(($note === null ? '' : $note."\n").self::t('Couldn’t give the ports back to Dokploy’s Traefik: :why', ['why' => $why]));
            // Once, with its cleanup: a second word of the same job finds it done and changes nothing.
            $recorded = DB::transaction(function () use ($import, $job, $ok, $note, $failed, $settled) {
                $recorded = $this->record($import, $job, 'restoring', $ok
                    ? ['handoff_state' => 'restored', 'handed_at' => null, 'handoff_note' => $note ?? __('Dokploy’s Traefik has ports 80 and 443 again.')]
                    : ['handoff_state' => 'failed', 'handoff_note' => self::failedNote($import, $failed, $settled), 'handoff_facts' => self::encodeFacts([...self::facts($import), 'settled' => $settled])]);
                if ($recorded && $ok) {
                    $import->items()->update(['handoff_state' => null, 'handoff_job_id' => null]);
                }

                return $recorded;
            });
            if ($recorded) {
                Activity::system($import->workspace_id, $ok ? 'import.handed_back' : 'import.handoff_failed', $import->label, $import->machine);
            }
            if ($recorded && ! $ok && ! $settled) {
                $this->gaveUp($import);
            }
            // Traefik has the ports again: the apps it routes to go back on its network, where its routes reach them.
            if ($recorded && $ok) {
                $this->rejoin($import->refresh(), $user, null);
            }
        }
    }

    /**
     * Puts each app the handoff took off Dokploy's network back on it, once
     * Traefik has the ports again: the routes the switch wrote in Traefik
     * reach each app by its name there. Each is deployed from its latest
     * deploy with only that changed, and without the domains the handoff
     * gave it, which Traefik serves again (ServerOS's proxy is stopped):
     * any other domain it has stays its own. Only the apps
     * still marked $from: none after a hand back, "unjoined" when one
     * didn't make it and Hand back tries again.
     *
     * An app the handoff gave its domains to straight away (one behind
     * basic auth in Dokploy, which a switch leaves alone) goes back as it
     * was before too: deployed again without the domains the handoff gave
     * it, so nothing counts it as serving from ServerOS (copying its
     * databases, say) while Traefik serves it.
     *
     * @return int how many it sent
     */
    private function rejoin(Import $import, ?User $user, ?string $from): int
    {
        $machine = $import->machine;
        $items = $import->items()->whereNotNull('service')
            ->where(fn ($q) => $from === null ? $q->whereNull('handoff_state') : $q->where('handoff_state', $from))->orderBy('id')->get();
        if ($machine === null || $user === null || $items->isEmpty()) {
            return 0;
        }
        $targets = $items->contains(fn (ImportItem $item) => $item->route_from !== null)
            ? collect(app(DokploySwitch::class)->targets($import, $machine))->keyBy(fn (array $t) => $t['item']->id) : collect();
        $services = self::services($import->snapshot ?? []);
        $sent = 0;
        $jobs = [];
        foreach ($items as $item) {
            $mine = fn () => ImportItem::query()->whereKey($item->id)->where(fn ($q) => $from === null ? $q->whereNull('handoff_state') : $q->where('handoff_state', $from));
            $given = self::given($item, $services[$item->key]['domains'] ?? []);
            if ($item->route_from !== null) {
                $target = $targets[$item->id] ?? null;
                // On Dokploy's network already (deployed so since), or Switch domains wouldn't route it now: nothing to put back.
                $spec = $target === null || $target['joined'] ? null : self::withoutGiven($target['rejoin'], $given)[0];
            } else {
                $spec = $this->unrouted($machine, $item, $given);
            }
            if ($spec === null) {
                if ($from !== null) {
                    $mine()->update(['handoff_state' => null, 'handoff_job_id' => null, 'handoff_note' => null]);
                }

                continue;
            }
            if ($mine()->update(['handoff_state' => 'rejoining', 'handoff_job_id' => null, 'handoff_note' => null]) !== 1) {
                continue;
            }
            try {
                $this->machine($import);
                $job = $this->queue->deploy($machine, $user, $spec, trigger: self::BACK);
            } catch (RuntimeException $e) {
                $this->unjoinedStill($import, $item, null, $e->getMessage());

                continue;
            }
            ImportItem::query()->whereKey($item->id)->where('handoff_state', 'rejoining')->update(['handoff_job_id' => $job->id]);
            $jobs[] = $job;
            $sent++;
        }
        foreach ($jobs as $job) {
            $this->settle($job);
        }

        return $sent;
    }

    /**
     * An app's latest deploy without the domains a handoff gave it. Null
     * when it has none of them.
     *
     * @param  list<string>  $given  what the handoff gave it (given())
     * @return array<string, mixed>|null
     */
    private function unrouted(Machine $machine, ImportItem $item, array $given): ?array
    {
        $spec = Placement::latestDeploy($machine, (string) $item->service)?->command['job'] ?? null;
        if (! is_array($spec)) {
            return null;
        }
        [$without, $took] = self::withoutGiven($spec, $given);

        return $took ? $without : null;
    }

    /**
     * The domains a handoff gives one of the import's apps, as the proxy
     * has them: its domains Dokploy routes, and the placeholder it waits on
     * behind basic auth. Any other domain the app has is someone's own.
     *
     * @param  list<Domain>  $domains  its domains in Dokploy
     * @return list<string>
     */
    private static function given(ImportItem $item, array $domains): array
    {
        $hosts = array_map(fn (array $domain) => DokploySwitch::host($domain), DokploySwitch::enabled($domains));

        return array_values(array_filter([...$hosts, $item->handoff_host === null ? null : strtolower($item->handoff_host)]));
    }

    /**
     * A deploy spec without the domains the handoff gave its app, keeping
     * every other one, and whether it had any of them.
     *
     * @param  array<string, mixed>  $spec
     * @param  list<string>  $given
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private static function withoutGiven(array $spec, array $given): array
    {
        $had = array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string'));
        $kept = array_values(array_filter($had, fn (string $domain) => ! in_array(strtolower($domain), $given, true)));

        return [[...$spec, 'domains' => $kept, ...($kept === [] ? ['https' => false] : [])], count($kept) !== count($had)];
    }

    /** A deploy putting an app back on Dokploy's network, or taking the handoff's domains off it, finished. */
    private function rejoined(ImportItem $item, DaemonJob $job): void
    {
        $done = ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', 'rejoining');
        if ($job->state === 'succeeded') {
            $done->update(['handoff_state' => null, 'handoff_job_id' => null, 'handoff_note' => null]);

            return;
        }
        if ((clone $done)->exists()) {
            $this->unjoinedStill($item->import, $item, $job->id, self::why($job));
        }
    }

    /**
     * Settles an app a hand back is putting back on Dokploy's network whose
     * deploy's word the panel missed: as its job says when it's over, and as
     * not back when the machine never said (quiet past its time, or lost),
     * so Hand back tries it again. Unlinked or gone, once it's been quiet as
     * long as a stuck handoff.
     */
    private function rejoinStuck(ImportItem $item): bool
    {
        $import = $item->import;
        $job = $item->handoff_job_id === null ? null : DaemonJob::query()->find($item->handoff_job_id);
        if ($job !== null && ! $job->isActive()) {
            $this->rejoined($item, $job);

            return true;
        }
        $waits = $job !== null
            ? ! $job->isStale() && ! $this->lost($import, $job)
            : $item->updated_at !== null && $item->updated_at->gt(now()->subMinutes(5));
        if ($waits) {
            return false;
        }
        $this->unjoinedStill($import, $item, $item->handoff_job_id, self::t(':machine never said how its deploy ended', ['machine' => (string) $import->machine?->name]));

        return true;
    }

    /** Says on the import that an app isn't back on Dokploy's network, so Traefik can't reach it: Hand back tries again. */
    private function unjoinedStill(Import $import, ImportItem $item, ?string $job, string $why): void
    {
        $note = $item->route_from === null
            ? self::t(':app still has the domains the handoff gave it on ServerOS: :why Hand back again to try again.', ['app' => (string) $item->service, 'why' => rtrim($why, '.').'.'])
            : self::t(':app isn’t back on Dokploy’s network, so Dokploy’s Traefik can’t reach it: :why Hand back again to try again.', ['app' => (string) $item->service, 'why' => rtrim($why, '.').'.']);
        // Only while it still waits on that job: one settled meanwhile says nothing more.
        $unjoined = ImportItem::query()->whereKey($item->id)->where('handoff_state', 'rejoining')
            ->where(fn ($q) => $job === null ? $q->whereNull('handoff_job_id') : $q->where('handoff_job_id', $job))
            ->update(['handoff_state' => 'unjoined', 'handoff_job_id' => null, 'handoff_note' => mb_substr($note, 0, 1000)]);
        if ($unjoined !== 1) {
            return;
        }
        $import->refresh();
        Import::query()->whereKey($import->id)->update(['handoff_note' => trim(($import->handoff_note ?? '')."\n".$note), 'updated_at' => now()]);
        $import->refresh();
    }

    /** Whether apps a hand back didn't get back on Dokploy's network are still off it, and none is on its way: Hand back tries again. */
    public function unjoined(Import $import): bool
    {
        return $import->handoff_state === 'restored' && $import->items()->where('handoff_state', 'unjoined')->exists()
            && ! $import->items()->where('handoff_state', 'rejoining')->exists();
    }

    /** Whether Hand back has something to give back: the ports, or apps a hand back didn't get back on Dokploy's network. */
    public function givesBack(Import $import): bool
    {
        return $import->handed_at !== null || $this->unjoined($import);
    }

    /** Whether any import here has something Hand back could give back (givesBack()): its tool is there for it, turned off too. */
    public static function anyToGiveBack(): bool
    {
        return Import::query()->whereNotNull('handed_at')->exists()
            || Import::query()->where('handoff_state', 'restored')->whereHas('items', fn ($q) => $q->where('handoff_state', 'unjoined'))->exists();
    }

    /**
     * The watchdog, every minute: a handoff that stalls once Traefik may be
     * stopped (its jobs over without word, or taking longer than they may)
     * is handed back by itself. A machine that went quiet can't be sent the
     * restore, so it waits for it, and goes out as soon as it's back. A hand
     * back that didn't finish (its job failed, or never reached the machine)
     * is tried again, less often each time. An app a hand back puts back on
     * Dokploy's network whose deploy's word didn't come is settled, so Hand
     * back offers it again. And each step's container that's done is removed.
     *
     * Only while the panel runs: with the panel down, nothing hands back.
     * With handing over turned off, only handoffs that may have stopped
     * Traefik (handed_at set), and their machines.
     *
     * @return int how many handoffs it acted on
     */
    public function watch(): int
    {
        $acted = 0;
        // Turned off, only what may have stopped Traefik: that still gets the ports back.
        $off = ! self::enabled();
        $imports = Import::query()
            ->where(fn ($q) => $q->whereIn('handoff_state', [...self::STOPPED, 'restoring', 'awaiting'])
                ->orWhere(fn ($q) => $q->where('handoff_state', 'failed')->whereNotNull('handed_at')))
            ->when($off, fn ($q) => $q->whereNotNull('handed_at'))
            ->with('machine', 'user', 'workspace.owner')->get();
        foreach ($imports as $import) {
            $acted += $this->watchOne($import) ? 1 : 0;
        }
        // Apps a hand back is putting back on Dokploy's network whose deploy's word didn't come: settled, so Hand back offers
        // again the ones that didn't make it. Turned off too, as a hand back's rejoin still runs then.
        $rejoining = ImportItem::query()->where('handoff_state', 'rejoining')
            ->whereHas('import', fn ($q) => $q->where('handoff_state', 'restored'))->with('import.machine')->get();
        foreach ($rejoining as $item) {
            $acted += $this->rejoinStuck($item) ? 1 : 0;
        }
        // A take-over of Traefik, sent to ask it, whose word never came: settled, so one that took is let go of.
        foreach (Import::query()->whereNotNull('handoff_facts->adopt')->whereNotNull('machine_id')->with('machine')->get() as $import) {
            $adopt = self::facts($import)['adopt'];
            $job = $adopt === null ? null : DaemonJob::query()->find($adopt);
            if ($adopt === null || ($job !== null && $job->isActive() && ! $job->isStale())) {
                continue;
            }
            $this->tookOver($import, $job);
            if ($import->handoff_job_id !== $adopt || $import->handoff_state !== 'checking') {
                $this->letGo($import);
            }
            $acted++;
        }
        // A machine a handoff runs on may have a step's container left: one that ran while the machine was offline, say, or
        // whose removal failed. Each machine's report removes one as it shows up; this tries again. Only while a handoff has
        // the ports, is partway, or has apps going back on Dokploy's network, and for a day after it ends, as its last
        // step's container shows up once that's done: one that ended before drops out.
        $machines = Machine::query()->whereIn('id', Import::query()->whereNotNull('machine_id')
            ->where(fn ($q) => $q->whereNotNull('handed_at')->orWhereIn('handoff_state', self::BUSY)
                ->orWhereHas('items', fn ($q) => $q->where('handoff_state', 'rejoining'))
                ->orWhere(fn ($q) => $q->whereNotNull('handoff_state')->where('updated_at', '>', now()->subSeconds(self::TIDY_FOR))))
            ->when($off, fn ($q) => $q->whereNotNull('handed_at'))->select('machine_id'))->get();
        foreach ($machines as $machine) {
            rescue(fn () => $this->tidy($machine));
        }

        return $acted;
    }

    private function watchOne(Import $import): bool
    {
        $machine = $import->machine;
        $user = self::runner($import);
        // Nothing to send it to, or as: Hand back stays open on the page.
        if ($machine === null || $user === null || $machine->workspace_id !== $import->workspace_id) {
            return false;
        }
        if ($import->handoff_state === 'awaiting') {
            return $machine->isOnline() && $this->resume($import, $user);
        }
        if ($import->handoff_state === 'failed') {
            return $this->retry($import, $machine, $user);
        }
        if (! $machine->isOnline() && ($machine->last_seen_at === null || $machine->last_seen_at->lt(now()->subSeconds(self::OFFLINE)))) {
            return $this->claim($import, [], 'awaiting', true, set: ['handoff_note' => self::t(':machine went offline while the ports were handed over. Dokploy’s Traefik gets them back as soon as it’s back.', ['machine' => $machine->name])]);
        }
        $overdue = in_array($import->handoff_state, self::STOPPED, true) && $import->handed_at !== null && $import->handed_at->lt(now()->subSeconds(self::TIMEOUT));
        if (! $overdue && ! $this->stale($import)) {
            return false;
        }
        $note = self::t('It stalled partway, so Dokploy’s Traefik got the ports back by itself.');
        if (! $this->claim($import, [], 'restoring', true, set: ['handoff_note' => $note])) {
            return false;
        }
        // Said only when it goes back: other apps' domains on ServerOS's proxy keep it there.
        if ($this->otherDomains($import, $machine) === []) {
            Activity::system($import->workspace_id, 'import.handoff_stalled', $import->label, $machine);
        }
        $this->restore($import, $user, $note, self::t('It stalled partway.'));

        return true;
    }

    /**
     * Tries again, by itself, a hand back that didn't finish once Traefik may
     * have stopped: a minute after the first, then less often, up to six
     * times. Only while the handoff is still this import's as it was when it
     * failed, and the machine can take it. Not when the last try said
     * something serves the ports all the same. Nor when another app has a
     * domain on ServerOS's proxy that handing back would take offline: it
     * says so, and stops trying by itself.
     */
    private function retry(Import $import, Machine $machine, User $user): bool
    {
        $facts = self::facts($import);
        $tries = $facts['restores'];
        if ($import->handed_at === null || $facts['settled'] || $tries >= count(self::RETRY_AFTER)
            || $import->updated_at === null || $import->updated_at->gt(now()->subSeconds(self::RETRY_AFTER[$tries]))) {
            return false;
        }
        try {
            $this->machine($import);
        } catch (RuntimeException) {
            // Offline, or unable to take it: tried once it can.
            return false;
        }
        // Handing back would take other apps' domains offline: it stops here, saying so, and a person hands back.
        if (($others = $this->otherDomains($import, $machine)) !== []) {
            return $this->keepPorts(Import::query()->whereKey($import->id)->where('handoff_state', 'failed')->whereNotNull('handed_at'),
                $import, $machine, trim($import->handoff_note."\n".self::keptNote($machine, $others)));
        }
        // The last step's container is being removed: the restore waits a minute rather than run beside it.
        if ($this->removing($machine, self::HELPER_PREFIX.$import->id)) {
            return false;
        }
        $note = self::t('The hand back didn’t finish, so ServerOS is trying again by itself (:try of :tries).', ['try' => (string) ($tries + 1), 'tries' => (string) count(self::RETRY_AFTER)]);
        if (! $this->claim($import, [], 'restoring', true, also: fn ($q) => $q->whereNotNull('handed_at'),
            set: ['handoff_note' => $note, 'handoff_facts' => self::encodeFacts([...$facts, 'restores' => $tries + 1, 'settled' => false])])) {
            return false;
        }
        Activity::system($import->workspace_id, 'import.handoff_retry', $import->label, $machine);
        $this->restore($import, $user, $note);

        return true;
    }

    /** The machine said hello again: a restore waiting for it goes out now. */
    public function machineBack(Machine $machine): void
    {
        foreach (Import::query()->where('machine_id', $machine->id)->where('handoff_state', 'awaiting')->with('user')->get() as $import) {
            if (($user = self::runner($import)) !== null && $import->workspace_id === $machine->workspace_id) {
                $import->setRelation('machine', $machine);
                $this->resume($import, $user);
            }
        }
    }

    private function resume(Import $import, User $user): bool
    {
        $note = $import->handoff_note;
        if (! $this->claim($import, ['awaiting'], 'restoring', false)) {
            return false;
        }
        $this->restore($import, $user, $note);

        return true;
    }

    /**
     * Sets Traefik not to restart, and stops it.
     *
     * @param  string  $attempt  what the move to freeing wrote, so this request knows the handoff is still its own
     */
    private function free(Import $import, User $user, string $checked, string $attempt): void
    {
        // Still this request's: one stalled past the point a hand back may take it over sends nothing. The attempt, not the
        // row's updated_at, says so: other writes to the import (a move recording moved_at, say) don't make it someone else's.
        $ours = fn () => Import::query()->whereKey($import->id)->where('handoff_state', 'freeing')->whereNull('handoff_job_id')->where('handoff_attempt', $attempt);
        if (! $ours()->exists()) {
            return;
        }
        try {
            // Run when Traefik's answer comes, so the machine may have gone, or left the workspace, since the handoff began.
            $machine = $this->machine($import);
            $unit = self::UNITS[$machine->proxy ?? 'caddy'] ?? 'caddy';
            $job = $this->runHelper($machine, $user, $this->helper($import, $machine, self::stopCommand($checked, self::facts($import)['restart'], $unit, self::proxyWas($import)), 'stop', host: true));
        } catch (RuntimeException $e) {
            // The gateway may have taken it before its answer was lost, so Traefik may stop yet: it stays counted as handed over,
            // and Hand back (harmless if it didn't stop) puts it back.
            $this->record($import, null, 'freeing', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            return;
        }
        if ($ours()->update(['handoff_job_id' => $job->id, 'updated_at' => now()]) === 1) {
            $import->refresh();
            $this->settle($job);

            return;
        }
        // Taken over while it was being sent: the stop goes out with nothing following it, so it's undone.
        $import->refresh();
        // A restore that's on its way already may run before it: this one, sent after the stop, runs after it, and becomes the one followed.
        if (in_array($import->handoff_state, ['restored', 'failed', 'restoring'], true)
            && Import::query()->whereKey($import->id)->whereIn('handoff_state', ['restored', 'failed', 'restoring'])->update(['handoff_state' => 'restoring', 'handoff_job_id' => null, 'handed_at' => $import->handed_at ?? now(), 'updated_at' => now()]) === 1) {
            $this->restore($import->refresh(), $user, self::t('A stop of Dokploy’s Traefik went out after the handoff was taken over, so it’s been started again.'));
        }
    }

    /**
     * Notes on the machine how its proxy is, as systemd says: whether it
     * starts with the machine, then whether it runs ("enabled inactive",
     * say, or "none none" when it isn't installed). Exits when it can't.
     */
    public static function noteProxy(string $unit, string $was): string
    {
        $host = 'nsenter -t 1 -m -u -i -n -p systemctl';

        return "{ e=\$({$host} is-enabled {$unit} 2>/dev/null); a=\$({$host} is-active {$unit} 2>/dev/null);"
            ." echo \"\${e:-none} \${a:-none}\" > {$was} || { echo ".escapeshellarg(self::t('ServerOS couldn’t note how the machine’s proxy was, so Dokploy’s Traefik wasn’t stopped.')).'; exit 1; }; }';
    }

    /**
     * Notes on the machine how its proxy was, for a hand back to put back:
     * whether it starts with the machine, and whether it runs. Then checks
     * Traefik routes what was checked and restarts as recorded, sets it not
     * to restart, and stops it. Nothing stops when the note can't be left.
     *
     * @param  string  $was  where the note goes, as the step's container sees the machine
     */
    public static function stopCommand(string $checked, string $restart, string $unit, string $was): string
    {
        $traefik = self::TRAEFIK;
        $policy = explode(':', $restart)[0];

        return implode(' && ', [
            // First, before anything here changes it.
            self::noteProxy($unit, $was),
            // Only on the routes that were checked: one Traefik loaded since (a new app's) would go down with it unchecked.
            '[ "$(docker exec '.$traefik.' sh -c \''.self::routesCommand().'\' | tr -d \' \t\r\n\' | sha256sum | cut -c1-64)" = "'.$checked.'" ] || { echo "Dokploy’s Traefik has routes it didn’t have when they were checked, so it wasn’t stopped. Hand over the ports again to check them again."; exit 3; }',
            // As a hand back puts it back: changed since, a hand back would put back what it was then.
            '[ "$(docker inspect -f \'{{.HostConfig.RestartPolicy.Name}}\' '.$traefik.')" = "'.$policy.'" ] || { echo '.escapeshellarg(self::t('Dokploy’s Traefik restarts differently than when it was checked, so it wasn’t stopped. Hand over the ports again to check it again.')).'; exit 3; }',
            "docker update --restart=no {$traefik}",
            "docker stop -t 10 {$traefik}",
            '[ "$(docker inspect -f \'{{.State.Running}}\' '.$traefik.')" = false ]',
        ]);
    }

    /**
     * Gives every moved app its domains on ServerOS's proxy, one at a time:
     * first one without a login (which installs and starts the proxy if it
     * isn't yet), then each once the one before has its domains. The daemon
     * writes an app's site and reloads the proxy under that app's own lock
     * only, so two apps at once can fail a reload, and one that fails sends
     * everything back to Traefik.
     */
    private function route(Import $import, User $user): void
    {
        // Run when the stop finishes, so the machine may have gone, or left the workspace, since the handoff began. Traefik
        // is stopped by now: it ends failed with Hand back open, rather than going back on its own to a machine that can't take it.
        try {
            $machine = $this->machine($import);
        } catch (RuntimeException $e) {
            $this->record($import, null, 'routing', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            return;
        }
        $plan = $this->plan($import, $machine);
        // Something changed since it was checked (an app redeployed differently, say): Traefik gets the ports back.
        if ($plan['problems'] !== []) {
            if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, implode("\n", $plan['problems']), implode("\n", $plan['problems']));
            }

            return;
        }
        if ($plan['targets'] === []) {
            $this->settleRouting($import, $user);

            return;
        }
        ImportItem::query()->whereKey(array_map(fn (array $t) => $t['item']->id, $plan['targets']))->update(['handoff_state' => 'waiting', 'handoff_job_id' => null, 'handoff_note' => null]);
        $this->sendNext($import, $machine, $user, $plan['targets']);
        $this->settleRouting($import->fresh() ?? $import, $user);
    }

    /** Whether the machine's proxy is installed already, as its services say: then no deploy has to install it. */
    private static function proxyInstalled(Machine $machine): bool
    {
        $unit = self::UNITS[$machine->proxy ?? 'caddy'] ?? null;
        if ($unit === null) {
            return false;
        }
        foreach ((array) ($machine->inventory['services'] ?? []) as $found) {
            if (is_array($found) && in_array($found['key'] ?? null, ["systemd:{$unit}.service", "systemd:{$unit}"], true)) {
                return true;
            }
        }

        return false;
    }

    /** Once an app has its domains on the proxy, the next one waiting goes. */
    private function release(Import $import, User $user): void
    {
        if ($import->handoff_state !== 'routing' || ! $import->items()->where('handoff_state', 'waiting')->exists()) {
            return;
        }
        // One didn't take its domains: everything goes back, so nothing more is sent.
        if ($import->items()->where('handoff_state', 'failed')->exists()) {
            return;
        }
        try {
            $machine = $this->machine($import);
        } catch (RuntimeException $e) {
            // Not sent: each says why, and the handoff settles as the rest finish.
            $import->items()->where('handoff_state', 'waiting')->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr($e->getMessage(), 0, 1000)]);

            return;
        }
        $this->sendNext($import, $machine, $user, $this->plan($import, $machine)['targets']);
    }

    /**
     * Sends the next app waiting for the proxy, the ones without a login
     * first (the simplest way to get the proxy going), unless one is on its
     * way still, or one didn't take its domains. Decided and sent under a
     * lock on the import, so two apps finishing at the same moment send one
     * between them, and none goes once a hand back has taken over.
     *
     * @param  list<Target>  $targets
     */
    private function sendNext(Import $import, Machine $machine, User $user, array $targets): void
    {
        $order = collect($targets)->sortBy(fn (array $t) => $t['auth'] === null ? 0 : 1)->values();
        $job = $this->whileRouting($import, $import->handoff_attempt, function () use ($import, $order, $machine, $user) {
            if ($import->items()->whereIn('handoff_state', ['sending', 'guarding', 'locking', 'routing', 'failed'])->exists()) {
                return null;
            }
            $waiting = $import->items()->where('handoff_state', 'waiting')->pluck('id')->all();
            $next = $order->first(fn (array $t) => in_array($t['item']->id, $waiting, true));

            // Taken off the waiting list here, so it's sent once.
            return $next !== null && ImportItem::query()->whereKey($next['item']->id)->where('handoff_state', 'waiting')
                ->update(['handoff_state' => 'sending', 'handoff_job_id' => null]) === 1 ? $this->send($machine, $user, $next) : null;
        });
        if ($job !== null) {
            $this->settle($job);
        }
    }

    /**
     * Sends one of the apps' jobs only while the handoff still routes them,
     * on the attempt that read it so, as the import's row says under a lock.
     * A hand back taking the handoff over writes its own state and attempt
     * to that row in one statement, so it either waits for this to be sent,
     * and its restore goes after, or went first, and nothing more is sent.
     * Each job sent counts as the handoff moving on, for the watchdog.
     *
     * @template T
     *
     * @param  \Closure(): (T|null)  $send
     * @return T|null null when it wasn't sent
     */
    private function whileRouting(Import $import, ?string $attempt, \Closure $send): mixed
    {
        return DB::transaction(function () use ($import, $attempt, $send) {
            $row = Import::query()->whereKey($import->id)->lockForUpdate()->first();
            if ($row === null || $row->handoff_state !== 'routing' || $row->handoff_attempt !== $attempt) {
                return null;
            }
            $sent = $send();
            if ($sent !== null) {
                Import::query()->whereKey($import->id)->update(['updated_at' => now()]);
            }

            return $sent;
        });
    }

    /**
     * Deploys an app taken off the waiting list with its domains, or first
     * on a placeholder over plain HTTP when it's behind basic auth, so its
     * login is in place before its domains are. Null when it couldn't be
     * sent (the item says why), or when it was taken over meanwhile.
     *
     * @param  Target  $target
     */
    private function send(Machine $machine, User $user, array $target): ?DaemonJob
    {
        $item = $target['item'];
        $sending = fn () => ImportItem::query()->whereKey($item->id)->where('handoff_state', 'sending');
        try {
            if ($target['auth'] !== null) {
                $job = $this->queue->deploy($machine, $user, [...$target['deploy'], 'domains' => [$this->placeholder($item)], 'https' => false]);
                $state = 'guarding';
            } else {
                $job = $this->queue->deploy($machine, $user, $target['deploy']);
                $state = 'routing';
            }

            return $sending()->update(['handoff_state' => $state, 'handoff_job_id' => $job->id, 'handoff_note' => null]) === 1 ? $job : null;
        } catch (RuntimeException $e) {
            $sending()->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handoff_note' => mb_substr($e->getMessage(), 0, 1000)]);

            return null;
        }
    }

    private function itemFinished(ImportItem $item, DaemonJob $job): void
    {
        $import = $item->import;
        // Handed back, or stopped, meanwhile: nothing more goes to the machine for it.
        if ($import->handoff_state !== 'routing') {
            return;
        }
        $user = self::runner($import, $job->user);
        // What sends its next job, or the next app, checks the handoff is still on this attempt.
        $attempt = $import->handoff_attempt;
        $ok = $job->state === 'succeeded';
        $state = (string) $item->handoff_state;
        $machine = $import->machine;
        $target = $machine === null ? null : collect($this->plan($import, $machine)['targets'])->first(fn (array $t) => $t['item']->id === $item->id);
        $fail = fn (string $why) => ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $state)
            ->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr($why, 0, 1000)]);
        // Another app didn't take its domains, so it all goes back: this one isn't taken further, so that's sooner.
        $failed = $import->items()->where('handoff_state', 'failed')->whereKeyNot($item->id)->value('service');

        // A deploy counts only once the proxy took it: otherwise it says why it left the proxy alone.
        $note = is_string($job->result['proxy_note'] ?? null) && $job->result['proxy_note'] !== '' ? $job->result['proxy_note'] : null;
        if (! $ok || $user === null || $machine === null || $target === null) {
            $fail(self::why($job));
        } elseif ($note !== null && $state !== 'locking') {
            $fail($note);
        } elseif ($failed !== null && $state !== 'routing') {
            $fail(self::t('Not finished: :name didn’t take its domains, so they all go back to Dokploy’s Traefik.', ['name' => (string) $failed]));
        } elseif ($state === 'guarding') {
            // The login goes in while only the placeholder reaches the app.
            $stored = [...SiteSwitches::stored($machine, (string) $item->service), 'user' => $target['auth']['user'] ?? 'admin', 'hash' => password_hash((string) ($target['auth']['password'] ?? ''), PASSWORD_BCRYPT)];
            try {
                $this->machine($import);
                $next = $this->whileRouting($import, $attempt, fn () => $this->queue->queue($machine, $user, SiteSwitches::KIND, SiteSwitches::job((string) $item->service, $stored), (string) $item->service, 120));
                // Read again under a lock: another app's login, written while this one was being sent, stays.
                if ($next !== null) {
                    DB::transaction(function () use ($machine, $item, $stored, $next) {
                        $locked = Machine::query()->whereKey($machine->id)->lockForUpdate()->firstOrFail();
                        $settings = $locked->app_settings ?? [];
                        $settings[(string) $item->service] = [...($settings[(string) $item->service] ?? []), 'site' => $stored, 'site_job' => $next->id];
                        $locked->forceFill(['app_settings' => $settings])->save();
                    });
                    $machine->refresh();
                    $this->advance($item, $job, $state, 'locking', $next);
                }
            } catch (RuntimeException $e) {
                $fail($e->getMessage());
            }
        } elseif ($state === 'locking') {
            try {
                $this->machine($import);
                $next = $this->whileRouting($import, $attempt, fn () => $this->queue->deploy($machine, $user, $target['deploy']));
                if ($next !== null) {
                    $this->advance($item, $job, $state, 'routing', $next);
                }
            } catch (RuntimeException $e) {
                $fail($e->getMessage());
            }
        } else {
            ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $state)->update(['handoff_state' => 'routed', 'handoff_note' => null]);
        }

        if ($user !== null) {
            $this->release($import->fresh() ?? $import, $user);
            $this->settleRouting($import->fresh() ?? $import, $user);
        }
    }

    /** Moves an item on to its next job, only while it still waits on the last one. */
    private function advance(ImportItem $item, DaemonJob $job, string $from, string $to, DaemonJob $next): void
    {
        $moved = ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $from)
            ->update(['handoff_state' => $to, 'handoff_job_id' => $next->id]);
        if ($moved === 1) {
            $this->settle($next);
        }
    }

    /**
     * Once no app is on its way: when they all took their domains, each
     * domain is asked for from the machine; otherwise everything goes back
     * to Dokploy's Traefik.
     */
    private function settleRouting(Import $import, User $user): void
    {
        if ($import->handoff_state !== 'routing' || $import->items()->whereIn('handoff_state', ['sending', 'guarding', 'locking', 'routing'])->exists()) {
            return;
        }
        // An app before it didn't take its domains, so the rest weren't tried.
        $import->items()->where('handoff_state', 'waiting')->update(['handoff_state' => 'failed', 'handoff_note' => self::t('Not tried: an app before it didn’t take its domains.')]);
        $machine = $import->machine;
        $plan = $machine === null ? ['targets' => [], 'problems' => []] : $this->plan($import, $machine);
        $targets = collect($plan['targets'])->keyBy(fn (array $t) => $t['item']->id);
        foreach ($import->items()->where('handoff_state', 'routed')->get() as $item) {
            // Changed meanwhile (a deploy outside the handoff), so it may not serve what it took.
            if (! $targets->has($item->id)) {
                ImportItem::query()->whereKey($item->id)->where('handoff_state', 'routed')
                    ->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr(implode("\n", $plan['problems']) ?: self::t(':name changed while the ports were handed over.', ['name' => (string) $item->service]), 0, 1000)]);

                continue;
            }
            // A deploy started meanwhile, outside the handoff, and finishing after it, decides what the app serves.
            $latest = $machine === null ? null : Placement::latestDeploy($machine, (string) $item->service);
            $domains = (array) ($latest?->command['job']['domains'] ?? []);
            $wanted = $targets[$item->id]['domains'];
            if ($latest !== null && $latest->id !== $item->handoff_job_id && array_diff($wanted, $domains) !== []) {
                ImportItem::query()->whereKey($item->id)->where('handoff_state', 'routed')
                    ->update(['handoff_state' => 'failed', 'handoff_note' => self::t('Another deploy of :name came after the handoff’s, without its domains.', ['name' => (string) $item->service])]);
            }
        }
        $failed = $import->items()->where('handoff_state', 'failed')->get();
        // Something changed since it was checked, so it may not serve everything it should: back to Traefik.
        if ($failed->isEmpty() && $plan['problems'] !== []) {
            if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, implode("\n", $plan['problems']), implode("\n", $plan['problems']));
            }

            return;
        }
        if ($failed->isEmpty()) {
            // Every app took its domains: each has to answer, from the machine, before the ports count as handed over.
            if ($this->record($import, null, 'routing', ['handoff_state' => 'verifying', 'handoff_job_id' => null])) {
                $this->verify($import, $user, $plan['targets']);
            }

            return;
        }
        $why = $failed->map(fn (ImportItem $item) => "{$item->service}: {$item->handoff_note}")->implode("\n");
        if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
            $this->restore($import, $user, self::t("These apps didn’t take their domains, so Dokploy’s Traefik has the ports again:\n:apps", ['apps' => $why]),
                self::t("These apps didn’t take their domains:\n:apps", ['apps' => $why]));
        }
    }

    /**
     * Asks for every domain from the machine itself, as a visitor would
     * (each name sent to 127.0.0.1): over HTTPS, with a valid certificate,
     * where it had one, and over plain HTTP otherwise.
     *
     * @param  list<Target>  $targets
     */
    private function verify(Import $import, User $user, array $targets): void
    {
        $checks = [];
        foreach ($targets as $target) {
            foreach ($target['domains'] as $domain) {
                $checks[] = [$target['https'] ? 'https' : 'http', $domain];
            }
        }
        try {
            $machine = $this->machine($import);
            $job = $this->runHelper($machine, $user, $this->helper($import, $machine, self::verifyCommand($checks, self::STEP_SECONDS['verify'] - 30), 'verify'));
        } catch (RuntimeException $e) {
            if ($this->record($import, null, 'verifying', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, $e->getMessage(), $e->getMessage());
            }

            return;
        }
        if (Import::query()->whereKey($import->id)->where('handoff_state', 'verifying')->whereNull('handoff_job_id')->update(['handoff_job_id' => $job->id, 'updated_at' => now()]) === 1) {
            $import->refresh();
            $this->settle($job);
        }
    }

    /**
     * Asks for each domain until it answers, or its time is up, all at once.
     * An answer counts (a login asked for, a page not found): what's checked
     * is that the machine's proxy serves the name, over HTTPS with a
     * certificate a browser takes, and that the app behind it answers. A
     * server error (5xx, such as the proxy's 502 when the app is down) isn't
     * served. Each one that doesn't is a line: "unserved <domain> <why>".
     *
     * @param  list<array{0: string, 1: string}>  $checks  scheme and domain
     */
    public static function verifyCommand(array $checks, int $seconds): string
    {
        $lines = ['dir=$(mktemp -d)'];
        foreach ($checks as [, $domain]) {
            $lines[] = 'printf \'127.0.0.1 %s\n\' '.escapeshellarg($domain).' >> /etc/hosts';
        }
        $lines = [...$lines,
            'check() {',
            '  end=$(( $(date +%s) + '.$seconds.' ))',
            '  while :; do',
            '    if out=$(wget -q -T 15 -O /dev/null "$1://$2/" 2>&1); then echo ok > "$dir/$2"; return; fi',
            // Busybox's wget says "server returned error: HTTP/1.1 502 Bad Gateway": a 5xx is asked again, any other is an answer.
            '    case "$out" in *"server returned error: HTTP/"[0-9]"."[0-9]" 5"*) ;; *"server returned error"*) echo ok > "$dir/$2"; return;; esac',
            '    if [ "$(date +%s)" -ge "$end" ]; then',
            '      case "$out" in',
            '        *"server returned error"*) echo error;;',
            '        *"certificate verify failed"*|*SSL_connect*|*ssl_client*|*TLS*) echo certificate;;',
            '        *"Connection refused"*) echo refused;;',
            '        *"timed out"*|*imeout*) echo timeout;;',
            '        *) echo other;;',
            '      esac > "$dir/$2"',
            '      return',
            '    fi',
            '    sleep 5',
            '  done',
            '}',
        ];
        foreach ($checks as [$scheme, $domain]) {
            $lines[] = 'check '.$scheme.' '.escapeshellarg($domain).' &';
        }

        return implode("\n", [...$lines,
            'wait',
            'failed=0',
            'for d in '.implode(' ', array_map(fn (array $check) => escapeshellarg($check[1]), $checks)).'; do',
            '  r=$(cat "$dir/$d" 2>/dev/null || echo other)',
            '  [ "$r" = ok ] || { echo "unserved $d $r"; failed=1; }',
            'done',
            'exit $failed',
        ]);
    }

    /**
     * The domains the check said didn't answer, each with why, in words.
     *
     * @return array<string, string>
     */
    private static function unserved(DaemonJob $job): array
    {
        $why = [
            'certificate' => self::t('no valid certificate over HTTPS'),
            'refused' => self::t('nothing answered'),
            'timeout' => self::t('no answer in time'),
            'other' => self::t('no answer'),
            'error' => self::t('a server error (5xx), so the app behind it isn’t answering'),
        ];
        $found = [];
        foreach ([...(array) ($job->error['output_tail'] ?? []), ...ServiceView::output($job)] as $line) {
            if (is_string($line) && preg_match('/unserved ([a-z0-9.-]+) (certificate|refused|timeout|other|error)\s*$/', $line, $m) === 1) {
                $found[$m[1]] = $why[$m[2]];
            }
        }

        return $found;
    }

    /**
     * Stops ServerOS's proxy and starts Traefik again, restarting as it did
     * before. Returns why it couldn't be sent, if it couldn't. A machine
     * that's offline gets it once it's back.
     *
     * Not while other apps on the machine have domains on ServerOS's proxy:
     * Traefik has no route for them, so they'd go offline. The proxy keeps
     * the ports, and the handoff ends failed, saying which domains and what
     * to do, still counted as handed over so Hand back stays open.
     *
     * @param  string|null  $cause  what went wrong, in words that hold whether or not Traefik gets the ports back: said instead of $why when it doesn't
     */
    private function restore(Import $import, ?User $user, ?string $why, ?string $cause = null): ?string
    {
        try {
            // Found here, so a machine that can't take it (gone, or its daemon too old) ends failed, with Hand back still open.
            $machine = $this->machine($import);
            $unit = self::UNITS[$machine->proxy ?? 'caddy'] ?? 'caddy';
            if ($user === null) {
                throw new RuntimeException(__('Nobody to run it as.'));
            }
            if (($others = $this->otherDomains($import, $machine)) !== []) {
                $kept = self::keptNote($machine, $others);
                $this->keepPorts($this->waiting($import), $import, $machine, trim(($cause ?? '')."\n".$kept));

                return $kept;
            }
            $job = $this->runHelper($machine, $user, $this->helper($import, $machine, self::restoreCommand($unit, self::facts($import)['restart'], self::proxyWas($import), $this->reach($import, $machine)), 'restore', host: true), back: true);
        } catch (RuntimeException $e) {
            $machine = $import->machine;
            // Nothing can reach it now: it waits for the machine, and goes out as soon as it's back.
            $offline = $machine !== null && $user !== null && $machine->workspace_id === $import->workspace_id && ! $machine->isOnline();
            $said = $offline ? self::t(':machine is offline. Dokploy’s Traefik gets the ports back as soon as it’s back.', ['machine' => $machine->name]) : $e->getMessage();
            $note = trim(($why ?? '')."\n".$said);
            $failed = $this->waiting($import)->update(['handoff_state' => $offline ? 'awaiting' : 'failed', 'handoff_note' => $offline ? $note : self::failedNote($import, $note, false), 'updated_at' => now()]) === 1 && ! $offline;
            $import->refresh();
            if ($failed) {
                $this->gaveUp($import);
            }

            return $e->getMessage();
        }
        // Linked only while the import waits for a restore: one whose answer came late doesn't take over a newer one's place.
        if ($this->waiting($import)->update(['handoff_job_id' => $job->id, 'handoff_note' => $why, 'updated_at' => now()]) === 1) {
            $import->refresh();
            $this->settle($job);
        } else {
            $import->refresh();
        }

        return null;
    }

    /**
     * The containers of each app the handoff took off Dokploy's network, and
     * the names Traefik's routes reach them by there. Never in a restore's
     * way: none, when they can't be worked out.
     *
     * @return list<array{labels: list<string>, alias: string}>
     */
    private function reach(Import $import, Machine $machine): array
    {
        $switched = $import->items()->whereNotNull('route_from')->whereNotNull('service')->pluck('id')->all();
        if ($switched === []) {
            return [];
        }
        try {
            $reach = [];
            foreach (app(DokploySwitch::class)->targets($import, $machine) as $target) {
                if (in_array($target['item']->id, $switched, true) && ! $target['joined']) {
                    array_push($reach, ...$target['reach']);
                }
            }

            return $reach;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Gives the ports back to Traefik, or leaves them with the machine's proxy
     * when Traefik can't take them: it's gone, or doesn't stay up. Either way
     * something serves the domains. The proxy is a service of the machine's
     * own, reached from the container through the machine's first process.
     * Done only once Traefik has the ports: it runs, the proxy doesn't,
     * nothing of the proxy's listens on 80 or 443, and both answer, and
     * all of that still holds five seconds later, so a Traefik that starts
     * and then exits isn't taken for one that has them.
     *
     * The proxy goes back to how the stop noted it was ($was): it's stopped
     * for Traefik either way, and kept from starting with the machine only
     * when it didn't before (or wasn't installed). One that was running
     * starts again once Traefik has the ports, so it can't take them. With
     * no note, the handoff never got as far as the stop, so nothing it did
     * changed the proxy: it's only stopped. When Traefik can't take the
     * ports, the proxy keeps them, and starts with the machine too.
     *
     * The apps in $reach go back on Traefik's network first, under the names
     * its routes use, so their domains answer as soon as it has the ports.
     * The deploys that keep them there follow once it does.
     *
     * @param  string  $was  where the stop noted how the proxy was, as the step's container sees the machine
     * @param  list<array{labels: list<string>, alias: string}>  $reach
     */
    public static function restoreCommand(string $unit, string $restart, string $was, array $reach = []): string
    {
        $host = 'nsenter -t 1 -m -u -i -n -p systemctl';
        $traefik = self::TRAEFIK;
        // The proxy's own process, as the machine's sockets name it.
        $process = $unit === 'apache2' ? 'apache2|httpd' : $unit;
        $holds = implode(' && ', [
            "[ \"\$(docker inspect -f '{{.State.Running}}' {$traefik})\" = true ]",
            "! {$host} is-active --quiet {$unit}",
            "! netstat -ltnp 2>/dev/null | awk '\$4 ~ /:(80|443)\$/ {print \$7}' | grep -Eq '/({$process})\$'",
            "{ out=\$(wget -q -T 5 -O /dev/null http://127.0.0.1/ 2>&1) || case \"\$out\" in *'server returned error'*) true;; *) false;; esac; }",
            'nc -z -w 3 127.0.0.1 443',
        ]);

        // Said last when it didn't finish but something serves the ports all the same, so trying again by itself won't help.
        $settled = 'echo '.escapeshellarg(self::SETTLED);

        return implode("\n", [
            "docker inspect {$traefik} >/dev/null 2>&1 || { echo ".escapeshellarg(self::t('Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.'))."; ! {$host} is-active --quiet {$unit} || {$settled}; exit 1; }",
            ...array_map(fn (array $app) => 'for c in $(docker ps -q'.implode('', array_map(fn (string $label) => ' --filter '.escapeshellarg("label={$label}"), $app['labels'])).'); do'
                .' docker network connect --alias '.escapeshellarg($app['alias']).' '.DokploySwitch::NETWORK.' "$c" 2>/dev/null || true; done', $reach),
            "was=\$(cat {$was} 2>/dev/null)",
            "case \"\$was\" in disabled\\ *|none\\ *|not-found\\ *) {$host} disable --now {$unit} 2>/dev/null || true;; *) {$host} stop {$unit} 2>/dev/null || true;; esac",
            "if docker update --restart={$restart} {$traefik} && docker start {$traefik}; then",
            '  for i in $(seq 1 15); do',
            // Asked again a few seconds on: one that answered once and then stopped goes the way of one that never started.
            "    if {$holds}; then sleep 5; if {$holds}; then",
            "      case \"\$was\" in *\\ active|*\\ reloading) {$host} start {$unit} 2>/dev/null || true;; esac",
            '      exit 0',
            '    fi; break; fi',
            '    sleep 2',
            '  done',
            'fi',
            // Down, starting and stopping, or the ports not its: kept from coming back on its own while the proxy serves.
            // Only when there's a proxy to serve: with none installed, Traefik stopping would leave nothing on the ports.
            "if {$host} cat {$unit} >/dev/null 2>&1; then",
            "  docker update --restart=no {$traefik}; docker stop -t 10 {$traefik}",
            "  {$host} enable --now {$unit} && ok=1",
            '  echo '.escapeshellarg(self::t('Dokploy’s Traefik didn’t start, or didn’t get the ports, so ServerOS’s proxy has them again.')),
            'else',
            "  [ \"\$(docker inspect -f '{{.State.Running}}' {$traefik})\" != true ] || ok=1",
            '  echo '.escapeshellarg(self::t('ServerOS’s proxy isn’t on this machine, so Dokploy’s Traefik was left running. Check its domains answer.')),
            'fi',
            '[ -z "$ok" ] || '.$settled,
            'exit 1',
        ]);
    }

    /** Where the stop notes how the machine's proxy was before the handoff, as the steps' containers see the machine. */
    private static function proxyWas(Import $import): string
    {
        return '/marks/proxy-'.$import->id;
    }

    /** @return Builder<Import> the import, while it's restoring with no restore linked yet */
    private function waiting(Import $import): Builder
    {
        return Import::query()->whereKey($import->id)->where('handoff_state', 'restoring')->whereNull('handoff_job_id');
    }

    /** The import that noted this take-over of Traefik as its own, if one did. */
    private function noted(DaemonJob $job): ?Import
    {
        return Import::query()->where('machine_id', $job->machine_id)->whereNotNull('handoff_facts')->get()
            ->first(fn (Import $import) => self::facts($import)['adopt'] === $job->id);
    }

    /**
     * The take-over of Traefik the handoff sent to ask it is over. One that
     * took is held as a switch's take-over is (switch_adopted): it means
     * ServerOS took Traefik over for this import, to let it go once nothing
     * on the machine is switched. The switch's release lets it go then
     * (unadopt), keeps it held until the machine says it did, and
     * imports:tidy asks again until it does; the import isn't discarded
     * while it holds it. A take-over whose word never came ($job gone, or
     * quiet past its time) took if the machine reports Traefik as
     * ServerOS's.
     */
    private function tookOver(Import $import, ?DaemonJob $job): void
    {
        $took = $job !== null && ! $job->isActive()
            ? $job->state === 'succeeded'
            : $import->machine !== null && (DokploySwitch::traefik($import->machine)['details']['managed'] ?? null) === 'true';
        Import::query()->whereKey($import->id)->update([
            'handoff_facts' => self::encodeFacts([...(array) Import::query()->whereKey($import->id)->value('handoff_facts'), 'adopt' => null]),
            ...($took ? ['switch_adopted' => true] : []),
        ]);
        $import->refresh();
    }

    /**
     * Lets go of Traefik where the handoff took it over, now it no longer
     * needs it: the check failed or was stopped, or the ports are back with
     * Traefik. The switch's release does it, which waits while anything on
     * the machine is switched (a switch still needs it then).
     */
    private function letGo(Import $import): void
    {
        if (Import::query()->whereKey($import->id)->value('switch_adopted') === true) {
            rescue(fn () => app(DokploySwitch::class)->releaseStuck());
        }
    }

    /**
     * Why an import can't be discarded yet, or null: the take-over of
     * Traefik its handoff sent to ask it may still take, and only the
     * import knows to let go of it. Once that's over, the switch's
     * guard (switch_adopted) has the last word.
     */
    public function unfinished(Import $import): ?string
    {
        $adopt = self::facts($import)['adopt'];
        $machine = $import->machine;
        if ($adopt === null || $machine === null || (int) $machine->workspace_id !== (int) $import->workspace_id) {
            return null;
        }
        $job = DaemonJob::query()->find($adopt);
        if ($job !== null && $job->isActive() && ! $job->isStale()) {
            return __('ServerOS is taking over Dokploy’s Traefik to ask it what it serves, and lets go of it after. Discard it once that’s done.');
        }
        // Its word never came: settled now.
        $this->tookOver($import, $job);

        return null;
    }

    /** Asks Traefik what it routes, taking it over first (which changes nothing about it) when ServerOS doesn't run it yet. */
    private function ask(Import $import, User $user, Machine $machine): void
    {
        $traefik = DokploySwitch::traefik($machine);
        if ($traefik !== null && ($traefik['details']['managed'] ?? null) !== 'true') {
            $attempt = $import->handoff_attempt;
            $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $traefik['key'], 'dry_run' => false], (string) $traefik['key']);
            // Noted whatever happens to the check meanwhile: once it's sent it may take, and then it's let go of (tookOver()).
            Import::query()->whereKey($import->id)->update(['handoff_facts' => self::encodeFacts([...(array) Import::query()->whereKey($import->id)->value('handoff_facts'), 'adopt' => $job->id])]);
            if ($this->link($import, 'checking', $attempt, $job)) {
                $this->settle($job);
            }

            return;
        }
        $this->exec($import, $user, $machine, 'checking', self::routersCommand(), 60);
    }

    /**
     * Sends a step's one-off container. It holds no data, so there's
     * nothing to snapshot before it runs again: the snapshot would only
     * fail when the last run's container is gone.
     *
     * @param  array<string, mixed>  $spec
     */
    private function runHelper(Machine $machine, User $user, array $spec, bool $back = false): DaemonJob
    {
        // Never over an app of someone's own that has the name.
        if (($taken = self::nameTaken($machine, (string) $spec['service'])) !== null) {
            throw new RuntimeException($taken);
        }
        // A removal runs beside a deploy, and takes every container of the step's service with it, this one's too.
        if ($this->removing($machine, (string) $spec['service'])) {
            throw new RuntimeException(self::t('ServerOS is removing the last step’s container on :machine. Try again in a minute.', ['machine' => $machine->name]));
        }

        return $this->queue->deployHandoffStep($machine, $user, $spec, $back);
    }

    /**
     * Removes each step's container once its step is done: left on the
     * machine with its Docker socket (and, after the stop or a hand back,
     * privileged in its process space), it could be started again from the
     * services list, outside the handoff. Only that container: it has no
     * data, and nothing else is touched, not even an app of someone's own
     * named like one where no handoff sent a step. Never while its handoff is
     * partway, when the next step may go out at any moment, nor while a
     * step of it runs.
     *
     * @return int how many removals it sent
     */
    public function tidy(Machine $machine): int
    {
        $found = self::helperContainers($machine);
        if ($found === [] || $this->queue->unavailable($machine) !== null) {
            return 0;
        }
        $services = array_values(array_unique(array_column($found, 'service')));
        $running = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->whereIn('service', $services)
            ->whereIn('state', ['queued', 'running'])->pluck('service')->all();
        // Sent lately already: one that failed is tried again a while later, not every minute.
        $sent = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'service_remove')->whereIn('service', array_column($found, 'key'))
            ->where('created_at', '>', now()->subMinutes(10))->pluck('service')->all();
        $imports = Import::query()->whereIn('id', array_column($found, 'import'))->with('user')->get()->keyBy('id');
        $removed = 0;
        foreach ($found as $container) {
            $import = $imports[$container['import']] ?? null;
            if (in_array($container['service'], $running, true) || in_array($container['key'], $sent, true)
                || in_array($import?->handoff_state, self::BUSY, true)) {
                continue;
            }
            $user = $import === null ? $machine->workspace?->owner : self::runner($import);
            if ($user === null) {
                continue;
            }
            try {
                $this->queue->queue($machine, $user, 'service_remove', ['type' => 'service_remove', 'service' => $container['key'], 'delete_data' => false, 'delete_adopted_volumes' => false], $container['key']);
                $removed++;
            } catch (RuntimeException) {
                break;
            }
        }

        return $removed;
    }

    /** Whether a step's container of this service is being removed. */
    private function removing(Machine $machine, string $service): bool
    {
        $keys = array_column(array_filter(self::helperContainers($machine), fn (array $c) => $c['service'] === $service), 'key');

        return $keys !== [] && DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'service_remove')->whereIn('service', $keys)
            ->whereIn('state', ['queued', 'running'])->get()->contains(fn (DaemonJob $job) => ! $job->isStale());
    }

    /**
     * The steps' containers the machine last reported: each by the Compose
     * project the daemon runs it in, "serveros-dokploy-handoff-<import>".
     *
     * @return list<array{key: string, service: string, import: int}>
     */
    private static function helperContainers(Machine $machine): array
    {
        $found = [];
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            $project = is_array($service) ? (string) ($service['details']['compose_project'] ?? '') : '';
            // Only a step's: an app of someone's own named so, where no handoff sent one, is theirs.
            if (preg_match('/^serveros-('.preg_quote(self::HELPER_PREFIX, '/').'(\d+))$/', $project, $m) === 1 && is_string($service['key'] ?? null) && str_starts_with($service['key'], 'docker:')
                && self::isStep($machine, $m[1])) {
                $found[] = ['key' => $service['key'], 'service' => $m[1], 'import' => (int) $m[2]];
            }
        }

        return $found;
    }

    /**
     * The one-off container that runs a step: Compose, so the daemon runs it
     * and says when it's done. The daemon watches a Compose app with no web
     * port for a few seconds only, so each step says it's done on a port of
     * the machine's loopback, which the deploy's health check asks for as
     * long as the step may take.
     *
     * Every step is the same service, so the daemon runs them one at a time,
     * in the order they're sent: a hand back sent while the stop still runs
     * waits for it. Each run leaves its mark on the machine first, and a run
     * that finds its mark there does nothing: when a later step's deploy
     * fails, the daemon brings the release before it back up, and the step
     * it ran (the stop, say) mustn't run again.
     *
     * @param  'stop'|'verify'|'restore'  $step
     * @return array<string, mixed>
     */
    private function helper(Import $import, Machine $machine, string $command, string $step, bool $host = false): array
    {
        $port = self::signalPort($machine);
        $seconds = self::STEP_SECONDS[$step];
        $mark = $step.'-'.bin2hex(random_bytes(16));
        $script = self::step($command, $port, $seconds, $mark, required: $step === 'stop');
        $service = ['image' => self::HELPER_IMAGE, 'restart' => 'no', 'network_mode' => 'host', 'volumes' => ['/var/run/docker.sock:/var/run/docker.sock', self::MARKS.':/marks'], 'command' => ['sh', '-c', self::composeCommand($script)]];
        if ($host) {
            $service += ['pid' => 'host', 'privileged' => true];
        }
        $file = Yaml::dump(['services' => ['handoff' => $service]], 8, 2);

        return [
            'type' => 'deploy',
            'service' => self::HELPER_PREFIX.$import->id,
            'repo' => '',
            'commit' => sha1("dokploy-handoff\n".$file),
            'files' => ['compose.yaml' => $file],
            'compose_file' => 'compose.yaml',
            'domains' => [],
            'port' => $port,
            // Failed tries don't count while it may still be working; after that, one more.
            'health' => ['path' => '/', 'expected_status' => 200, 'timeout_secs' => 5, 'retries' => 1, 'start_period_secs' => $seconds, 'interval_secs' => 2],
        ];
    }

    /** A script as a Compose file carries it: Compose fills in $name from its own environment before the shell sees it, and $$ is how the script keeps its $. */
    public static function composeCommand(string $script): string
    {
        return str_replace('$', '$$', $script);
    }

    /**
     * A step's command, followed, once it succeeds, by its word on the port. One that fails exits, and never says it.
     * With a mark, it runs only once: a second run finds its mark and stops before its command. A step that has to
     * run only once (the stop) doesn't run at all when it can't leave its mark.
     */
    public static function step(string $command, int $port, int $seconds, ?string $mark = null, bool $required = false): string
    {
        $once = $mark === null ? [] : [
            '[ ! -e /marks/'.$mark.' ] || { echo '.escapeshellarg(self::t('This step ran before, so it didn’t run again.')).'; exit 0; }',
            'mkdir /marks/'.$mark.($required
                ? ' || { echo '.escapeshellarg(self::t('This step couldn’t note on the machine that it ran, so it didn’t run.')).'; exit 1; }'
                : ' 2>/dev/null || true'),
        ];

        return implode("\n", [
            ...$once,
            '(',
            $command,
            ') || exit $?',
            'end=$(( $(date +%s) + '.($seconds + 60).' ))',
            'while [ "$(date +%s)" -lt "$end" ]; do printf \'HTTP/1.0 200 OK\r\nContent-Length: 3\r\n\r\nok\n\' | timeout 30 nc -l -s 127.0.0.1 -p '.$port.' >/dev/null 2>&1; done',
        ]);
    }

    /** A port on the machine's loopback that nothing uses, for a step to say it's done on. */
    private static function signalPort(Machine $machine): int
    {
        $taken = Placement::taken($machine)['ports'];
        $port = Placement::freePort($machine, self::SIGNAL_PORT);
        while (in_array($port, $taken, true)) {
            $port = Placement::freePort($machine, $port + 1);
        }

        return $port;
    }

    /**
     * What Traefik routes on ports 80 and 443 that no moved app has: from its
     * API, every provider's HTTP routers but its own and ServerOS's switch
     * routes, by their literal hosts. A router whose hosts can't be read (a
     * pattern, or a path alone) counts too, as does any TCP router, which
     * ServerOS's proxy can't take over. Dokploy's own page, if it has a
     * domain, isn't one: it's on its port too.
     *
     * @return list<string>|null null when the answer isn't Traefik's
     */
    public function unknownDomains(Import $import, string $output): ?array
    {
        $sections = self::sections($output);
        // All of it, or it isn't sure what stops with Traefik.
        if (! isset($sections['http'], $sections['tcp'], $sections['udp'], $sections['services'])) {
            return null;
        }
        $backends = self::backends($sections['services']);
        if ($backends === null) {
            return null;
        }
        $routers = self::json($sections['http']);
        $others = $routers === null ? null : [];
        foreach (['tcp', 'udp'] as $protocol) {
            $found = self::json($sections[$protocol]);
            if ($found === null) {
                return null;
            }
            // Anything else Traefik routes stops with it, and ServerOS's proxy takes none of it over.
            foreach ($found as $router) {
                if (self::active($router)) {
                    $others[] = self::t('the :protocol router :name (:rule)', ['protocol' => strtoupper($protocol), 'name' => (string) ($router['name'] ?? ''), 'rule' => (string) ($router['rule'] ?? '')]);
                }
            }
        }
        if ($routers === null || $others === null) {
            return null;
        }
        $owners = $this->owners($import);
        $appOf = $this->appOf($import, $backends);
        foreach ($routers as $router) {
            if (! self::active($router)) {
                continue;
            }
            $name = (string) ($router['name'] ?? '');
            // On an entry point of its own (another port), it stops with Traefik and nothing takes it over. What it's on is what
            // Traefik says it uses: a router naming none is on every one there is, which this can't see.
            $using = (array) ($router['using'] ?? $router['entryPoints'] ?? []);
            $entryPoints = array_values(array_diff($using, ['web', 'websecure']));
            if ($using === [] || $entryPoints !== []) {
                $others[] = $using === []
                    ? self::t('the router :name (on every entry point)', ['name' => $name])
                    : self::t('the router :name on :entrypoints', ['name' => $name, 'entrypoints' => implode(', ', $entryPoints)]);

                continue;
            }
            if (self::ownRouter($import, $name)) {
                continue;
            }
            $rule = (string) ($router['rule'] ?? '');
            $hosts = self::hosts($rule);
            if ($hosts === null) {
                $others[] = self::t('the router :name (:rule)', ['name' => $name, 'rule' => $rule]);

                continue;
            }
            // A moved domain counts only where Traefik sends it to the app that moved with it: its service, which
            // Dokploy names after the app. Another app's (on a higher priority router, say) isn't what ServerOS's proxy serves.
            // One that doesn't say where it sends them can't be shown to send them there.
            $app = $appOf($router);
            foreach ($hosts as $host) {
                if (! isset($owners[$host])) {
                    $others[] = $host;
                } elseif ($app === null || ! in_array($app, $owners[$host], true)) {
                    $others[] = self::t('the router :name, sending :domain to another app', ['name' => $name, 'domain' => $host]);
                }
            }
        }

        return array_values(array_unique($others));
    }

    /**
     * Where each of Traefik's HTTP services sends its requests: its servers' addresses, by its name.
     *
     * @return array<string, list<string>>|null null when the answer isn't Traefik's
     */
    private static function backends(string $text): ?array
    {
        $backends = [];
        foreach (self::json($text) ?? [['broken' => true]] as $service) {
            if (isset($service['broken'])) {
                return null;
            }
            $backends[(string) ($service['name'] ?? '')] = array_values(array_map(fn ($server) => is_array($server) ? (string) ($server['url'] ?? '') : '', (array) ($service['loadBalancer']['servers'] ?? [])));
        }

        return $backends;
    }

    /**
     * What Traefik does for the moved apps' domains that ServerOS's proxy
     * wouldn't: certificates it doesn't get over ports 80 and 443 (a DNS
     * challenge, a wildcard, or one Traefik was given), TLS options (client
     * certificates, TLS versions, ciphers) other than Traefik's defaults,
     * and middlewares on their routers other than Dokploy's HTTPS redirect
     * (in its file settings, as Dokploy writes it) and the basic auth login
     * that's carried over (Dokploy's too) (forward auth or an IP allow list
     * would leave the app open). A login is carried over only to the app it
     * belongs to: a router sending its domains to one app with another app's
     * login would leave the first open. And Dokploy's own page, if it has a
     * domain: it goes offline with Traefik.
     *
     * @return array{problems: list<string>, dashboard: list<string>}|null null when the answer isn't all there
     */
    public function traefikProblems(Import $import, string $output): ?array
    {
        $sections = self::sections($output);
        $routers = isset($sections['http']) ? self::json($sections['http']) : null;
        $backends = isset($sections['services']) ? self::backends($sections['services']) : null;
        $redirect = isset($sections['middlewares']) ? self::dokployRedirect($sections['middlewares']) : null;
        if ($routers === null || $backends === null || $redirect === null || ! isset($sections['resolvers'], $sections['tlsoptions'])) {
            return null;
        }
        $resolvers = self::resolvers($sections['resolvers']);
        // Traefik's default TLS options, changed in its file settings, apply to every router that names none.
        $changedDefault = in_array('default', self::tlsOptions($sections['tlsoptions']), true);
        $owners = $this->owners($import);
        $appOf = $this->appOf($import, $backends);
        $machine = $import->machine;
        // Each moved app's basic auth middleware is carried over as its login, to that app alone.
        $logins = [];
        $names = [];
        foreach ($machine === null ? [] : $this->plan($import, $machine)['targets'] as $target) {
            $logins[$target['appName']] = $target['auth'] !== null;
            $names[$target['appName']] = $target['name'];
        }
        $problems = [];
        $dashboard = [];
        foreach ($routers as $router) {
            if (! self::active($router)) {
                continue;
            }
            $name = (string) ($router['name'] ?? '');
            $hosts = self::hosts((string) ($router['rule'] ?? '')) ?? [];
            if (in_array($name, ['dokploy-router-app@file', 'dokploy-router-app-secure@file'], true)) {
                $dashboard = [...$dashboard, ...$hosts];

                continue;
            }
            // Only the moved apps' routers: anything else stops the handoff already, as a domain no moved app has.
            $moved = array_values(array_filter($hosts, fn (string $host) => isset($owners[$host])));
            if ($moved === [] || self::ownRouter($import, $name)) {
                continue;
            }
            $domains = implode(', ', $moved);
            // The app Traefik sends them to: only its own login goes with it to ServerOS's proxy.
            $app = $appOf($router);
            foreach ((array) ($router['middlewares'] ?? []) as $middleware) {
                $middleware = (string) $middleware;
                // Only Dokploy's own redirect, in its file settings, as Dokploy writes it: a middleware of another provider
                // (a container's labels) may be named so and do anything, an IP allow list or a sign-in, say.
                if ($middleware === self::REDIRECT) {
                    if (! $redirect) {
                        $problems[] = self::t(':domains: the router :name uses :middleware, which Traefik’s settings have changed from Dokploy’s redirect to HTTPS. ServerOS’s proxy wouldn’t carry that over, so the app could be left open or answer differently. Put it back in Dokploy, or take it off, then hand over again.', ['domains' => $domains, 'name' => $name, 'middleware' => $middleware]);
                    }

                    continue;
                }
                // A login is Dokploy's when it's in its file settings: a container's labels may name anything so.
                $owner = preg_match('/^auth-(.+)@file$/', $middleware, $m) === 1 && ($logins[$m[1]] ?? false) ? $m[1] : null;
                if ($owner !== null && $owner === $app) {
                    continue;
                }
                $problems[] = $owner !== null && $app !== null
                    ? self::t(':domains: the router :name sends them to :app with the login of :other. ServerOS’s proxy gives each app only its own login, so :app would be left open. Give :app a login of its own in Dokploy, then hand over again.', ['domains' => $domains, 'name' => $name, 'app' => $names[$app] ?? $app, 'other' => $names[$owner] ?? $owner])
                    : self::t(':domains: the router :name uses :middleware, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.', ['domains' => $domains, 'name' => $name, 'middleware' => $middleware]);
            }
            $tls = $router['tls'] ?? null;
            if (! is_array($tls)) {
                continue;
            }
            // Client certificates, TLS versions and ciphers aren't something ServerOS's proxy takes over.
            $options = is_string($tls['options'] ?? null) ? $tls['options'] : '';
            if ($options !== '' && explode('@', $options)[0] !== 'default') {
                $problems[] = self::t(':domains: the router :name uses the TLS options :options (client certificates, TLS versions or ciphers), which ServerOS’s proxy wouldn’t carry over, so the app could be reached without them. Take them off in Dokploy, then hand over again.', ['domains' => $domains, 'name' => $name, 'options' => $options]);
            } elseif ($changedDefault) {
                $problems[] = self::t(':domains: the router :name uses Traefik’s default TLS options, which its settings change (client certificates, TLS versions or ciphers). ServerOS’s proxy wouldn’t carry them over, so the app could be reached without them. Take them out of Traefik’s settings in Dokploy, then hand over again.', ['domains' => $domains, 'name' => $name]);
            }
            $wildcard = collect((array) ($tls['domains'] ?? []))->flatMap(fn ($d) => is_array($d) ? [$d['main'] ?? '', ...(array) ($d['sans'] ?? [])] : [])
                ->contains(fn ($d) => is_string($d) && str_starts_with($d, '*.'));
            $resolver = is_string($tls['certResolver'] ?? null) && $tls['certResolver'] !== '' ? $tls['certResolver'] : null;
            $problem = match (true) {
                $wildcard => self::t(':domains: Traefik serves a wildcard certificate for it, which needs a DNS challenge. ServerOS’s proxy gets one certificate per domain over ports 80 and 443 instead. Give it a certificate of its own in Dokploy (Let’s Encrypt), then hand over again.', ['domains' => $domains]),
                $resolver === null => self::t(':domains: Traefik serves a certificate it was given, not one it gets itself. ServerOS’s proxy gets its own from Let’s Encrypt over ports 80 and 443. Switch it to Let’s Encrypt in Dokploy, then hand over again.', ['domains' => $domains]),
                ($resolvers[$resolver] ?? null) === 'dns' => self::t(':domains: Traefik gets its certificate with a DNS challenge (:resolver). ServerOS’s proxy gets its own over ports 80 and 443 instead. Switch it to Let’s Encrypt over HTTP in Dokploy, then hand over again.', ['domains' => $domains, 'resolver' => $resolver]),
                ! isset($resolvers[$resolver]) => self::t(':domains: couldn’t tell how Traefik gets its certificate (:resolver), so it can’t be shown ServerOS’s proxy would get one the same way.', ['domains' => $domains, 'resolver' => $resolver]),
                default => null,
            };
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return ['problems' => array_values(array_unique($problems)), 'dashboard' => array_values(array_unique($dashboard))];
    }

    /**
     * Whether Dokploy's redirect to HTTPS is what Dokploy writes in its file
     * settings: a redirect of the scheme to https, and nothing else. Null
     * when the answer isn't Traefik's.
     */
    private static function dokployRedirect(string $text): ?bool
    {
        $found = json_decode(trim($text), true);
        if (! is_array($found)) {
            return null;
        }
        $scheme = $found['redirectScheme'] ?? null;

        return ($found['name'] ?? null) === self::REDIRECT && is_array($scheme) && ($scheme['scheme'] ?? null) === 'https'
            && array_diff(array_keys($scheme), ['scheme', 'permanent']) === []
            && array_diff(array_keys($found), ['redirectScheme', 'status', 'usedBy', 'name', 'provider', 'type']) === [];
    }

    /**
     * Each certificate resolver in Traefik's settings, and how it gets
     * certificates: http, tls or dns.
     *
     * @return array<string, string>
     */
    private static function resolvers(string $text): array
    {
        $resolvers = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*resolver\s+([A-Za-z0-9_.-]+)(?:\s+(http|tls|dns))?\s*$/', $line, $m) !== 1) {
                continue;
            }
            $resolvers[$m[1]] ??= 'unknown';
            // A DNS challenge anywhere in it is how it gets some of its certificates.
            if (($m[2] ?? '') !== '' && $resolvers[$m[1]] !== 'dns') {
                $resolvers[$m[1]] = $m[2];
            }
        }

        return array_filter($resolvers, fn (string $how) => $how !== 'unknown');
    }

    /**
     * Each moved domain, with the Dokploy apps (by appName) it may be sent to.
     *
     * @return array<string, list<string>>
     */
    private function owners(Import $import): array
    {
        $machine = $import->machine;
        $owners = [];
        foreach ($machine === null ? [] : $this->plan($import, $machine)['targets'] as $target) {
            foreach ($target['domains'] as $domain) {
                $owners[$domain][] = $target['appName'];
            }
        }

        return $owners;
    }

    /**
     * The app a router sends its domains to, as Dokploy sets them up: an
     * app's routes (file) go to "<app>-service-<n>", whose servers are all
     * http://<app>:<port>; a Compose app's (Docker labels) to
     * "<app>-<n>-<service>", on its containers' addresses, which name
     * nothing, so the label Dokploy writes is what ties them. Anything else
     * (another app's, one an export left out, or a service of its own) isn't
     * shown to be the moved app's.
     *
     * @param  array<string, array<string>>  $backends
     * @return \Closure(array<string, mixed>): ?string
     */
    private function appOf(Import $import, array $backends): \Closure
    {
        // Every app Dokploy has here, longest name first: a service is the app whose whole name starts it ("shop-storefront-…" is
        // shop-storefront's, not shop's).
        $apps = array_values(array_unique(array_filter(array_map(fn (array $service) => $service['appName'], self::services($import->snapshot ?? [])))));
        usort($apps, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return function (array $router) use ($apps, $backends): ?string {
            $provider = strtolower((string) ($router['provider'] ?? ''));
            $service = is_string($router['service'] ?? null) ? $router['service'] : '';
            $qualified = str_contains($service, '@') ? $service : $service.'@'.$provider;
            foreach ($apps as $app) {
                $quoted = preg_quote($app, '/');
                if ($provider === 'file' && preg_match('/^'.$quoted.'-service-\d+@file$/i', $qualified) === 1) {
                    $servers = $backends[$qualified] ?? [];

                    return $servers !== [] && collect($servers)->every(fn (string $url) => strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower($app)) ? $app : null;
                }
                if (in_array($provider, ['docker', 'swarm'], true) && preg_match('/^'.$quoted.'-\d+-[a-z0-9_.-]+@'.$provider.'$/i', $qualified) === 1) {
                    return $app;
                }
            }

            return null;
        };
    }

    /**
     * ServerOS's own switch routes for this import go to the apps that take
     * the domains anyway; another import's are checked like any. Dokploy's
     * own page is on its port too. Only the ones in the file provider are
     * ServerOS's or Dokploy's own: anyone can give a container's router a
     * name like them.
     */
    private static function ownRouter(Import $import, string $name): bool
    {
        return (str_starts_with($name, "serveros-import-{$import->id}-") && str_ends_with($name, '@file'))
            || in_array($name, ['dokploy-router-app@file', 'dokploy-router-app-secure@file'], true);
    }

    /**
     * A router's literal hosts, lowercased, or null when its rule reaches
     * more than them: a branch with no host, a pattern, a negation, or a
     * path, header or method that makes it part of a domain.
     *
     * @return list<string>|null
     */
    private static function hosts(string $rule): ?array
    {
        // Strings set aside first, so a matcher's text inside one (a header's value, say) isn't read as a matcher.
        $strings = [];
        $masked = (string) preg_replace_callback('/`[^`]*`|"(?:[^"\\\\]|\\\\.)*"/', function (array $m) use (&$strings) {
            $strings[] = substr($m[0], 1, -1);

            return "\x00".(count($strings) - 1)."\x00";
        }, $rule);
        preg_match_all('/\bHost(?:SNI)?\(([^)]*)\)/', $masked, $matches);
        $hosts = [];
        foreach ($matches[1] as $list) {
            preg_match_all('/\x00(\d+)\x00/', $list, $found);
            $hosts = [...$hosts, ...array_map(fn (string $n) => strtolower($strings[(int) $n]), $found[1])];
        }
        // Every branch has to be held to its hosts: one that isn't (a path alone, a pattern, a negation) reaches other domains too.
        $loose = array_filter(explode('||', $masked), fn (string $branch) => preg_match('/\bHost(?:SNI)?\(/', $branch) !== 1);
        // And nothing but its hosts: a path, a header or a method makes it part of a domain, whose rest may be another app's.
        // PathPrefix(`/`) is all of it.
        $rest = (string) preg_replace_callback('/\bPathPrefix\(\s*\x00(\d+)\x00\s*\)/', fn (array $m) => $strings[(int) $m[1]] === '/' ? '' : $m[0], $masked);
        $rest = trim((string) preg_replace(['/\bHost(?:SNI)?\([^)]*\)/', '/\|\||&&|[()\s]/'], '', $rest));
        if ($hosts === [] || $loose !== [] || $rest !== '' || str_contains($masked, 'HostRegexp') || str_contains($masked, '!')) {
            return null;
        }

        return $hosts;
    }

    /**
     * The TLS options sets Traefik's file settings define, by name.
     *
     * @return list<string>
     */
    private static function tlsOptions(string $text): array
    {
        preg_match_all('/^\s*tlsoption\s+(\S+)\s*$/m', $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Traefik's answer, by part: "http:", "tcp:" and "udp:", each with its
     * routers, "services:", where its HTTP routers send them,
     * "middlewares:", what Dokploy's redirect to HTTPS is set to do,
     * "tlsoptions:", the TLS options its file settings define, and
     * "resolvers:", how it gets certificates.
     *
     * @return array<string, string>
     */
    private static function sections(string $output): array
    {
        $parts = preg_split('/^(http|tcp|udp|services|middlewares|tlsoptions|resolvers):\s*$/m', $output, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $sections = [];
        for ($i = 0; $i + 1 < count($parts); $i++) {
            if (in_array($parts[$i], ['http', 'tcp', 'udp', 'services', 'middlewares', 'tlsoptions', 'resolvers'], true)) {
                $sections[$parts[$i]] = $parts[++$i];
            }
        }
        // Said last, and empty when Traefik's settings have no resolvers: there all the same.
        if (preg_match('/^resolvers:\s*\z/m', $output) === 1) {
            $sections['resolvers'] ??= '';
        }

        return $sections;
    }

    /**
     * Routers in a piece of Traefik's answer, or null when it isn't one.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function json(string $text): ?array
    {
        $start = strpos($text, '[');
        $routers = $start === false ? null : json_decode(trim(substr($text, $start)), true);

        return is_array($routers) && array_is_list($routers) ? array_values(array_filter($routers, 'is_array')) : null;
    }

    /**
     * Whether a router is one Traefik serves for someone: enabled, and not
     * one of its own (its API, dashboard and certificate challenges).
     *
     * @param  array<string, mixed>  $router
     */
    private static function active(array $router): bool
    {
        return ($router['provider'] ?? '') !== 'internal' && ($router['status'] ?? 'enabled') !== 'disabled';
    }

    /**
     * Traefik's routes in an answer, as the stop compares them: up to its
     * services, whitespace aside, so the job log's lines and its own output agree.
     */
    public static function fingerprint(string $answer): string
    {
        $routes = preg_split('/^services:\s*$/m', $answer, 2)[0] ?? $answer;

        return hash('sha256', (string) preg_replace('/[ \t\r\n]+/', '', $routes));
    }

    /**
     * Asks Traefik's API, in its container, for every router it has (HTTP,
     * TCP and UDP), where its HTTP routers send them, and what Dokploy's
     * redirect to HTTPS does; then the names of
     * the TLS options sets in Dokploy's file settings (the API doesn't say
     * what a set does, and a changed "default" applies to every router that
     * names none); then its settings for how it gets certificates. Only the
     * resolvers' names and challenge types: their settings (an email, a DNS
     * provider's keys) aren't printed, and nor is acme.json, which holds the
     * certificates' keys.
     */
    public static function routersCommand(): string
    {
        return self::apiCommand(['http' => 'http/routers', 'tcp' => 'tcp/routers', 'udp' => 'udp/routers', 'services' => 'http/services'])
            // That one alone: another's settings may hold secrets (a login's hashes, a header's token). One Traefik doesn't have says {}.
            .' && echo "middlewares:" && { wget -q -T 10 -O /tmp/serveros-traefik.json "http://127.0.0.1:8080/api/http/middlewares/'.self::REDIRECT.'" && sed "s/,/, /g" /tmp/serveros-traefik.json || echo "{}"; } && echo'
            .' && echo "tlsoptions:" && { find '.self::DYNAMIC.' -type f \( -name "*.yml" -o -name "*.yaml" -o -name "*.toml" \) -exec awk \''.self::TLS_OPTIONS_AWK.'\' {} \; 2>/dev/null; true; }'
            .' && echo "resolvers:" && { awk \''.self::RESOLVERS_AWK.'\' /etc/traefik/traefik.yml 2>/dev/null; true; }';
    }

    /** Dokploy's file settings for Traefik, in its container: its routes, middlewares, and any TLS options. */
    private const DYNAMIC = '/etc/dokploy/traefik/dynamic';

    /**
     * Each TLS options set a settings file defines, as a line of its own,
     * "tlsoption <name>": in YAML, each key under "options:" under the
     * top-level "tls:"; in TOML, each [tls.options.<name>] table. Worked out
     * on the machine, as the resolvers are, since the job's log keeps no
     * line's leading spaces. Only the names: nothing a set holds.
     */
    private const TLS_OPTIONS_AWK = <<<'AWK'
        FNR == 1 { tls = 0; opts = -1; ind = -1 }
        /^[[:space:]]*\[/ { if (match($0, /^[[:space:]]*\[tls\.options\.[A-Za-z0-9_-]+/)) { n = substr($0, RSTART, RLENGTH); sub(/^.*\[tls\.options\./, "", n); print "tlsoption " n } next }
        /^[[:space:]]*(#.*)?$/ { next }
        { match($0, /^[[:space:]]*/); i = RLENGTH }
        i == 0 { tls = ($0 ~ /^tls:[[:space:]]*(#.*)?$/); opts = -1; next }
        tls && opts >= 0 && i <= opts { opts = -1 }
        tls && opts < 0 && $0 ~ /^[[:space:]]*options:[[:space:]]*(#.*)?$/ { opts = i; ind = -1; next }
        tls && opts >= 0 { if (ind < 0) ind = i; if (i == ind) { line = $0; gsub(/"/, "", line); if (match(line, /[A-Za-z0-9_.-]+:/)) print "tlsoption " substr(line, RSTART, RLENGTH - 1) } }
        AWK;

    /**
     * Each resolver in Traefik's settings as a line of its own, "resolver
     * <name>", and "resolver <name> <http|tls|dns>" for how it gets
     * certificates: worked out on the machine, since the job's log keeps
     * no line's leading spaces, and YAML's nesting is in them.
     */
    private const RESOLVERS_AWK = <<<'AWK'
        /^certificatesResolvers:/ { on = 1; next }
        on && /^[^[:space:]#]/ { on = 0 }
        on && /^[[:space:]]*[A-Za-z0-9_.-]+:[[:space:]]*$/ { match($0, /^[[:space:]]*/); if (ind == "" || RLENGTH == ind) { ind = RLENGTH; name = $1; sub(/:$/, "", name); print "resolver " name; next } }
        on && name != "" && match($0, /(http|tls|dns)Challenge/) { print "resolver " name " " substr($0, RSTART, RLENGTH - 9) }
        AWK;

    /**
     * Its routers alone, as the stop compares them: the services also say
     * whether each server is up, which can change from one moment to the
     * next without a route changing.
     */
    public static function routesCommand(): string
    {
        return self::apiCommand(['http' => 'http/routers', 'tcp' => 'tcp/routers', 'udp' => 'udp/routers']);
    }

    /**
     * Chained, so one that fails fails the whole, and Traefik isn't stopped.
     *
     * @param  array<string, string>  $parts
     */
    private static function apiCommand(array $parts): string
    {
        // A space after each comma, which keeps it JSON: the daemon masks what looks like a password in an address
        // ("://host:…@"), and compact JSON reads as one from a server's URL to the next "@file".
        return implode(' && ', array_merge(...array_map(fn (string $label, string $path) => [
            "echo \"{$label}:\"",
            "wget -q -T 10 -O /tmp/serveros-traefik.json \"http://127.0.0.1:8080/api/{$path}?per_page=10000\"",
            'sed "s/,/, /g" /tmp/serveros-traefik.json',
            'echo',
        ], array_keys($parts), $parts)));
    }

    /** Runs a command in Traefik's container. */
    private function exec(Import $import, User $user, Machine $machine, string $state, string $command, int $timeout): void
    {
        $traefik = DokploySwitch::traefik($machine);
        if ($traefik === null) {
            throw new RuntimeException(__('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to hand over.', ['machine' => $machine->name]));
        }
        $attempt = $import->handoff_attempt;
        $job = $this->queue->queue($machine, $user, 'service_exec', [
            'type' => 'service_exec',
            'service' => (string) $traefik['key'],
            'command' => $command,
            'timeout_secs' => $timeout,
        ], (string) $traefik['key'], $timeout + 60);
        if ($this->link($import, $state, $attempt, $job)) {
            $this->settle($job);
        }
    }

    /**
     * Links a job just sent to the import, only while it's still in $state
     * on the attempt that sent it, with nothing linked yet. A hand back that
     * stopped the check while the job was being sent wrote its own state and
     * attempt: it stays as that, and the job, which nothing links, moves
     * nothing when its word comes.
     */
    private function link(Import $import, string $state, ?string $attempt, DaemonJob $job): bool
    {
        $linked = Import::query()->whereKey($import->id)->where('handoff_state', $state)->whereNull('handoff_job_id')
            ->where(fn ($q) => $attempt === null ? $q->whereNull('handoff_attempt') : $q->where('handoff_attempt', $attempt))
            ->update(['handoff_job_id' => $job->id, 'updated_at' => now()]);
        $import->refresh();

        return $linked === 1;
    }

    /**
     * Moves the import to $to in one statement, when it's in one of $from (or
     * has had no handoff, when $none, or is stuck where it is, when $stale).
     * False when another request got there first.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $set  more to write in the same statement
     */
    private function claim(Import $import, array $from, string $to, bool $stale, bool $none = false, ?\Closure $also = null, array $set = []): bool
    {
        $state = $import->handoff_state;
        $job = $import->handoff_job_id;
        $seen = $import->updated_at;
        $claimed = Import::query()->whereKey($import->id)
            ->when($also !== null, fn ($q) => $q->where($also))
            ->where(function ($q) use ($from, $stale, $state, $job, $seen, $none) {
                $q->whereIn('handoff_state', $from);
                if ($none) {
                    $q->orWhereNull('handoff_state');
                }
                if ($stale && $state !== null && $seen !== null) {
                    $q->orWhere(fn ($q) => $q->where('handoff_state', $state)->where('updated_at', $seen)
                        ->where(fn ($q) => $job === null ? $q->whereNull('handoff_job_id') : $q->where('handoff_job_id', $job)));
                }
            })
            ->update([
                ...$set,
                'handoff_state' => $to, 'handoff_job_id' => null, 'handoff_attempt' => self::attempt(), 'updated_at' => now(),
                // Stuck once Traefik may have stopped: it counts as handed over until it has the ports back.
                ...($stale && in_array($state, ['freeing', 'routing', 'verifying', 'restoring'], true) && $import->handed_at === null ? ['handed_at' => now()] : []),
            ]);
        $import->refresh();
        // A check stopped before anything changed: Traefik, if it took it over to ask it, is let go of.
        if ($claimed === 1 && $to === 'restored') {
            $this->letGo($import);
        }

        return $claimed === 1;
    }

    /**
     * Writes what a job said, only while the import still waits on that job
     * in $from (or on none, for a step of its own).
     *
     * @param  array<string, mixed>  $set
     */
    private function record(Import $import, ?DaemonJob $job, string $from, array $set): bool
    {
        $recorded = Import::query()->whereKey($import->id)->where('handoff_state', $from)
            ->where(fn ($q) => $job === null ? $q : $q->where('handoff_job_id', $job->id))
            ->update([...$set, 'updated_at' => now()]);
        $import->refresh();
        if ($recorded === 1 && in_array($set['handoff_state'] ?? null, ['failed', 'restored'], true)) {
            $this->letGo($import);
        }

        return $recorded === 1;
    }

    /** Whether a handoff said to be underway is stuck: its jobs are over without word, or gone. One waiting for its machine isn't. */
    public function stale(Import $import): bool
    {
        if (! in_array($import->handoff_state, self::BUSY, true) || $import->handoff_state === 'awaiting') {
            return false;
        }
        $routing = $import->handoff_state === 'routing';
        $ids = $routing
            ? $import->items()->whereIn('handoff_state', ['guarding', 'locking', 'routing'])->whereNotNull('handoff_job_id')->pluck('handoff_job_id')->all()
            : array_filter([$import->handoff_job_id]);
        // Quiet since it last moved on: each app's job sent touches the import, and a job that just finished counts until
        // what follows it is sent. Between two apps (one done, the next being sent, or waiting its turn) no job runs.
        $linked = $routing ? $import->items()->whereNotNull('handoff_job_id')->pluck('handoff_job_id')->all() : $ids;
        $heard = DaemonJob::query()->whereKey($linked)->max('updated_at');
        $last = collect([$import->updated_at, is_string($heard) ? Carbon::parse($heard) : null])->filter()->max();
        $longAgo = $last === null || $last->lt(now()->subMinutes(5));
        if ($ids === []) {
            return $longAgo;
        }
        $jobs = DaemonJob::query()->whereKey($ids)->get();
        // A restore has a deadline of its own, minutes rather than a deploy's half an hour: Traefik may be stopped meanwhile.
        $lost = fn (DaemonJob $job) => $this->lost($import, $job) || ($import->handoff_state === 'restoring' && $this->stepLost($job));

        // One the machine never answered, quiet for longer than its whole time, isn't running either; nor is one it lost.
        if ($jobs->contains(fn (DaemonJob $job) => ($job->isActive() && ! $job->isStale() && ! $lost($job))
            || ($job->state === 'cancelled' && $job->updated_at?->gt(now()->subSeconds(self::TIMEOUT))))) {
            return false;
        }

        // A lost job is known for one at once, without waiting for the handoff to go quiet.
        return $longAgo || $jobs->contains($lost);
    }

    /**
     * Whether the machine lost a job: sent before it last said hello, with
     * no word since, a while after. A daemon that restarts says straight
     * away how each job it had ended, and a step still running logs every
     * few seconds; a machine that rebooted before a job reached it never
     * says anything of it.
     */
    private function lost(Import $import, DaemonJob $job): bool
    {
        $hello = $import->machine?->connected_at;

        return $job->isActive() && ! $job->held && $hello !== null && $job->updated_at !== null
            && $job->updated_at->lt($hello) && $hello->lt(now()->subSeconds(self::LOST_AFTER));
    }

    /**
     * Whether a step has gone without word for longer than it may take: its
     * own time (its deploy's health check waits that long), and a few
     * minutes to pull the image and start it. Not while a step sent before
     * it, which it waits for on the machine, is still within its own time.
     */
    private function stepLost(DaemonJob $job): bool
    {
        $quiet = fn (DaemonJob $step) => $step->updated_at !== null
            && $step->updated_at->lt(now()->subSeconds((int) ($step->command['job']['health']['start_period_secs'] ?? max(self::STEP_SECONDS)) + self::STEP_GRACE));
        if (! $job->isActive() || $job->held || $job->trigger !== self::STEP_TRIGGER || ! $quiet($job)) {
            return false;
        }

        return ! DaemonJob::query()->where('machine_id', $job->machine_id)->where('kind', 'deploy')->where('service', $job->service)
            ->whereIn('state', ['queued', 'running'])->whereKeyNot($job->id)->where('created_at', '<=', $job->created_at)->get()
            ->contains(fn (DaemonJob $before) => ! $quiet($before));
    }

    /** A job the machine finished before anything was linked to it. */
    private function settle(DaemonJob $job): void
    {
        $job->refresh();
        if (! $job->isActive()) {
            $this->jobFinished($job);
        }
    }

    private static function why(DaemonJob $job): string
    {
        $message = is_string($job->error['message'] ?? null) ? $job->error['message'] : null;
        // A step of the handoff's own says why it stopped in its last lines, plainer than how its container exited. The daemon
        // gives each line its container's name.
        $said = array_values(array_filter(self::lines($job), fn (string $line) => $line !== self::SETTLED));
        if ($said !== [] && $job->trigger === self::STEP_TRIGGER) {
            return implode("\n", array_slice($said, -3));
        }

        return $message ?? (implode("\n", array_slice(ServiceView::output($job), -6)) ?: __('it stopped (:state).', ['state' => $job->state]));
    }

    /**
     * The lines a step's container printed last, without the container's
     * name the daemon puts before each.
     *
     * @return list<string>
     */
    private static function lines(DaemonJob $job): array
    {
        return array_values(array_filter(array_map(
            fn ($line) => is_string($line) ? trim((string) preg_replace('/^\S*dokploy-handoff-\d+\S*:\s/', '', $line)) : '',
            (array) ($job->error['output_tail'] ?? []),
        )));
    }

    /** Whether a step's container printed this line. */
    private static function said(DaemonJob $job, string $line): bool
    {
        return in_array($line, self::lines($job), true);
    }

    /**
     * Tells the workspace, once, when the watchdog's last try at a hand back
     * didn't finish either: nothing tries again by itself after it, and
     * Dokploy's Traefik may not have the ports.
     */
    private function gaveUp(Import $import): void
    {
        $machine = $import->machine;
        // Only the watchdog's tries count up to it, and it only tries on a machine that's there.
        if (self::facts($import)['restores'] < count(self::RETRY_AFTER) || $machine === null) {
            return;
        }
        $workspace = $import->workspace;
        rescue(fn () => app(MonitorAlerts::class)->notify($workspace, 'import.handoff_failed',
            self::t('Dokploy’s Traefik may not have ports 80 and 443 on :machine', ['machine' => $machine->name]), [
                self::t('ServerOS tried :tries times to hand the ports back for the import from :import, and has stopped trying by itself.', ['tries' => (string) count(self::RETRY_AFTER), 'import' => $import->label]),
                self::t('Check the sites still answer. Then open the import and Hand back to try again, or start Dokploy’s Traefik container on the machine.'),
            ], $workspace->url("/imports/{$import->id}"), true, self::t('Open the import'),
            ['machine' => ['id' => $machine->id, 'name' => $machine->name], 'import' => $import->id]));
    }

    /**
     * Why a hand back didn't finish, and, when trying again won't help or
     * the watchdog has tried as often as it does, that it stops trying by
     * itself.
     */
    private static function failedNote(Import $import, string $note, bool $settled): string
    {
        return match (true) {
            $settled => $note."\n".self::t('Something still serves the ports, so ServerOS doesn’t try again by itself. Hand back to try again.'),
            self::facts($import)['restores'] >= count(self::RETRY_AFTER) => $note."\n".self::t('ServerOS tried :tries times by itself, and has stopped. Hand back to try again.', ['tries' => (string) count(self::RETRY_AFTER)]),
            default => $note,
        };
    }

    /**
     * What the handoff noted when it began: how Traefik restarts, and
     * Dokploy's own page's domains. Then, once a hand back didn't finish,
     * how often the watchdog has tried again, and whether the last try said
     * something serves the ports all the same. And the take-over of Traefik
     * it sent to ask it, until that's over (tookOver()).
     *
     * @return array{restart: string, dashboard: list<string>, restores: int, settled: bool, adopt: string|null}
     */
    private static function facts(Import $import): array
    {
        $facts = is_array($import->handoff_facts) ? $import->handoff_facts : [];
        $restart = is_string($facts['restart'] ?? null) && preg_match(self::RESTART, $facts['restart']) === 1 ? $facts['restart'] : 'always';

        return [
            'restart' => $restart,
            'dashboard' => array_values(array_filter((array) ($facts['dashboard'] ?? []), 'is_string')),
            'restores' => is_int($facts['restores'] ?? null) ? $facts['restores'] : 0,
            'settled' => ($facts['settled'] ?? false) === true,
            'adopt' => is_string($facts['adopt'] ?? null) ? $facts['adopt'] : null,
        ];
    }

    /**
     * Facts as they're written: a take-over of Traefik only while there's one.
     *
     * @param  array<string, mixed>  $facts
     */
    private static function encodeFacts(array $facts): string
    {
        if (($facts['adopt'] ?? null) === null) {
            unset($facts['adopt']);
        }

        return (string) json_encode($facts);
    }

    /**
     * Dokploy's own page's domain, when the import was read from it there:
     * it's served by Traefik too.
     */
    private static function dashboardDomain(Import $import): ?string
    {
        if ($import->source !== 'api') {
            return null;
        }
        $url = parse_url($import->label);
        $host = is_array($url) && is_string($url['host'] ?? null) ? strtolower($url['host']) : null;
        if ($host === null || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || ! in_array($url['port'] ?? null, [null, 80, 443], true)) {
            return null;
        }

        return $host;
    }

    private static function dashboardWarning(Machine $machine, string $domain): string
    {
        return self::t('Dokploy’s own page at :domain goes offline with its Traefik. Reach it at http://:address:3000 while ServerOS’s proxy has the ports.', ['domain' => $domain, 'address' => self::address($machine)]);
    }

    /** Where the machine is reached, as a URL's host, for Dokploy's dashboard on its port 3000: an IPv6 address in brackets. */
    private static function address(Machine $machine): string
    {
        $address = $machine->ip_address ?: $machine->name;

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$address}]" : $address;
    }

    /**
     * A translated line, as a string.
     *
     * @param  array<string, string>  $replace
     */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }

    /**
     * Where an app behind basic auth waits for its login. Not guessable, since
     * until the login lands the app answers there without one; kept on the
     * item, so it's the same each time.
     */
    private function placeholder(ImportItem $item): string
    {
        $label = trim(substr((string) preg_replace('/[^a-z0-9-]/', '-', strtolower((string) $item->service)), 0, 40), '-') ?: 'app';
        ImportItem::query()->whereKey($item->id)->whereNull('handoff_host')
            ->update(['handoff_host' => $label.'-'.bin2hex(random_bytes(8)).'.'.self::PLACEHOLDER]);

        return (string) $item->refresh()->handoff_host;
    }

    /**
     * Who the panel carries a handoff on, or hands back, as by itself:
     * whoever sent its last step, or else whoever made the import, while
     * they may still hand the ports over in its workspace (managing its
     * settings and its machines). Otherwise the workspace's owner, so
     * someone who left, or lost that, doesn't leave Traefik stopped.
     */
    private static function runner(Import $import, ?User $user = null): ?User
    {
        $workspace = $import->workspace;
        foreach ([$user, $import->user] as $candidate) {
            if ($candidate !== null && $workspace->allows($candidate, WorkspacePermission::ManageSettings)
                && $workspace->allows($candidate, WorkspacePermission::ManageMachines)) {
                return $candidate;
            }
        }

        return $workspace->owner;
    }

    /** A new handoff attempt's token. */
    private static function attempt(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function machine(Import $import): Machine
    {
        $machine = $import->machine;
        if ($machine === null) {
            throw new RuntimeException(__('Choose the machine to move it to first.'));
        }
        // Still the workspace's, and able to take work, before anything is sent to it.
        DokployMove::assertOwnMachine($import, $machine);
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
        }
        if (! DaemonJobQueue::canExecEnv($machine) || ! DaemonJobQueue::canDeployBuild($machine) || ! DaemonJobQueue::canSetSiteOptions($machine)) {
            throw new RuntimeException(__(':machine’s daemon is too old to hand the ports over. It updates itself, or run “sudo serverosd update” on the machine.', ['machine' => $machine->name]));
        }

        return $machine;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, Service>
     */
    private static function services(array $snapshot): array
    {
        $services = [];
        foreach ((array) ($snapshot['projects'] ?? []) as $project) {
            foreach ((array) ($project['environments'] ?? []) as $environment) {
                foreach ((array) ($environment['services'] ?? []) as $service) {
                    $services["{$service['kind']}:{$service['id']}"] = $service;
                }
            }
        }

        return $services;
    }
}
