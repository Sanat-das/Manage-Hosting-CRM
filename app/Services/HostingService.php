<?php

namespace App\Services;

use App\Exceptions\NoAvailableIpException;
use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ServiceInstance;
use App\Services\Provisioning\ComputeTemplateCatalog;
use App\Services\Provisioning\ProvisioningDispatcher;
use App\Services\Provisioning\ServerAllocator;
use App\Support\Audit\AuditRecorder;
use App\Support\Logging\AppLog;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Hosting business logic (Session 3A.2 port of the reference
 * Modules\Hosting\Application\HostingService).
 *
 * Owns every hosting_account status transition — suspend / reactivate
 * (unsuspend, also covers pending->active activation) / terminate /
 * change package — together with the audit trail. Every transition writes
 * to BOTH:
 *   - audit_log     (generic entity-scoped trail; entity_type=hosting_account)
 *   - activity_log  (the customer's activity feed, mirroring the pilot)
 *
 * Status values are the exact hosting_accounts.status enum from the
 * order_tables migration: pending / active / suspended / terminated.
 *
 * Divergences from the reference (documented):
 *   - reference persisted `suspension_reason`; the local schema names the
 *     column `suspended_reason` (used here).
 *   - reference `canSuspend()` allowed active only; port keeps that.
 *   - reference `canActivate()` allowed suspended|pending -> active; port
 *     keeps that (unsuspend is used for both).
 *   - changePackage is a port addition per the task spec: only active or
 *     suspended accounts; it records old->new product (package) and
 *     recalculates nothing yet (billing integration is a separate task).
 */
class HostingService
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_TERMINATED = 'terminated';

    /** Exact values from the hosting_accounts.status enum (order_tables migration). */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_TERMINATED,
    ];

    /** Statuses from which an account can be suspended (reference: active only). */
    public const CAN_SUSPEND_FROM = [self::STATUS_ACTIVE];

    /** Statuses from which an account can be (re)activated. */
    public const CAN_ACTIVATE_FROM = [self::STATUS_PENDING, self::STATUS_SUSPENDED];

    /** Statuses eligible for a package (product) change. */
    public const CAN_CHANGE_PACKAGE_FROM = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    /** Statuses from which a terminated account can be restored for re-provisioning. */
    public const CAN_RESTORE_FROM = [self::STATUS_TERMINATED];

    /**
     * Suspend an account. Reference rule: only active accounts can be
     * suspended; a reason is recorded alongside suspended_at.
     *
     * @throws RuntimeException when the account status does not allow suspension
     */
    public function suspend(HostingAccount $account, ?string $reason = null): void
    {
        $this->assertStatus($account, self::CAN_SUSPEND_FROM, 'suspended');

        $this->mutate($account, 'hosting.suspended', "Hosting account #{$account->id} suspended", [
            'status' => self::STATUS_SUSPENDED,
            'suspended_reason' => $this->normalizeReason($reason),
            'suspended_at' => now(),
        ]);
    }

    /**
     * Reactivate a suspended account (or activate a pending one).
     * Clears the suspension fields.
     *
     * A pending -> active activation on a product that requires an IP
     * (require_public_ip / require_private_ip flags) first leases the next
     * available address of the matching subnet type from the IPAM pool —
     * inside the same transaction. IP leasing is BEST-EFFORT: an exhausted
     * pool never blocks activation — the account activates without the lease
     * and IPs are assigned later from the hosting page (pull-ip / assign-ips).
     * Suspended -> active reactivations keep the lease the account already
     * holds.
     *
     * @throws RuntimeException when the account status does not allow activation
     */
    public function unsuspend(HostingAccount $account): void
    {
        $this->assertStatus($account, self::CAN_ACTIVATE_FROM, 'activated');

        $this->mutate($account, 'hosting.unsuspended', "Hosting account #{$account->id} reactivated", [
            'status' => self::STATUS_ACTIVE,
            'suspended_reason' => null,
            'suspended_at' => null,
        ], before: function () use ($account) {
            $this->leaseIpForActivation($account);
        });
    }

    /**
     * Provision the hosting account for an order at activation time.
     *
     * Called inside the order's pending -> active transition (OrderService)
     * so the account creation and IP lease are atomic with the order
     * activation. IP leasing is best-effort: an exhausted pool never rolls
     * the order back — the account is created (status pending) without the
     * lease and IPs are assigned later from the hosting page.
     *
     * Creates the account (status pending) when the order's product is a
     * hosting service (its group is a hosting group, or it requires an IP)
     * and the order does not already have one, then leases the IPs the
     * product's flags declare (public and/or private) from the matching
     * subnet types when available. Idempotent: an order that already has a
     * hosting account is left untouched.
     */
    public function provisionFromOrder(Order $order): ?HostingAccount
    {
        if ($order->hostingAccount()->first() !== null) {
            return null; // already provisioned (query, not a possibly stale relation)
        }

        $product = $order->product;

        if ($product === null) {
            return null; // nothing to provision without a product
        }

        // A product/service row must exist for everything we actually sell:
        // IP-backed services, products in a hosting group, and any other
        // service (Website AMC, email, etc.). Only genuine domain-registration
        // products are fulfilled through the domains table instead, so they
        // never get a hosting account. "require_domain" means "needs a domain
        // attached to the service", NOT "is a domain registration" — the
        // latter is identified by its product group (slug 'domain-registration').
        // Keying the skip off require_domain hid every domain-attached service
        // (e.g. Zoho Business Email) from Products/Services.
        $isDomainRegistration = $product->group?->slug === 'domain-registration';

        $createsAccount = $product->requiresIp()
            || (bool) $product->group?->is_hosting
            || ! $isDomainRegistration;

        if (! $createsAccount) {
            return null; // nothing to provision for domain-registration products
        }

        $account = HostingAccount::create([
            'customer_id' => $order->customer_id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            // The server the service will live on, chosen from the product's
            // server group (see ServerAllocator). This was left null until
            // 2026-09-06, so every auto-provisioned account showed "-" for its
            // server in the admin list and the hosting page had no host to act
            // on. Null stays possible: no group / no server with capacity is
            // not a reason to block activation, and the server can be set by
            // hand afterwards.
            // The service instance was allocated first: the hosting row must
            // mirror it, or load balancing puts one order on two servers.
            'server_id' => ServiceInstance::query()->where('order_id', $order->id)->value('server_id')
                ?? app(ServerAllocator::class)->allocate($product, $product->provisioning_module)?->id,
            // username is legacy/module-managed - keep null so modules own credentials
            'username' => null,
            'domain' => $order->domain_name,
            'status' => self::STATUS_PENDING,
        ]);

        $this->audit($account, 'hosting.created', "Hosting account #{$account->id} created from order {$order->order_number}");

        // Manual compute orders defer IP leasing until the VM is actually
        // built; the manual provisioner will call leaseIpForActivation() at
        // that time.
        if (! $this->isManualComputeProduct($product)) {
            $this->leaseIpForActivation($account);
        }

        return $account;
    }

    /**
     * Unique hosting account username derived from the order identity.
     * Distinct from the admin-entered usernames so auto-provisioned accounts
     * can never collide with manual ones.
     *
     * Public because ProvisioningDispatcher seeds the order's ServiceInstance
     * with the same value: the local hosting row and the row a module
     * provisions from must agree on one identity per order.
     */
    public function usernameForOrder(Order $order): string
    {
        return 'ord'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Change the account's package (product). Only active or suspended
     * accounts are eligible. Records the old->new package in the audit
     * trail; recalculates nothing yet (billing integration is separate).
     *
     * @throws RuntimeException when the account status does not allow a change
     */
    public function changePackage(HostingAccount $account, int $newProductId): void
    {
        $this->assertStatus($account, self::CAN_CHANGE_PACKAGE_FROM, 'changed package');

        $oldProductId = $account->product_id;

        if ((int) $oldProductId === $newProductId) {
            return; // no-op
        }

        $this->mutate($account, 'hosting.package_changed', "Hosting account #{$account->id} package changed", [
            'product_id' => $newProductId,
        ], [
            'old_product_id' => $oldProductId,
            'new_product_id' => $newProductId,
        ]);
    }

    /**
     * Terminate an account (reference soft-delete: status -> terminated).
     * Terminated accounts cannot be terminated again.
     *
     * @throws RuntimeException when the account is already terminated
     */
    public function terminate(HostingAccount $account, ?string $reason = null): void
    {
        if ($account->status === self::STATUS_TERMINATED) {
            throw new RuntimeException("Hosting account #{$account->id} is already terminated.");
        }

        $this->mutate($account, 'hosting.terminated', "Hosting account #{$account->id} terminated", [
            'status' => self::STATUS_TERMINATED,
            'suspended_reason' => $this->normalizeReason($reason) ?? $account->suspended_reason,
        ], ['reason' => $this->normalizeReason($reason)]);

        // Release leased IPs back to the pool (best-effort); terminated
        // accounts must not retain leases. For Hyper-V manual orders this is
        // the cleanup for the deferred-lease path if an IP was assigned
        // manually before termination.
        try {
            app(IpAssignmentService::class)->release($account, $reason ?? 'Terminated');
        } catch (\Throwable $e) {
            AppLog::provisioning()->warning('IP release on termination failed', [
                'hosting_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Reopen a terminated account for re-provisioning.
     *
     * Termination destroyed the remote resource, so this only reopens the
     * records: the account goes back to pending and its service instance (if
     * any) back to pending with the stale remote id cleared. The operator then
     * runs Retry provisioning (or Create VM) from the console.
     *
     * @throws RuntimeException when the account is not terminated
     */
    public function restore(HostingAccount $account): void
    {
        $this->assertStatus($account, self::CAN_RESTORE_FROM, 'restored');

        DB::transaction(function () use ($account): void {
            $this->mutate($account, 'hosting.restored', "Hosting account #{$account->id} restored for re-provisioning", [
                'status' => self::STATUS_PENDING,
                'suspended_reason' => null,
                'suspended_at' => null,
            ]);

            $service = ServiceInstance::query()
                ->when($account->order_id !== null, fn ($query) => $query->where('order_id', $account->order_id))
                ->when($account->order_id === null, fn ($query) => $query->where('service_tag', 'HOST-'.$account->id))
                ->first();

            if ($service !== null && in_array($service->status, ['terminated', 'cancelled'], true)) {
                $service->update([
                    'status' => 'pending',
                    'provision_status' => 'pending',
                    'terminated_at' => null,
                    'external_id' => null,
                ]);
            }
        });
    }

    /**
     * Write the audit trail for a hosting action. Public so CRUD controllers
     * can reuse the exact same audit shape (audit_log + customer activity_log).
     */
    public function audit(HostingAccount $account, string $action, string $description, array $details = []): void
    {
        $request = app('request');
        $userId = $request?->user()?->id ?? auth()->id();

        $recorder = app(AuditRecorder::class);
        $recorder->entityRef($action, 'hosting_account', $account->id, $details, $userId);

        if ($account->customer_id !== null) {
            // A deleted customer can orphan the account: the relation resolves
            // null while the id column still carries the forensic link, so fall
            // back to a detached stub instead of dropping the id.
            $customer = $account->customer
                ?? (new Customer)->newFromBuilder(['id' => $account->customer_id]);

            $recorder->activity($action, $customer, $details, $description, null, $userId);
        }
    }

    /**
     * @throws RuntimeException when $account->status is not in $allowed
     */
    private function assertStatus(HostingAccount $account, array $allowed, string $actionLabel): void
    {
        if (! in_array($account->status, $allowed, true)) {
            throw new RuntimeException(
                "Hosting account #{$account->id} cannot be {$actionLabel} from status '{$account->status}'."
            );
        }
    }

    /**
     * Apply the status transition and write the audit trail atomically.
     * The optional $before hook runs first inside the same transaction, so
     * a failure there (e.g. IP pool exhaustion on activation) rolls back
     * both the transition and the audit trail.
     */
    private function mutate(HostingAccount $account, string $action, string $description, array $attributes, array $details = [], ?Closure $before = null): void
    {
        DB::transaction(function () use ($account, $action, $description, $attributes, $details, $before) {
            if ($before !== null) {
                $before();
            }

            $account->update($attributes);
            $this->audit($account, $action, $description, $details);
        });
    }

    /**
     * Whether this product is a manual compute product whose IP lease is
     * intentionally deferred until the VM is built.
     *
     * Delegates to the single home in ProvisioningDispatcher.
     */
    private function isManualComputeProduct(?Product $product): bool
    {
        try {
            return app(ProvisioningDispatcher::class)->isManualComputeProduct($product);
        } catch (\Throwable) {
            return ComputeTemplateCatalog::supports(
                trim((string) ($product?->provisioning_module ?? '')),
            );
        }
    }

    /**
     * Lease the IPs the product declares when a fresh (pending -> active)
     * activation needs them. The product's flags drive the leases:
     * require_public_ip pulls a 'public' network_type subnet address and
     * require_private_ip a 'private' one — any product type can require
     * either or both. Reactivations from suspended keep the lease they
     * already hold (account is no longer pending).
     *
     * IP leasing is best-effort: a pool that has no free address is logged
     * and skipped — activation still proceeds, and the admin assigns IPs
     * from the hosting page (pull-ip / assign-ips).
     *
     * This method is public so the deferred Hyper-V manual provisioner can
     * lease IPs at VM-build time when the account moves from pending.
     */
    public function leaseIpForActivation(HostingAccount $account): void
    {
        if ($account->status !== self::STATUS_PENDING) {
            return;
        }

        $product = $account->product;

        if (! $product?->requiresIp()) {
            return;
        }

        $assignment = app(IpAssignmentService::class);

        if ($product->requiresPublicIp()) {
            try {
                $assignment->assignNextAvailable($account, networkType: 'public');
            } catch (NoAvailableIpException $e) {
                AppLog::provisioning()->warning('Public IP pool exhausted during activation — IP assigned later from the hosting page.', [
                    'hosting_account_id' => $account->id,
                    'product' => $product->name,
                ]);
            }
        }

        if ($product->requiresPrivateIp()) {
            try {
                $assignment->assignNextAvailable($account, networkType: 'private');
            } catch (NoAvailableIpException $e) {
                AppLog::provisioning()->warning('Private IP pool exhausted during activation — IP assigned later from the hosting page.', [
                    'hosting_account_id' => $account->id,
                    'product' => $product->name,
                ]);
            }
        }
    }

    private function normalizeReason(?string $reason): ?string
    {
        return $reason !== null && trim($reason) !== '' ? trim($reason) : null;
    }
}
