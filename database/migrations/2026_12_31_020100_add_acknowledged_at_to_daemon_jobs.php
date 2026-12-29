<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daemon_jobs', function (Blueprint $table): void {
            $table->timestamp('acknowledged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('daemon_jobs', function (Blueprint $table): void {
            $table->dropColumn('acknowledged_at');
        });
    }
};
