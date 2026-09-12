<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_invitations', function (Blueprint $table): void {
            $table->timestamp('sent_at')->nullable()->after('expires_at');
        });

        DB::table('company_invitations')->whereNull('sent_at')->update(['sent_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('company_invitations', function (Blueprint $table): void {
            $table->dropColumn('sent_at');
        });
    }
};
