<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_policies', function (Blueprint $table): void {
            $table->boolean('error_reports')->default(true)->after('security_watch');
        });
    }

    public function down(): void
    {
        Schema::table('machine_policies', function (Blueprint $table): void {
            $table->dropColumn('error_reports');
        });
    }
};
