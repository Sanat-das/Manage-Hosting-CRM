<?php

use App\Http\Controllers\Admin\ProvisioningEventController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Provisioning engine — admin web routes (Session 3B.5)
|--------------------------------------------------------------------------
| Wrapped in the standard admin group (web + auth + admin role) so these
| resources are NOT publicly reachable. Routes live under /admin with the
| admin. name prefix.
|
| Permission gates: granular provisioning-events as declared in
| AdminLteRbacSeeder.
*/

Route::middleware(['web', 'auth', 'admin', 'throttle:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('provisioning-events', [ProvisioningEventController::class, 'index'])
        ->middleware('permission:provisioning-events.view')->name('provisioning-events.index');
    Route::get('provisioning-events/{provisioning_event}', [ProvisioningEventController::class, 'show'])
        ->middleware('permission:provisioning-events.view')->name('provisioning-events.show');
});
