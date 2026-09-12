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
        Schema::table('customer_portal_accounts', function (Blueprint $table): void {
            $table->foreignUuid('partner_id')->nullable()->after('id')->unique()
                ->constrained('partners')->restrictOnDelete();
        });

        DB::table('customer_portal_accounts')->orderBy('id')->each(function (object $account): void {
            $matches = DB::table('partners')
                ->where('active', true)
                ->where('identification', $account->identification)
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $account->email))])
                ->limit(2)
                ->pluck('id');

            if ($matches->count() === 1) {
                DB::table('customer_portal_accounts')->where('id', $account->id)
                    ->update(['partner_id' => $matches->first()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_portal_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('partner_id');
        });
    }
};
