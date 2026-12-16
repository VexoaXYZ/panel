<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->string('key', 160);
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained('project_environments')->nullOnDelete();
            $table->foreignId('project_node_id')->nullable()->constrained('project_nodes')->nullOnDelete();
            $table->string('service', 63)->nullable();
            $table->string('daemon_job_id', 36)->nullable()->index();
            $table->string('state', 16);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['import_id', 'key']);
        });

        Schema::table('imports', function (Blueprint $table) {
            $table->timestamp('moved_at')->nullable()->after('read_at');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn('moved_at');
        });
        Schema::dropIfExists('import_items');
    }
};
