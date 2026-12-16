<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last few emails the panel couldn't send, so a self-hoster can see why without reading the logs.
        Schema::create('mail_failures', function (Blueprint $table) {
            $table->id();
            $table->string('mailer', 40);
            $table->text('error');
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_failures');
    }
};
