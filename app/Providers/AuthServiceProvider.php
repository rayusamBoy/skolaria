<?php

namespace App\Providers;

use App\Helpers\Usr;
use App\Services\FeatureModuleService;
use App\Services\SyncMasterDataService;
use App\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\LogFile;
use Opcodes\LogViewer\LogFolder;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        /*
         * Register this callback during the provider registration phase.
         * Spatie registers its permission-granting callback during boot,
         * so our restrictions must be registered first.
         */
        Gate::before(function ($user, $ability) {
            // Hard denies – even root cannot bypass these.
            if ($ability === 'deleteLogFolder' || $ability === 'deleteLogFile') {
                return false;
            }

            // Disabled feature modules.
            if (\is_string($ability) && \str_contains($ability, '.')) {
                if (! app(FeatureModuleService::class)->isPermissionAllowed($ability)) {
                    return false;
                }
            }

            // Root roles bypass tenant master-table locks.
            if ($user?->hasAnyRole(Usr::getTenancyAwareRootRoles())) {
                return true;
            }

            if (
                \is_string($ability)
                && config('tenancy.active_identification_mode') === 'request_data'
            ) {
                $tenant = tenancy()->tenant;

                if ($tenant) {
                    $lockedTables = $tenant->locked_master_tables ?? [];

                    if (! empty($lockedTables)) {
                        $tablePermissionMap = (new SyncMasterDataService)->getSyncableMappedTables();
                        $readVerbs = ['view', 'show', 'list', 'index', 'manage'];

                        foreach ($lockedTables as $table) {
                            $prefix = $tablePermissionMap[$table] ?? null;

                            if (! $prefix || ! \str_starts_with($ability, "$prefix.")) {
                                continue;
                            }

                            $verb = \substr($ability, \strlen($prefix) + 1);

                            if (! \in_array($verb, $readVerbs, true)) {
                                return false;
                            }
                        }
                    }
                }
            }

            return null;
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Gate::define('viewLogViewer', fn (?User $user) => $user?->hasAnyRole(Usr::getTenancyAwareRootRoles()));
        Gate::define('downloadLogFile', fn (?User $user, LogFile $file) => $user?->hasAnyRole(Usr::getTenancyAwareRootRoles()));
        Gate::define('downloadLogFolder', fn (?User $user, LogFolder $folder) => $user?->hasAnyRole(Usr::getTenancyAwareRootRoles()));
    }
}
