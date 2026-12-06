<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('netbird_peers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->nullable()->constrained()->nullOnDelete();
            $table->string('peer_id', 64);
            $table->string('name', 255);
            $table->string('hostname', 255);
            $table->string('ip', 45)->nullable();
            $table->string('ipv6', 45)->nullable();
            $table->string('dns_label', 255)->nullable();
            $table->string('os', 40)->nullable();
            $table->string('version', 80)->nullable();
            $table->json('groups')->nullable();
            $table->string('connection_ip', 45)->nullable();
            $table->boolean('connected')->nullable();
            $table->string('linked_by', 20)->nullable();
            $table->timestamp('created_at_peer')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['integration_id', 'peer_id']);
            $table->index('machine_id');
        });

        Schema::create('netbird_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('state', 20)->default('running');
            $table->string('step', 20);
            $table->boolean('manual')->default(false);
            $table->string('hostname', 63);
            $table->string('peer_id', 64)->nullable();
            $table->string('key_id', 64)->nullable();
            $table->timestamp('key_expires_at')->nullable();
            $table->uuid('job_id')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('checks')->default(0);
            $table->timestamp('step_started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('machine_id');
            $table->index(['integration_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('netbird_changes');
        Schema::dropIfExists('netbird_peers');
    }
};
