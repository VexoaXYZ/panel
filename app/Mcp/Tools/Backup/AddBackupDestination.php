<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\BackupDestination;
use App\Support\Backups\BackupDestinations;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AddBackupDestination extends Tool
{
    public function __construct(private readonly BackupDestinations $destinations) {}

    public function name(): string
    {
        return 'add_backup_destination';
    }

    public function title(): string
    {
        return 'Add a backup destination';
    }

    public function description(): string
    {
        return 'Adds a place for this workspace’s backups to go, as the Backups page’s Add destination does. '
            .'type s3: an S3-compatible bucket (AWS, R2, B2, Tigris, MinIO). Give endpoint (the host, like s3.eu-west-2.amazonaws.com), region (auto for R2), bucket, access_key and secret_key; path_style for MinIO and other hosts that want the bucket in the path; prefix for a folder in the bucket. ServerOS uploads a small test file first and only adds the bucket if that works, saying why when it doesn’t. '
            .'type machine: another of the workspace’s machines takes the backups over SFTP. Give machine; it must be online. It starts as setting_up and is ready once the machine has set up the receiver: list_backup_destinations shows its status. '
            .'type is taken from what you give when left out. The secret key is never shown again, and the access key only by its last 4 characters. Then point machines at it with update_backup_settings.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'type' => Schema::string('s3 for a bucket, machine for another machine.', BackupDestination::TYPES),
            'name' => Schema::string('What to call it, like “R2 worlds”.', maxLength: 60),
            'endpoint' => Schema::string('type s3: the storage host, like s3.eu-west-2.amazonaws.com or <account>.r2.cloudflarestorage.com.', maxLength: 253),
            'region' => Schema::string('type s3: the bucket’s region, like eu-west-2. auto for R2.', maxLength: 64),
            'bucket' => Schema::string('type s3: the bucket’s name.', maxLength: 63),
            'access_key' => Schema::string('type s3: the access key id.', maxLength: 200),
            'secret_key' => Schema::string('type s3: the secret access key. Write-only: it’s never shown again.', maxLength: 200),
            'path_style' => Schema::boolean('type s3: put the bucket in the path (MinIO and some others) instead of the host. Default false.'),
            'prefix' => Schema::string('type s3: a folder in the bucket to keep backups under, like serveros.', maxLength: 200),
            'machine' => Schema::machine('type machine: the machine that takes the backups, by id or name (list_machines shows them).'),
        ], ['name']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $type = $this->validate($arguments, [
            'type' => ['nullable', 'string', Rule::in(BackupDestination::TYPES)],
            'machine' => ['nullable', 'max:120', BackupView::reference()],
        ])['type'] ?? (isset($arguments['machine']) ? 'machine' : 's3');
        BackupView::throttle($context, 'That’s a lot of destinations added in a minute.');

        try {
            if ($type === 's3') {
                $destination = $this->destinations->addS3($context->workspace, $arguments);
            } else {
                $name = $this->validate($arguments, ['name' => ['required', 'string', 'max:60']])['name'];
                if (! isset($arguments['machine'])) {
                    throw new ToolError('Say which machine takes the backups: its id or name.');
                }
                $destination = $this->destinations->addMachine($context->workspace, $name, $context->machine($arguments['machine']), $context->user);
            }
        } catch (ValidationException $e) {
            throw self::refusal($e);
        }

        $context->record('backup_destination.add', $destination->name, meta: ['type' => $type]);
        $destination->refresh()->load('machine');

        return [
            'destination' => BackupView::destination($destination, $context->workspace->machines()->get()),
            'note' => $type === 's3'
                ? "Added {$destination->name}. A test upload went through. Point machines at it with update_backup_settings."
                : ($destination->status === 'failed'
                    ? "Added {$destination->name}, but setting it up failed: {$destination->status_message}"
                    : "Setting up {$destination->name} to take backups. list_backup_destinations shows when it’s ready."),
        ];
    }

    /** A bucket or machine that turned us down is the answer, not bad arguments. */
    public static function refusal(ValidationException $e): ToolError
    {
        $errors = $e->errors();
        foreach (['probe', 'machine_id'] as $key) {
            if (isset($errors[$key][0])) {
                return new ToolError($errors[$key][0]);
            }
        }

        return new ToolError('Invalid arguments: '.implode(' ', Arr::flatten($errors)));
    }
}
