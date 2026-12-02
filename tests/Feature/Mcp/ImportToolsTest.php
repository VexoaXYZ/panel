<?php

use App\Mcp\Scopes;
use App\Mcp\Tools\Import\ImportFromDokploy;
use App\Mcp\Tools\ImportTools;
use App\Models\Activity;
use App\Models\Import;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('mcp.groups', [ImportTools::class]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['203.0.113.20'];
        }
    });
});

test('an agent reads Dokploy through its API and sees what would move, without secrets', function () {
    Http::fake([
        'dokploy.example.com/api/project.all*' => Http::response([[
            'projectId' => 'prj_blog', 'name' => 'Blog',
            'environments' => [['environmentId' => 'env_prod', 'name' => 'production', 'applications' => [], 'compose' => [],
                'mariadb' => [['mariadbId' => 'mdb_1', 'name' => 'Blog DB']], 'postgres' => [], 'mysql' => [], 'mongo' => [], 'redis' => [], 'libsql' => []]],
        ]]),
        'dokploy.example.com/api/mariadb.one*' => Http::response([
            'mariadbId' => 'mdb_1', 'name' => 'Blog DB', 'appName' => 'blog-db-x1y2z3', 'databaseName' => 'blog', 'databaseUser' => 'blog',
            'databasePassword' => 'mariadb-secret', 'databaseRootPassword' => 'root-secret', 'dockerImage' => 'mariadb:11', 'mounts' => [],
        ]),
        'dokploy.example.com/api/*' => Http::response(['message' => 'Not found'], 404),
    ]);
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $key = mcpKey($workspace);

    $started = mcpCall($workspace, $key, 'import_from_dokploy', ['url' => 'https://dokploy.example.com/', 'api_key' => 'dk_1', 'machine' => 'web-1']);
    expect($started['error'])->toBeFalse()
        ->and($started['data']['import'])->toMatchArray(['label' => 'https://dokploy.example.com', 'source' => 'api', 'machine' => $machine->id])
        ->and($started['data']['url'])->toEndWith('/imports/'.Import::query()->sole()->id);

    $read = mcpCall($workspace, $key, 'get_import', ['import' => Import::query()->sole()->id]);
    expect($read['data']['import']['status'])->toBe('ready')
        ->and($read['data']['preview']['rows'])->toHaveCount(1)
        ->and($read['data']['preview']['rows'][0])->toMatchArray(['name' => 'Blog DB', 'type' => 'MariaDB', 'target' => 'blog-db', 'state' => 'ready'])
        ->and($read['text'])->not->toContain('mariadb-secret')->not->toContain('root-secret')->not->toContain('dk_1');

    $recent = mcpCall($workspace, $key, 'get_import');
    expect($recent['data']['imports'])->toHaveCount(1);

    expect(Activity::query()->sole())->action->toBe('import.create')->subject->toBe('https://dokploy.example.com')
        ->and(Activity::query()->sole()->meta)->toMatchArray(['via' => 'mcp', 'source' => 'api']);

    // The same tools answer the REST API.
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withToken($apiKey)->getJson('/api/v1/imports/'.Import::query()->sole()->id)->assertOk()
        ->assertJsonPath('data.import.status', 'ready')
        ->assertJsonPath('data.preview.rows.0.target', 'blog-db');
});

test('importing takes a key that may change things and an admin, and stays in its workspace', function () {
    $workspace = Workspace::factory()->create();

    $readOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ]), 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'k']);
    expect($readOnly['error'])->toBeTrue();

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $asMember = mcpCall($workspace, mcpKey($workspace, $member), 'get_import');
    expect($asMember['error'])->toBeTrue();

    $other = Workspace::factory()->create();
    $theirs = Import::query()->forceCreate(['workspace_id' => $other->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);
    $missing = mcpCall($workspace, mcpKey($workspace), 'get_import', ['import' => $theirs->id]);
    expect($missing['error'])->toBeTrue()->and($missing['text'])->toContain("No import #{$theirs->id} in this workspace");

    $bad = mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['url' => 'ftp://nope', 'api_key' => 'k']);
    expect($bad['error'])->toBeTrue()->and(Import::query()->where('workspace_id', $workspace->id)->count())->toBe(0);
});

test('the import tool says it calls outside, and an agent can’t start a second read while one runs', function () {
    expect(app(ImportFromDokploy::class)->openWorld())->toBeTrue();

    $workspace = Workspace::factory()->create();
    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READING]);
    $second = mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'k']);
    expect($second['error'])->toBeTrue()
        ->and($second['text'])->toContain('An import is still being read.')
        ->and(Import::query()->count())->toBe(1);
});

test('an agent reads an import again with a new key, from the address it was read from', function () {
    $answers = fn (string $name) => [
        'dokploy.example.com/api/project.all*' => Http::response([[
            'projectId' => 'prj_blog', 'name' => 'Blog',
            'environments' => [['environmentId' => 'env_prod', 'name' => 'production', 'applications' => [], 'compose' => [],
                'mariadb' => [['mariadbId' => 'mdb_1', 'name' => $name]], 'postgres' => [], 'mysql' => [], 'mongo' => [], 'redis' => [], 'libsql' => []]],
        ]]),
        'dokploy.example.com/api/mariadb.one*' => Http::response(['mariadbId' => 'mdb_1', 'name' => $name, 'appName' => 'blog-db-x1y2z3', 'databaseName' => 'blog', 'databaseRootPassword' => 'root-secret', 'dockerImage' => 'mariadb:11', 'mounts' => []]),
        'dokploy.example.com/api/*' => Http::response(['message' => 'Not found'], 404),
    ];
    Http::fake($answers('Blog DB'));
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace);
    $import = Import::query()->find(mcpCall($workspace, $key, 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'dk_1'])['data']['import']['id']);

    Http::swap(new Factory);
    Http::fake($answers('Blog database'));
    $again = mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2']);
    expect($again['error'])->toBeFalse()
        ->and($again['data']['import'])->toMatchArray(['id' => $import->id, 'status' => 'ready'])
        ->and(Import::query()->count())->toBe(1)
        ->and(mcpCall($workspace, $key, 'get_import', ['import' => $import->id])['data']['preview']['rows'][0]['name'])->toBe('Blog database');
    Http::assertSent(fn ($request) => $request->header('x-api-key') === ['dk_2'] && str_starts_with($request->url(), 'https://dokploy.example.com/'));

    // One read from an export reads again from a new export, on the page.
    $file = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'file', 'label' => 'shop.dokploy', 'status' => Import::READY]);
    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $file->id, 'api_key' => 'dk_2'])['text'])->toContain('read from an export file');
    // Another workspace's import isn't found.
    $other = Workspace::factory()->create();
    expect(mcpCall($other, mcpKey($other), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2'])['text'])->toContain("No import #{$import->id} in this workspace");
});

test('an agent reads an import again only from its own address, and not while a read runs', function () {
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);

    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2', 'url' => 'https://elsewhere.example.com'])['error'])->toBeTrue();

    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://other.example.com', 'status' => Import::READING]);
    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2'])['text'])->toContain('An import is still being read')
        ->and($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull();
});
