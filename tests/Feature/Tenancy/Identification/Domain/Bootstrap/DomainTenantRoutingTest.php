<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy\Identification\Domain\Bootstrap;

use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\DomainIdentificationTestCase;

class DomainTenantRoutingTest extends DomainIdentificationTestCase
{
    private ?Tenant $tenant = null;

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

        Artisan::call('migrate', [
            '--database' => config('tenancy.database.central_connection'),
            '--path' => database_path('migrations'),
            '--realpath' => true,
            '--force' => true,
        ]);
    }

    public function test_tenant_entry_routes_redirect_to_the_tenant_domain_in_domain_mode(): void
    {
        $centralDomain = config('tenancy.identification.central_domains')[0] ?? null;

        $this->assertNotEmpty($centralDomain);

        try {
            $this->tenant = Tenant::create([
                'id' => (string) Str::uuid(),
                'identification_mode' => 'domain',
                'tenancy_db_name' => 'domain_entry_'.Str::uuid().'.sqlite',
            ]);

            $domain = strtolower('entry-'.Str::random(8).'.test');
            $this->tenant->domains()->create(['domain' => $domain]);

            $this->get("http://{$centralDomain}/tenant-access/{$this->tenant->getKey()}")
                ->assertRedirect("http://{$domain}/login");

            $token = 'domain-invitation-token';
            $registrationPath = route('users.registrations.show', ['token' => $token], false);

            $this->get("http://{$centralDomain}/tenant-invitations/{$this->tenant->getKey()}/{$token}")
                ->assertRedirect("http://{$domain}{$registrationPath}");
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            if ($this->tenant && Tenant::withTrashed()->whereKey($this->tenant->getKey())->exists()) {
                Tenant::withoutEvents(fn () => $this->tenant->forceDelete());
            }
        }
    }

    public function test_registers_tenant_routes_through_the_domain_identification_bootstrap_branch(): void
    {
        try {
            $this->tenant = Tenant::create([
                'id' => (string) Str::uuid(),
                'tenancy_db_name' => 'domain_bootstrap_'.Str::uuid().'.sqlite',
            ]);

            $domain = strtolower('school-'.Str::random(8).'.test');

            $this->tenant->domains()->create(['domain' => $domain]);

            $response = $this->get("http://{$domain}/");

            $response->assertRedirect();

            $this->assertSame(
                '/login',
                parse_url($response->headers->get('Location'), PHP_URL_PATH)
            );

            $this->assertTrue(tenancy()->initialized);
            $this->assertSame(
                $this->tenant->getKey(),
                tenancy()->tenant->getTenantKey()
            );
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            if ($this->tenant && Tenant::withTrashed()->whereKey($this->tenant->getKey())->exists()) {
                Tenant::withoutEvents(fn () => $this->tenant->forceDelete());
            }
        }
    }
}
