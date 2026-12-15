<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AgentResource;
use App\Http\Resources\Api\V1\CustomerResource;
use App\Http\Resources\Api\V1\StaffResource;
use App\Models\Agent;
use App\Models\Customer;
use App\Models\Partner;
use App\Models\User;
use App\Services\CustomerIdentityService;
use App\Support\ApiResponse;
use App\Support\Sandbox;
use App\Support\StaffAccess;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Group('Authentication', weight: 1)]
class PartnerAuthController extends Controller
{
    public function __construct(private CustomerIdentityService $identity) {}

    /**
     * Exchange the partner key for a user token
     *
     * Send the partner key in the `X-Partner-Key` header. The response contains a 60-minute bearer token
     * for that one user. Staff, client and intermediary roles are decided by eClaim from its own records.
     *
     * @unauthenticated
     */
    public function token(Request $request): JsonResponse
    {
        $key     = (string) $request->header('X-Partner-Key');
        $partner = $key !== '' ? Partner::findByKey($key) : null;

        if (! $partner) {
            return $this->deny(null, $request, 'invalid_partner_key', 'Missing or invalid partner key.', 401);
        }

        $data = $request->validate([
            'role'         => ['required', 'in:client,intermediary,staff'],
            'identifier'   => ['required', 'string', 'max:100'],
            'agent_code'   => ['nullable', 'string', 'max:50'],
            'full_name'    => ['nullable', 'string', 'max:150'],
            'external_ref' => ['nullable', 'string', 'max:100'],
        ]);

        $role = $data['role'];

        if ($partner->sandbox_only !== Sandbox::active()) {
            return $this->deny($partner, $request, 'wrong_environment', 'This key cannot be used on this server.', 403, $data);
        }

        if ($partner->allowed_ips && ! in_array($request->ip(), $partner->allowed_ips, true)) {
            return $this->deny($partner, $request, 'ip_not_allowed', 'This address is not approved for the key.', 403, $data);
        }

        if (! in_array($role, $partner->allowed_roles ?? [], true)) {
            return $this->deny($partner, $request, 'role_not_allowed', 'This key cannot request tokens for this role.', 403, $data);
        }

        // Only the sandbox lookups exist for now
        if (! $partner->sandbox_only) {
            return $this->deny($partner, $request, 'live_not_enabled', 'Live access is not enabled yet.', 403, $data);
        }

        $candidates = match ($role) {
            'client'       => $this->clientCandidates($data),
            'intermediary' => $this->agentCandidates($data),
            'staff'        => $this->staffCandidates($data),
        };

        if ($candidates->isEmpty()) {
            return $this->deny($partner, $request, 'user_not_found', 'No matching user.', 404, $data);
        }

        if ($candidates->count() > 1 && ! empty($data['full_name'])) {
            $wanted     = $this->norm($data['full_name']);
            $candidates = $candidates->filter(fn($c) => $this->norm((string) $c->name) === $wanted)->values();
        }

        if ($candidates->count() > 1) {
            return $this->deny($partner, $request, 'multiple_matches', 'More than one user matches. Send full_name or agent_code.', 409, $data);
        }

        if ($candidates->isEmpty()) {
            return $this->deny($partner, $request, 'user_not_found', 'No matching user.', 404, $data);
        }

        $user = $candidates->first();

        if ($user instanceof User) {
            if (! StaffAccess::hasStaffRole($user)) {
                return $this->deny($partner, $request, 'not_staff', 'This user has no staff access.', 403, $data);
            }
            if (! StaffAccess::isActive($user)) {
                return $this->deny($partner, $request, 'account_inactive', 'This account is inactive.', 403, $data);
            }
        }

        [$ability, $resource, $actorType] = match (true) {
            $user instanceof Customer => ['customer', new CustomerResource($user), 'customer'],
            $user instanceof Agent    => ['agent', new AgentResource($user), 'agent'],
            default                   => ['staff', new StaffResource($user), 'staff'],
        };

        $expires = now()->addMinutes(config('api.partner_token_minutes'));
        $token   = $user->createToken('api-partner', [$ability], $expires);

        $partner->update(['last_used_at' => now()]);
        $this->log($partner, $request, $data, 'issued', null, $actorType, $user->id);

        return response()->json(['data' => [
            'token_type'   => 'Bearer',
            'access_token' => $token->plainTextToken,
            'expires_at'   => $expires->toIso8601String(),
            'role'         => $role,
            'user'         => $resource,
        ]]);
    }

    private function clientCandidates(array $data): Collection
    {
        return Customer::where('phone', $this->identity->normalizePhone($data['identifier']))
            ->where('genova_customer_code', 'like', 'ECLTEST%')
            ->get();
    }

    private function agentCandidates(array $data): Collection
    {
        $query = Agent::where('genova_agent_code', 'like', 'ECLAG%');

        if (! empty($data['agent_code'])) {
            $code = $data['agent_code'];

            return $query->where(fn($w) => $w->where('genova_agent_code', $code)->orWhere('glims_agent_code', $code))->get();
        }

        $id = $data['identifier'];

        return $query->where(fn($w) => $w
            ->where('phone', $this->identity->normalizePhone($id))
            ->orWhere('genova_agent_code', $id)
            ->orWhere('glims_agent_code', $id))->get();
    }

    private function staffCandidates(array $data): Collection
    {
        return User::whereRaw('LOWER(email) = ?', [mb_strtolower($data['identifier'])])
            ->where('email', 'like', 'ecl-%@example.com')
            ->get();
    }

    private function norm(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    }

    private function deny(?Partner $partner, Request $request, string $code, string $message, int $status, array $data = []): JsonResponse
    {
        $this->log($partner, $request, $data, 'denied', $code);

        return ApiResponse::error($code, $message, $status);
    }

    private function log(?Partner $partner, Request $request, array $data, string $outcome, ?string $code, ?string $actorType = null, ?int $actorId = null): void
    {
        $id = (string) ($data['identifier'] ?? '');

        DB::table('partner_token_logs')->insert([
            'partner_id'        => $partner?->id,
            'role'              => $data['role'] ?? null,
            'identifier_masked' => $id !== '' ? Str::mask($id, '*', 0, max(strlen($id) - 3, 0)) : null,
            'outcome'           => $outcome,
            'error_code'        => $code,
            'actor_type'        => $actorType,
            'actor_id'          => $actorId,
            'external_ref'      => isset($data['external_ref']) ? Str::limit($data['external_ref'], 100, '') : null,
            'ip'                => $request->ip(),
            'created_at'        => now(),
        ]);
    }
}
