<?php

namespace App\Http\Controllers\Api\Central;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\Tenant;
use App\Models\UserRegistrationInvite;
use App\Repositories\SettingRepo;
use App\Repositories\TenantRepo;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TenantProvisioningController extends Controller
{
    public function __construct(
        protected TenantRepo $tenants,
        protected SettingRepo $settings
    ) {}

    /**
     * Provision a school tenant for an approved Portal school.
     *
     * The deterministic tenant key makes this endpoint safe to retry.
     */
    public function store(Request $request): JsonResponse
    {
        $client = $request->user();

        abort_unless(
            $client instanceof ApiClient
                && $client->type === 'portal'
                && ! $client->isTenantScoped(),
            403,
            'This API client cannot provision school tenants.'
        );

        $validated = $request->validate([
            'portal_school_id' => ['required', 'integer', 'min:1'],
            'school.name' => ['required', 'string', 'max:255'],
            'school.registration_number' => ['nullable', 'string', 'max:255'],
            'school.school_type' => ['nullable', 'string', 'max:50'],
            'school.ownership' => ['nullable', 'string', 'max:50'],
            'school.education_levels' => ['nullable', 'array'],
            'school.state_id' => ['nullable', 'integer'],
            'school.lga_id' => ['nullable', 'integer'],
            'school.state_name' => ['nullable', 'string', 'max:255'],
            'school.lga_name' => ['nullable', 'string', 'max:255'],
            'school.physical_address' => ['nullable', 'string', 'max:2000'],
            'school.contact_email' => ['nullable', 'email', 'max:255'],
            'school.contact_phone' => ['nullable', 'string', 'max:30'],
            'owner.name' => ['required', 'string', 'min:6', 'max:150'],
            'owner.email' => ['required', 'email', 'max:100'],
            'owner.email_verified' => ['required', 'accepted'],
        ]);

        $portalSchoolId = (int) $validated['portal_school_id'];
        $school = $validated['school'];
        $owner = $validated['owner'];
        $tenantId = $this->tenantIdForPortalSchool($portalSchoolId);
        $tenant = Tenant::withTrashed()->find($tenantId);

        if ($tenant?->trashed()) {
            return response()->json([
                'message' => 'This school is linked to a deleted tenant. Contact Skolaria support before retrying.',
                'code' => 'tenant_deleted',
            ], 409);
        }

        if (! $tenant) {
            $mode = config('tenancy.active_identification_mode');
            $slug = $this->tenantSlug($school['name'], $portalSchoolId);

            $attributes = [
                'id' => $tenantId,
                'name' => $school['name'],
                'identification_mode' => $mode,
                'account_status' => 'Active',
                'payment_status' => 'unpaid',
                'portal_school_id' => $portalSchoolId,
                'portal_school_data' => $school,
            ];

            if ($mode === 'request_data') {
                $attributes['tenant_slug'] = $slug;
                $attributes['is_template'] = false;
                $attributes['lock_master_data'] = false;
            }

            try {
                $tenant = $this->tenants->createTenant($attributes);
            } catch (Throwable $exception) {
                Log::error('Portal tenant provisioning failed during tenant creation.', [
                    'portal_school_id' => $portalSchoolId,
                    'tenant_id' => $tenantId,
                    'exception' => $exception,
                ]);

                $partialTenant = Tenant::withTrashed()->find($tenantId);

                if ($partialTenant) {
                    try {
                        $partialTenant->forceDelete();
                    } catch (Throwable $cleanupException) {
                        report($cleanupException);
                    }
                }

                return response()->json([
                    'message' => 'The school tenant could not be provisioned. You can safely retry.',
                    'code' => 'tenant_provisioning_failed',
                ], 500);
            }
        } else {
            $slug = $tenant->tenant_slug ?: $this->tenantSlug($school['name'], $portalSchoolId);
        }

        try {
            if ($tenant->identification_mode === 'request_data') {
                $tenant->update(['tenant_slug' => $slug]);
            } elseif (! $tenant->domains()->exists()) {
                $centralHost = parse_url(config('app.url'), PHP_URL_HOST);

                abort_if(blank($centralHost), 500, 'The central application domain is not configured.');

                $tenant->createDomain([
                    'domain' => $slug.'.'.$centralHost,
                ]);
            }

            tenancy()->run($tenant, function () use ($school, $owner, $tenant) {
                $this->settings->updateOrCreate('system_name', $school['name']);
                $this->settings->updateOrCreate(
                    'system_title',
                    Qs::getStringAbbreviation($school['name'])
                );

                $this->createOrReuseOwnerInvitation($owner);
            });

            $invitation = tenancy()->run($tenant, function () use ($owner) {
                return $this->ownerInvitationFor($owner);
            });

            return response()->json([
                'tenant_id' => $tenant->id,
                'tenant_slug' => $slug,
                'tenant_domain' => $tenant->domains()->value('domain'),
                'identification_mode' => $tenant->identification_mode,
                'status' => 'provisioned',
                'owner_invitation_url' => $invitation
                    ? $this->invitationUrl($tenant, $invitation->token, $slug)
                    : null,
            ], 200);
        } catch (Throwable $exception) {
            Log::error('Portal tenant provisioning failed after tenant creation.', [
                'portal_school_id' => $portalSchoolId,
                'tenant_id' => $tenant->id,
                'exception' => $exception,
            ]);

            return response()->json([
                'message' => 'The school tenant was created but final setup is incomplete. You can safely retry.',
                'code' => 'tenant_setup_incomplete',
            ], 500);
        }
    }

    private function createOrReuseOwnerInvitation(array $owner): void
    {
        $userExists = User::query()
            ->where('email', $owner['email'])
            ->exists();

        if ($userExists) {
            return;
        }

        $invitation = UserRegistrationInvite::query()
            ->where('status', UserRegistrationInvite::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (UserRegistrationInvite $invite) => $invite->isSchoolOwnerInvitation()
                && ($invite->prefilled_data['email'] ?? null) === $owner['email']);

        if ($invitation && $invitation->hasUsableUrl()) {
            return;
        }

        $attributes = [
            'token' => Str::random(64),
            'roles' => [config('roles.default_roles.tenant.superadmin')],
            'prefilled_data' => [
                '_system_invitation_type' => UserRegistrationInvite::SYSTEM_INVITATION_TYPE_SCHOOL_OWNER,
                'name' => $owner['name'],
                'email' => $owner['email'],
                'email_verified_at' => now()->toDateTimeString(),
            ],
            'expires_at' => now()->addDays(7),
            'created_by' => null,
        ];

        if ($invitation) {
            $invitation->update($attributes);
        } else {
            UserRegistrationInvite::create($attributes);
        }
    }

    private function ownerInvitationFor(array $owner): ?UserRegistrationInvite
    {
        if (User::query()->where('email', $owner['email'])->exists()) {
            return null;
        }

        return UserRegistrationInvite::query()
            ->where('status', UserRegistrationInvite::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (UserRegistrationInvite $invite) => $invite->isSchoolOwnerInvitation()
                && ($invite->prefilled_data['email'] ?? null) === $owner['email']);
    }

    private function invitationUrl(Tenant $tenant, string $token, string $slug): string
    {
        $path = '/register/'.$token;
        $base = parse_url(config('app.url'));
        $scheme = $base['scheme'] ?? 'https';

        if ($tenant->identification_mode === 'request_data') {
            return rtrim(config('app.url'), '/').$path.'?tenant='.urlencode($slug);
        }

        $domain = $tenant->domains()->value('domain');
        $port = isset($base['port']) ? ':'.$base['port'] : '';

        return $scheme.'://'.$domain.$port.$path;
    }

    private function tenantSlug(string $name, int $portalSchoolId): string
    {
        $base = Str::slug($name);
        $base = Str::limit($base ?: 'school', 40, '');

        return trim($base, '-').'-'.$portalSchoolId;
    }

    private function tenantIdForPortalSchool(int $portalSchoolId): string
    {
        $namespace = hex2bin('6ba7b8119dad11d180b400c04fd430c8');
        $hash = sha1($namespace.'skolaria-portal-school:'.$portalSchoolId);
        $hex = substr($hash, 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }
}
