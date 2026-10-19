<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_settings', function (Blueprint $table): void {
            $table->uuid('company_id')->primary();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
        });

        Schema::create('festivities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->index(['company_id', 'starts_on', 'ends_on']);
        });

        Schema::create('promotions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('active')->default(false);
            $table->string('scope'); // all, product, category
            $table->uuid('product_id')->nullable();
            $table->uuid('category_id')->nullable();
            $table->uuid('festivity_id')->nullable();
            $table->string('kind'); // percent, fixed, bundle, loyalty
            $table->decimal('value', 12, 2)->default(0);
            $table->unsignedInteger('buy_quantity')->nullable();
            $table->unsignedInteger('get_quantity')->nullable();
            $table->unsignedInteger('required_purchases')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->json('weekdays')->nullable();
            $table->time('time_from')->nullable();
            $table->time('time_to')->nullable();
            $table->unsignedInteger('priority')->default(0);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('category_id')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('festivity_id')->references('id')->on('festivities')->nullOnDelete();
            $table->index(['company_id', 'active', 'starts_at', 'ends_at']);
        });

        foreach (['promotions.read', 'promotions.manage'] as $name) {
            $permission = DB::table('permissions')->where('name', $name)->first();
            $permissionId = $permission?->id ?? (string) Str::uuid();
            if (! $permission) {
                DB::table('permissions')->insert(['id' => $permissionId, 'name' => $name,
                    'description' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (DB::table('roles')->whereRaw('LOWER(name) = ?', ['admin'])->pluck('id') as $roleId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('festivities');
        Schema::dropIfExists('promotion_settings');
    }
};
