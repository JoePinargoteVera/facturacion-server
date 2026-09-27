<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\BusinessNotificationService;
use App\Services\BusinessPolicyService;
use Illuminate\Database\Eloquent\Collection;

function notificationUserWithPermissions(array $permissionNames, bool $admin = false): User
{
    $role = new Role(['name' => $admin ? 'Admin' : 'Operador', 'active' => true]);
    $role->setRelation('permissions', new Collection(array_map(
        fn (string $name) => new Permission(['name' => $name, 'active' => true]),
        $permissionNames,
    )));
    $user = new User(['name' => 'Prueba', 'email' => 'prueba@example.test', 'active' => true]);
    $user->setRelation('roles', new Collection([$role]));

    return $user;
}

it('dirige los avisos a quienes tienen el permiso del evento', function (): void {
    $service = new BusinessNotificationService(app(BusinessPolicyService::class));

    expect($service->allowedEvents(notificationUserWithPermissions(['inventory.read'])))
        ->toBe(['low_stock', 'lot_expiring'])
        ->and($service->allowedEvents(notificationUserWithPermissions(['products.update_price'])))
        ->toBe(['price_suggestion'])
        ->and($service->allowedEvents(notificationUserWithPermissions([])))
        ->toBe([])
        ->and($service->allowedEvents(notificationUserWithPermissions([], true)))
        ->toBe(['price_suggestion', 'price_changed', 'low_stock', 'lot_expiring']);
});
