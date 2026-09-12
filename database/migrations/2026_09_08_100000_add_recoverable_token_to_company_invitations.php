<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_invitations', function (Blueprint $table): void {
            $table->text('invitation_token')->nullable()->after('token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('company_invitations', function (Blueprint $table): void {
            $table->dropColumn('invitation_token');
        });
    }
};
