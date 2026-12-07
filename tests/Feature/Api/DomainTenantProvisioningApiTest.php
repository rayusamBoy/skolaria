<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiClient;
use App\Models\Tenant;
use App\Models\TenantDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Database\TenantDatabaseManagers\SQLiteDatabaseManager;
use Tests\Support\DomainIdentificationTestCase;

class DomainTenantProvisioningApiTest extends DomainIdentificationTestCase
{
    use RefreshDatabase;

    private ?Tenant $tenant = null;

    private ?string $databasePath = null;

    private ?string $tenantStoragePath = null;

    private string $databaseDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('domain', config('tenancy.active_identification_mode'));

        config([
            'cache.default' => 'file',
            'cache.stores.file' => [
                'driver' => 'file',
                'path' => storage_path('framework/cache/data'),
                'lock_path' => storage_path('framework/cache/data'),
            ],
            'tenancy.cache.stores' => ['file'],
        ]);

        $this->databaseDirectory = storage_path('framework/testing-domain-provisioning-tenants');

        File::ensureDirectoryExists($this->databaseDirectory);
        File::cleanDirectory($this->databaseDirectory);

        SQLiteDatabaseManager::$path = $this->databaseDirectory;
    }

    public function test_provisions_and_reuses_a_portal_tenant_with_domain_identification(): void
    {
        $centralDomain = config('tenancy.identification.central_domains')[0] ?? null;

        $this->assertNotEmpty($centralDomain, 'A central domain is required to test domain-mode API routing.');

        $client = ApiClient::create([
            'name' => 'Skolaria Client Portal',
            'slug' => 'skolaria-domain-portal-test',
            'description' => 'Domain provisioning feature test',
            'type' => 'portal',
            'is_active' => true,
        ]);

        Sanctum::actingAs($client, ['tenants:provision']);

        $payload = [
            'portal_school_id' => 987656,
            'school' => [
                'name' => 'Domain Provisioning Test School',
                'registration_number' => 'D-987656',
                'school_type' => 'secondary',
                'ownership' => 'government',
                'education_levels' => ['ordinary_level'],
                'state_id' => 4075,
                'lga_id' => 120510,
                'state_name' => 'Dar es Salaam',
                'lga_name' => 'Ilala',
                'physical_address' => 'Dar es Salaam',
                'contact_email' => 'school987656@example.com',
                'contact_phone' => '+255712345678',
            ],
            'owner' => [
                'name' => 'Domain School Owner',
                'email' => 'owner987656@example.com',
                'email_verified' => true,
            ],
        ];

        try {
            $provisionUrl = 'http://'.$centralDomain.'/api/tenants/provision';

            $firstResponse = $this->postJson($provisionUrl, $payload);

            $firstResponse->assertOk()
                ->assertJsonPath('status', 'provisioned')
                ->assertJsonPath('identification_mode', 'domain');

            $this->tenant = Tenant::findOrFail($firstResponse->json('tenant_id'));

            $this->databasePath = $this->databaseDirectory
                .DIRECTORY_SEPARATOR.$this->tenant->database()->getName();

            $this->tenantStoragePath = tenancy()->run(
                $this->tenant,
                fn () => storage_path()
            );

            $expectedDomain = 'domain-provisioning-test-school-987656.'.$centralDomain;
            $invitationUrl = $firstResponse->json('owner_invitation_url');
            $parsedInvitationUrl = parse_url($invitationUrl);

            $this->assertFileExists($this->databasePath);
            $this->assertSame($expectedDomain, $this->tenant->domains()->value('domain'));
            $this->assertSame($expectedDomain, $firstResponse->json('tenant_domain'));

            $domainActivity = DB::table('activity_log')
                ->where('subject_type', TenantDomain::class)
                ->where('subject_id', $this->tenant->domains()->value('id'))
                ->first();

            $this->assertNotNull($domainActivity);
            $this->assertNull($domainActivity->causer_id);
            $this->assertNull($domainActivity->causer_type);

            $this->assertSame($expectedDomain, $parsedInvitationUrl['host'] ?? null);
            $this->assertStringStartsWith('/register/', $parsedInvitationUrl['path'] ?? '');

            $secondResponse = $this->postJson($provisionUrl, $payload);

            $secondResponse->assertOk()
                ->assertJsonPath('tenant_id', $this->tenant->id)
                ->assertJsonPath('tenant_domain', $expectedDomain)
                ->assertJsonPath('owner_invitation_url', $invitationUrl);

            $this->assertSame(
                1,
                Tenant::query()->whereKey($this->tenant->id)->count()
            );

            if (tenancy()->initialized) {
                tenancy()->end();
            }

            $tenantResponse = $this->get('http://'.$expectedDomain.'/');

            $tenantResponse->assertRedirect();

            $this->assertSame(
                '/login',
                parse_url($tenantResponse->headers->get('Location'), PHP_URL_PATH)
            );

            $this->assertTrue(tenancy()->initialized);
            $this->assertSame(
                $this->tenant->getTenantKey(),
                tenancy()->tenant->getTenantKey()
            );
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            if ($this->tenant) {
                Tenant::withoutEvents(fn () => $this->tenant->forceDelete());
            }

            DB::purge('tenant');

            if ($this->databasePath) {
                File::delete([
                    $this->databasePath,
                    $this->databasePath.'-journal',
                    $this->databasePath.'-wal',
                    $this->databasePath.'-shm',
                ]);
            }

            if ($this->tenantStoragePath && File::isDirectory($this->tenantStoragePath)) {
                File::deleteDirectory($this->tenantStoragePath);
            }

            File::cleanDirectory($this->databaseDirectory);
        }
    }
}
