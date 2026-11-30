<?php

use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

beforeEach(function () {
    expect(config('tenancy.active_identification_mode'))->toBe('domain');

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
});

it('registers tenant routes through the domain identification bootstrap branch', function () {
    $tenant = null;

    try {
        $tenant = Tenant::create([
            'id' => (string) Str::uuid(),
            'tenancy_db_name' => 'domain_bootstrap_'.Str::uuid().'.sqlite',
        ]);

        $domain = strtolower('school-'.Str::random(8).'.test');

        $tenant->domains()->create(['domain' => $domain]);

        $response = $this->get("http://{$domain}/");

        $response->assertRedirect();

        expect(parse_url($response->headers->get('Location'), PHP_URL_PATH))
            ->toBe('/login')
            ->and(tenancy()->initialized)->toBeTrue()
            ->and(tenancy()->tenant->getTenantKey())->toBe($tenant->getKey());
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if ($tenant && Tenant::withTrashed()->whereKey($tenant->getKey())->exists()) {
            Tenant::withoutEvents(fn () => $tenant->forceDelete());
        }
    }
});
