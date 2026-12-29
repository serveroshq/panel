<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_status_pages', function (Blueprint $table): void {
            $table->json('machine_groups')->nullable();
            $table->string('new_machines', 16)->default('machine');
            $table->json('layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_status_pages', function (Blueprint $table): void {
            $table->dropColumn(['machine_groups', 'new_machines', 'layout']);
        });
    }
};
