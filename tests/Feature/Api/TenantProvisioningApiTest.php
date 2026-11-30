<?php

use App\Http\Controllers\UserInvitationController;
use App\Models\ApiClient;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\UserRegistrationInvite;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Database\TenantDatabaseManagers\SQLiteDatabaseManager;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'tenancy.active_identification_mode' => 'request_data',
        'tenancy.cache.stores' => ['file'],
        'cache.default' => 'file',
        'cache.stores.file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],
    ]);

    $directory = storage_path('framework/testing-portal-tenants');
    File::ensureDirectoryExists($directory);
    SQLiteDatabaseManager::$path = $directory;
});

it('provisions a tenant and reuses it when the Portal retries the request', function () {
    $client = ApiClient::create([
        'name' => 'Skolaria Client Portal',
        'slug' => 'skolaria-portal-test',
        'description' => 'Feature test client',
        'type' => 'portal',
        'is_active' => true,
    ]);

    Sanctum::actingAs($client, ['tenants:provision']);

    $payload = [
        'portal_school_id' => 987654,
        'school' => [
            'name' => 'Portal Provisioning Test School',
            'registration_number' => 'P-987654',
            'school_type' => 'secondary',
            'ownership' => 'government',
            'education_levels' => ['ordinary_level'],
            'state_id' => 4075,
            'lga_id' => 120510,
            'state_name' => 'Dar es Salaam',
            'lga_name' => 'Ilala',
            'physical_address' => 'Dar es Salaam',
            'contact_email' => 'school987654@example.com',
            'contact_phone' => '+255712345678',
        ],
        'owner' => [
            'name' => 'Portal School Owner',
            'email' => 'owner987654@example.com',
            'email_verified' => true,
        ],
    ];

    $tenant = null;
    $databasePath = null;
    $tenantStoragePath = null;
    $databaseDirectory = storage_path('framework/testing-portal-tenants');

    // A previous interrupted test may have left an orphaned SQLite database.
    File::ensureDirectoryExists($databaseDirectory);
    File::cleanDirectory($databaseDirectory);

    try {
        $firstResponse = $this->postJson('/api/tenants/provision', $payload);

        $firstResponse->assertOk()
            ->assertJsonPath('status', 'provisioned')
            ->assertJsonPath('identification_mode', 'request_data');

        $tenant = Tenant::findOrFail($firstResponse->json('tenant_id'));
        $databasePath = storage_path('framework/testing-portal-tenants/'.$tenant->database()->getName());
        $tenantStoragePath = tenancy()->run($tenant, fn () => storage_path());

        expect(File::exists($databasePath))->toBeTrue()
            ->and($tenant->tenant_slug)->not->toBeEmpty()
            ->and($firstResponse->json('owner_invitation_url'))
            ->toContain('/tenant-invitations/'.$tenant->id.'/');

        // Provisioning is initiated by a central ApiClient. Tenant setting
        // activities should still be recorded, but without a cross-database causer.
        $settingActivities = tenancy()->run($tenant, fn () => DB::table('activity_log')
            ->where('subject_type', Setting::class)
            ->get());

        expect($settingActivities)->not->toBeEmpty();

        foreach ($settingActivities as $activity) {
            expect($activity->causer_id)->toBeNull()
                ->and($activity->causer_type)->toBeNull();
        }

        $invitation = tenancy()->run($tenant, fn () => UserRegistrationInvite::query()
            ->where('status', UserRegistrationInvite::STATUS_PENDING)
            ->first());

        expect($invitation)->not->toBeNull()
            ->and($invitation->isSchoolOwnerInvitation())->toBeTrue()
            ->and($invitation->prefilled_data['email'])->toBe('owner987654@example.com');

        $secondResponse = $this->postJson('/api/tenants/provision', $payload);

        $secondResponse->assertOk()
            ->assertJsonPath('tenant_id', $tenant->id)
            ->assertJsonPath('owner_invitation_url', $firstResponse->json('owner_invitation_url'));

        expect(Tenant::query()->whereKey($tenant->id)->count())->toBe(1);

        $tenant->update(['portal_tenant_ready' => false]);

        $recoveryResponse = $this->postJson('/api/tenants/provision', $payload);

        $recoveryResponse->assertOk()
            ->assertJsonPath('tenant_id', $tenant->id);

        // Sanctum::actingAs() makes the Sanctum RequestGuard the active guard.
        // Reset the guard manager before continuing as a normal web guest.
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $registrationView = tenancy()->run($tenant, fn () => app(UserInvitationController::class)
            ->show_registration_form($invitation->token));

        expect($registrationView->getData()['roles']->pluck('name')->all())
            ->toContain(config('roles.default_roles.tenant.superadmin'))
            ->and(\array_key_exists(
                '_system_invitation_type',
                $registrationView->getData()['prefilled']
            ))->toBeFalse();

        $registrationRequest = Request::create('/register/'.$invitation->token, 'POST', [
            'name' => 'Portal School Owner',
            'email' => 'owner987654@example.com',
            'password' => 'SecurePass123!',
            'password_confirmation' => 'SecurePass123!',
            'gender' => 'Male',
            'religion' => 'Islam',
            'address' => 'Dar es Salaam',
            'state_id' => 4081,
            'lga_id' => 120780,
            'nationality_id' => 220,
        ]);

        $registrationResponse = tenancy()->run($tenant, fn () => app(UserInvitationController::class)
            ->submit_registration($registrationRequest, $invitation->token));

        expect($registrationResponse->getTargetUrl())->toContain('/login');

        $ownerResult = tenancy()->run($tenant, function () {
            $user = User::query()
                ->where('email', 'owner987654@example.com')
                ->first();

            return [
                'user' => $user,
                'has_verified_email' => $user?->hasVerifiedEmail(),
                'has_super_admin_role' => $user?->hasRole(config('roles.default_roles.tenant.superadmin')),
            ];
        });

        $approvedInvitation = tenancy()->run($tenant, fn () => UserRegistrationInvite::query()
            ->whereKey($invitation->id)
            ->first());

        expect($ownerResult['user'])->not->toBeNull()
            ->and($ownerResult['has_verified_email'])->toBeTrue()
            ->and($ownerResult['has_super_admin_role'])->toBeTrue()
            ->and($approvedInvitation->status)->toBe(UserRegistrationInvite::STATUS_APPROVED)
            ->and(\array_key_exists('password', $approvedInvitation->submitted_data))->toBeFalse()
            ->and(\array_key_exists('password_confirmation', $approvedInvitation->submitted_data))->toBeFalse();
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if ($tenant) {
            Tenant::withoutEvents(fn () => $tenant->forceDelete());
        }

        if ($databasePath) {
            File::delete([
                $databasePath,
                $databasePath.'-journal',
                $databasePath.'-wal',
                $databasePath.'-shm',
            ]);
        }

        if ($tenantStoragePath && File::isDirectory($tenantStoragePath)) {
            File::deleteDirectory($tenantStoragePath);
        }

        // Also remove the database when tenant creation failed before returning its model.
        File::cleanDirectory($databaseDirectory);
    }
});

it('rejects clients without the tenant provisioning ability', function () {
    $client = ApiClient::create([
        'name' => 'Reference Data Only',
        'slug' => 'reference-data-only-test',
        'description' => 'Feature test client',
        'type' => 'portal',
        'is_active' => true,
    ]);

    Sanctum::actingAs($client, ['reference-data:read']);

    $this->postJson('/api/tenants/provision', [
        'portal_school_id' => 987655,
        'school' => ['name' => 'Unauthorized Provisioning School'],
        'owner' => [
            'name' => 'Portal School Owner',
            'email' => 'owner987655@example.com',
        ],
    ])->assertForbidden();

    expect(Tenant::query()->count())->toBe(0);
});

it('rejects inactive or non-Portal API clients', function () {
    $client = ApiClient::create([
        'name' => 'Inactive Portal',
        'slug' => 'inactive-portal-test',
        'description' => 'Feature test client',
        'type' => 'portal',
        'is_active' => false,
    ]);

    Sanctum::actingAs($client, ['tenants:provision']);

    $this->postJson('/api/tenants/provision', [])->assertForbidden();

    $client->update(['is_active' => true, 'type' => 'external_system']);
    Sanctum::actingAs($client, ['tenants:provision']);

    $this->postJson('/api/tenants/provision', [])->assertForbidden();
});
