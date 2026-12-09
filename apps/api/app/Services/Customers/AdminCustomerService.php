<?php

namespace App\Services\Customers;

use App\Contracts\Repositories\AdminCustomerRepositoryInterface;
use App\Contracts\Services\AdminCustomerServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AdminCustomerService implements AdminCustomerServiceInterface
{
    public function __construct(
        private readonly AdminCustomerRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(array $filters): LengthAwarePaginator
    {
        if (! empty($filters['registered_from']) && ! empty($filters['registered_to']) && $filters['registered_to'] < $filters['registered_from']) {
            throw ValidationException::withMessages([
                'registered_to' => ['The registration end date must be on or after the start date.'],
            ]);
        }

        return $this->repository->paginateCustomers($filters, (int) ($filters['per_page'] ?? 25));
    }

    public function show(User $actor, int $customer): array
    {
        $user = $this->repository->findCustomerOrFail($customer);
        $profileColumns = ['id', 'name', 'avatar', 'created_at'];
        if (Schema::hasColumn('user_multi_profiles', 'is_child_profile')) {
            $profileColumns[] = 'is_child_profile';
        }

        $canSubscriptions = ExplicitPermission::allows($actor, Permissions::SUBSCRIPTIONS_VIEW) || ExplicitPermission::allows($actor, Permissions::SUBSCRIPTIONS_SUBSCRIBERS_VIEW);
        $canPayments = ExplicitPermission::allows($actor, Permissions::FINANCE_PAYMENTS_VIEW) || ExplicitPermission::allows($actor, Permissions::SUPPORT_PAYMENTS_VIEW);
        $canRentals = $canPayments || ExplicitPermission::allows($actor, Permissions::PPV_OPERATIONS_VIEW);
        $canSupport = ExplicitPermission::allows($actor, Permissions::SUPPORT_TICKETS_MANAGE);
        $canSecurity = ExplicitPermission::allows($actor, Permissions::AUDIT_VIEW);
        $canMarketing = ExplicitPermission::allows($actor, Permissions::MARKETING_CAMPAIGNS_MANAGE) || ExplicitPermission::allows($actor, Permissions::ADMIN_USERS_UPDATE);

        $data = [
            'customer' => $user->only([
                'id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'country_code',
                'status', 'is_banned', 'is_subscribe', 'email_verified_at', 'created_at', 'updated_at',
            ]),
            'profiles' => $this->repository->getProfiles($customer, $profileColumns),
            'devices' => $this->repository->getDevices($customer),
            'notes' => $this->repository->getNotes($customer),
        ];

        if ($canMarketing) {
            $data['marketing_consents'] = $this->repository->getMarketingConsents($customer);
            $data['marketing_consent_events'] = Schema::hasTable('marketing_consent_events')
                ? $this->repository->getMarketingConsentEvents($customer)
                : collect();
        }
        if ($canSubscriptions) {
            $data['subscriptions'] = $this->repository->getSubscriptions($customer);
            $data['entitlement_periods'] = Schema::hasTable('subscription_entitlement_periods')
                ? $this->repository->getEntitlementPeriods($customer)
                : collect();
        }
        if ($canRentals) {
            $data['rentals'] = $this->repository->getRentals($customer);
        }
        if ($canPayments) {
            $data['transactions'] = $this->transactions($customer);
        }
        if ($canSecurity) {
            $data['security_events'] = $this->repository->getSecurityEvents($customer);
        }
        if ($canSupport) {
            $data['support_tickets'] = $this->repository->getSupportTickets($customer);
        }

        $data['authorized_sections'] = array_keys($data);
        $this->audit->record($actor, 'admin.customer.viewed', 'customer', $customer, null, [
            'sections' => $data['authorized_sections'],
        ]);

        return $data;
    }

    public function update(User $actor, int $customer, array $data): array
    {
        $user = $this->repository->findCustomerOrFail($customer);
        $reason = trim($data['reason']);
        unset($data['reason']);

        $result = DB::transaction(function () use ($user, $data, $reason, $actor): User {
            $locked = $this->repository->findCustomerOrFail($user->id, true);
            $before = $locked->only(array_keys($data));
            if (isset($data['email']) && $data['email'] !== $locked->email) {
                $data['email_verified_at'] = null;
            }
            $locked->forceFill($data)->save();
            $this->audit->record($actor, 'admin.customer.updated', 'customer', $locked->id, $before, [
                'fields' => array_keys($data),
                'reason' => $reason,
            ]);

            return $locked->fresh();
        });

        return $result->only(['id', 'first_name', 'last_name', 'username', 'email', 'mobile', 'status', 'is_banned']);
    }

    public function setStatus(User $actor, int $customer, string $status, string $reason): array
    {
        if ($status === 'banned') {
            abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_USERS_BAN), 403);
        }

        return DB::transaction(function () use ($customer, $status, $reason, $actor): array {
            $user = $this->repository->findCustomerOrFail($customer, true);
            if ((bool) $user->is_banned && $status !== 'banned') {
                abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_USERS_BAN), 403);
            }
            $before = ['status' => (int) $user->status, 'is_banned' => (bool) $user->is_banned];
            $user->forceFill([
                'status' => $status === 'active' ? 1 : 0,
                'is_banned' => $status === 'banned' ? 1 : 0,
            ])->save();
            if ($status !== 'active') {
                $user->tokens()->delete();
                $this->repository->clearDeviceSessions($user->id);
                $this->repository->endActivePlaybackSessions($user->id);
            }
            $this->audit->record($actor, 'admin.customer.status_changed', 'customer', $user->id, $before, [
                'status' => $status,
                'reason' => trim($reason),
            ]);

            return ['id' => $user->id, 'status' => $status];
        }, 3);
    }

    public function sendPasswordReset(User $actor, int $customer, string $reason): void
    {
        $user = $this->repository->findCustomerOrFail($customer);
        $status = $user->email ? Password::sendResetLink(['email' => $user->email]) : null;
        $this->audit->record($actor, 'admin.customer.password_reset_assisted', 'customer', $customer, null, [
            'reason' => trim($reason),
            'reset_link_requested' => $status === Password::RESET_LINK_SENT,
        ]);
    }

    public function notes(int $customer): LengthAwarePaginator
    {
        $this->repository->findCustomerOrFail($customer);

        return $this->repository->paginateNotes($customer, 50);
    }

    public function addNote(User $actor, int $customer, string $note): ?object
    {
        $this->repository->findCustomerOrFail($customer);

        $id = DB::transaction(function () use ($customer, $note, $actor): int {
            $id = $this->repository->insertNote($customer, $actor->id, trim($note));
            $this->audit->record($actor, 'admin.customer.note_added', 'customer', $customer, null, ['note_id' => $id]);

            return $id;
        });

        return $this->repository->findNote($id);
    }

    private function transactions(int $customer): object
    {
        $verified = $this->repository->getVerifiedPayments($customer)
            ->map(fn ($row): array => [
                'id' => $row->id,
                'source' => 'verified_payment',
                'gateway' => $row->gateway,
                'reference' => $this->mask((string) $row->provider_reference),
                'purchase_type' => $row->purchase_type,
                'amount_minor' => (int) $row->amount_minor,
                'currency' => $row->currency,
                'status' => $row->fulfilled_at ? 'fulfilled' : 'verified',
                'created_at' => $row->created_at,
            ]);
        $legacy = $this->repository->getLegacySubscriptionTransactions($customer)
            ->map(fn ($row): array => [
                'id' => $row->id,
                'source' => 'subscription_transaction',
                'gateway' => $row->payment_type,
                'reference' => $this->mask((string) $row->transaction_id),
                'purchase_type' => 'subscription',
                'amount_minor' => (int) round((float) $row->amount * 100),
                'currency' => $row->currency_code ?: 'BDT',
                'status' => $row->payment_status,
                'created_at' => $row->created_at,
            ]);

        return $verified->concat($legacy)->sortByDesc('created_at')->take(100)->values();
    }

    private function mask(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return strlen($value) <= 4
            ? str_repeat('*', strlen($value))
            : substr($value, 0, 2).str_repeat('*', min(12, strlen($value) - 4)).substr($value, -2);
    }
}
