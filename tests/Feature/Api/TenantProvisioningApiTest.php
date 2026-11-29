<?php

use App\Models\ApiClient;
use App\Models\Tenant;
use App\Models\UserRegistrationInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

    try {
        $firstResponse = $this->postJson('/api/tenants/provision', $payload);

        $firstResponse->assertOk()
            ->assertJsonPath('status', 'provisioned')
            ->assertJsonPath('identification_mode', 'request_data');

        $tenant = Tenant::findOrFail($firstResponse->json('tenant_id'));
        $databasePath = storage_path('framework/testing-portal-tenants/'.$tenant->tenancy_db_name);
        $tenantStoragePath = tenancy()->run($tenant, fn () => storage_path());

        expect(File::exists($databasePath))->toBeTrue()
            ->and($tenant->tenant_slug)->not->toBeEmpty()
            ->and($firstResponse->json('owner_invitation_url'))->toContain('?tenant='.$tenant->id);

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
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if ($tenant) {
            Tenant::withoutEvents(fn () => $tenant->forceDelete());
        }

        DB::purge('tenant');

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
