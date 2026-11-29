<?php

use App\Http\Controllers\Api\Central\TenantProvisioningController;
use App\Http\Middleware\EnsureApiClientIsActive;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    EnsureApiClientIsActive::class,
    'abilities:tenants:provision',
])->post('/tenants/provision', [TenantProvisioningController::class, 'store'])
    ->name('api.tenants.provision');
