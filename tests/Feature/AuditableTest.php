<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('registra auditoria en create update y delete', function () {
    $company = Company::factory()->create([
        'address' => 'Direccion inicial',
    ]);

    $company->update([
        'address' => 'Direccion actualizada',
    ]);

    $company->delete();

    $logs = AuditLog::query()
        ->where('table_name', 'companies')
        ->where('record_id', $company->id)
        ->orderBy('created_at')
        ->get();

    expect($logs)->toHaveCount(3);
    expect($logs->pluck('action')->all())->toBe(['created', 'updated', 'deleted']);
    expect($logs->every(fn (AuditLog $log) => filled($log->id)))->toBeTrue();
});

it('no registra auditoria cuando solo cambia updated_at', function () {
    $company = Company::factory()->create();

    $initialCount = AuditLog::query()
        ->where('table_name', 'companies')
        ->where('record_id', $company->id)
        ->count();

    $company->touch();

    $finalCount = AuditLog::query()
        ->where('table_name', 'companies')
        ->where('record_id', $company->id)
        ->count();

    expect($initialCount)->toBe(1);
    expect($finalCount)->toBe(1);
});

it('resuelve el nombre del usuario responsable de un evento', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id, 'name' => 'Responsable Auditoría']);
    $log = AuditLog::query()->create([
        'user_id' => $user->id,
        'action' => 'updated',
        'table_name' => 'companies',
        'record_id' => $company->id,
        'old_data' => ['name' => 'Anterior'],
        'new_data' => ['name' => 'Actual'],
    ]);

    expect($log->load('user')->user?->name)->toBe('Responsable Auditoría');
});
