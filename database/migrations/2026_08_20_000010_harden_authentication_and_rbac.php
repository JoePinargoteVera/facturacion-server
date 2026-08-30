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
        Schema::table('roles', function (Blueprint $table): void {
            $table->uuid('company_id')->nullable();
            $table->boolean('is_system')->default(false);
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->index(['company_id', 'active']);
        });

        DB::table('roles')->update(['is_system' => true]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_name_unique');
            DB::statement('CREATE UNIQUE INDEX roles_system_name_unique ON roles (lower(name)) WHERE company_id IS NULL');
            DB::statement('CREATE UNIQUE INDEX roles_tenant_name_unique ON roles (company_id, lower(name)) WHERE company_id IS NOT NULL');
        } else {
            Schema::table('roles', fn (Blueprint $table) => $table->dropUnique('roles_name_unique'));
            DB::statement('CREATE UNIQUE INDEX roles_system_name_unique ON roles (lower(name)) WHERE company_id IS NULL');
            DB::statement('CREATE UNIQUE INDEX roles_tenant_name_unique ON roles (company_id, lower(name)) WHERE company_id IS NOT NULL');
        }

        Schema::create('company_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('role_id');
            $table->uuid('invited_by')->nullable();
            $table->string('email');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->uuid('accepted_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            $table->foreign('invited_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('accepted_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['company_id', 'email', 'expires_at'], 'company_invitations_lookup_idx');
        });

        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->uuid('family_id')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->uuid('replaced_by_id')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('compromised_at')->nullable();
            $table->unique('token');
            $table->index(['family_id', 'revoked']);
            $table->index(['user_id', 'expires_at']);
            $table->foreign('parent_id')->references('id')->on('refresh_tokens')->nullOnDelete();
            $table->foreign('replaced_by_id')->references('id')->on('refresh_tokens')->nullOnDelete();
        });

        DB::statement('UPDATE refresh_tokens SET family_id = id WHERE family_id IS NULL');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE refresh_tokens ALTER COLUMN family_id SET NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->dropForeign(['parent_id']);
            $table->dropForeign(['replaced_by_id']);
            $table->dropUnique(['token']);
            $table->dropIndex(['family_id', 'revoked']);
            $table->dropIndex(['user_id', 'expires_at']);
            $table->dropColumn(['family_id', 'parent_id', 'replaced_by_id', 'last_used_at', 'compromised_at']);
        });

        Schema::dropIfExists('company_invitations');
        DB::statement('DROP INDEX IF EXISTS roles_system_name_unique');
        DB::statement('DROP INDEX IF EXISTS roles_tenant_name_unique');
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropForeign(['company_id']);
            $table->dropIndex(['company_id', 'active']);
            $table->dropColumn(['company_id', 'is_system']);
            $table->unique('name');
        });
    }
};
