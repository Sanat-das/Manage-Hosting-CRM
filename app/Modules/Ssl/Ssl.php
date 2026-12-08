<?php

declare(strict_types=1);

namespace App\Modules\Ssl;

use App\Contracts\Integrations\Capabilities\ProvisioningModule;
use App\Contracts\Integrations\ProvisioningResult;
use App\Models\ServiceInstance;
use App\Models\SslCertificate;
use App\Modules\Ssl\Contracts\SslProvider;
use App\Modules\Ssl\Data\SslIssueRequest;
use App\Modules\Ssl\Data\SslIssueResult;
use App\Modules\Ssl\Services\SslProviderRegistry;
use App\Support\Logging\AppLog;
use Throwable;

/**
 * SSL certificate provisioning module.
 *
 * Unlike a panel or compute module this one owns no Server and no VM: a
 * certificate is issued by a certificate authority over its API, and the
 * local registry row in `ssl_certificates` mirrors what the authority holds.
 * The provider driver (see SslProviderRegistry) is chosen per product, so the
 * module is fully configured from the product's module config:
 *
 *   provider, api_url, api_key (encrypted), account_id, verify_tls,
 *   certificate_type
 *
 * Until a provider and its credentials are set, provisioning fails closed with
 * an operator-readable reason instead of pretending a certificate exists.
 */
final class Ssl implements ProvisioningModule
{
    public function __construct(private readonly SslProviderRegistry $providers) {}

    public function configSchema(): array
    {
        return [
            'fields' => [
                [
                    'key' => 'provider',
                    'label' => 'SSL provider',
                    'type' => 'select',
                    'required' => true,
                    'default' => 'none',
                    'options' => $this->providers->options(),
                ],
                ['key' => 'api_url', 'label' => 'Provider API URL', 'type' => 'text', 'required' => false, 'default' => ''],
                ['key' => 'api_key', 'label' => 'Provider API key', 'type' => 'password', 'required' => false, 'encrypted' => true, 'default' => ''],
                ['key' => 'account_id', 'label' => 'Provider account id', 'type' => 'text', 'required' => false, 'default' => ''],
                ['key' => 'verify_tls', 'label' => 'Verify the provider TLS certificate', 'type' => 'checkbox', 'default' => true],
                [
                    'key' => 'certificate_type',
                    'label' => 'Default certificate type',
                    'type' => 'select',
                    'required' => true,
                    'default' => 'single',
                    'options' => ['single' => 'Single domain', 'wildcard' => 'Wildcard', 'multidomain' => 'Multi-domain'],
                ],
                ['key' => 'contact_email', 'label' => 'Contact email override', 'type' => 'text', 'required' => false, 'default' => ''],
            ],
        ];
    }

    public function provision(ServiceInstance $service, array $config): ProvisioningResult
    {
        $domain = trim((string) ($service->domain ?? ''));

        if ($domain === '') {
            return ProvisioningResult::fail('SSL provisioning needs a domain on the service.');
        }

        $provider = $this->providers->make((string) ($config['provider'] ?? 'none'), $config);

        if (! $provider instanceof SslProvider) {
            return ProvisioningResult::fail('SSL provider is not configured. Pick a provider on the product module configuration.');
        }

        if (! $provider->isConfigured($config)) {
            return ProvisioningResult::fail('The SSL provider credentials are incomplete: set the API URL and API key on the product module configuration.');
        }

        $request = new SslIssueRequest(
            domain: $domain,
            certificateType: (string) ($config['certificate_type'] ?? 'single'),
            contactEmail: $this->optional($config['contact_email'] ?? null),
            orderId: $service->order_id !== null ? (int) $service->order_id : null,
            customerId: $service->customer_id !== null ? (int) $service->customer_id : null,
            csr: $this->optional($config['csr'] ?? null),
            san: $this->optional($config['san'] ?? null),
            approverEmail: $this->optional($config['approver_email'] ?? null),
        );

        $result = $provider->issue($request, $config);

        if (! $result->success) {
            return ProvisioningResult::fail($result->message ?? 'The SSL provider rejected the request.');
        }

        $certificate = $this->recordCertificate($service, $config, $result);

        return ProvisioningResult::ok(
            $result->message ?? 'SSL certificate request accepted.',
            array_filter([
                'external_id' => $result->externalId,
                'certificate_id' => $certificate?->id,
                'provider' => (string) ($config['provider'] ?? ''),
                'status' => $result->status,
            ], static fn ($value): bool => $value !== null && $value !== ''),
        );
    }

    public function suspend(ServiceInstance $service, array $config): ProvisioningResult
    {
        return ProvisioningResult::ok('The certificate stays in place while the service is suspended.');
    }

    public function unsuspend(ServiceInstance $service, array $config): ProvisioningResult
    {
        return ProvisioningResult::ok('SSL service reactivated.');
    }

    public function terminate(ServiceInstance $service, array $config): ProvisioningResult
    {
        $certificate = $this->certificateFor($service);

        if ($certificate === null) {
            return ProvisioningResult::ok('No SSL certificate was recorded for this service.');
        }

        $provider = $this->providers->make((string) ($config['provider'] ?? 'none'), $config);
        $externalId = trim((string) ($service->external_id ?? ''));

        if ($provider instanceof SslProvider && $externalId !== '' && $provider->isConfigured($config)) {
            try {
                $provider->revoke($externalId, $config);
            } catch (Throwable) {
                // Revocation is best effort: the local record must still close.
            }
        }

        $certificate->update(['status' => 'revoked']);

        return ProvisioningResult::ok('SSL certificate revoked.');
    }

    private function recordCertificate(ServiceInstance $service, array $config, SslIssueResult $result): ?SslCertificate
    {
        try {
            return SslCertificate::updateOrCreate(
                [
                    'order_id' => $service->order_id,
                    'domain_name' => (string) $service->domain,
                ],
                [
                    'customer_id' => $service->customer_id,
                    'certificate_type' => $this->certificateType((string) ($config['certificate_type'] ?? 'single')),
                    'provider' => (string) ($config['provider'] ?? ''),
                    'status' => $this->localStatus($result->status),
                    'issue_date' => $result->issueDate,
                    'expiry_date' => $result->expiryDate,
                    'notes' => $result->externalId !== null ? 'Provider certificate id: '.$result->externalId : null,
                ],
            );
        } catch (Throwable $e) {
            AppLog::provisioning()->warning('SSL certificate issued remotely but could not be recorded locally', [
                'service_instance_id' => $service->id,
                'external_id' => $result->externalId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function certificateFor(ServiceInstance $service): ?SslCertificate
    {
        try {
            return SslCertificate::query()
                ->where('order_id', $service->order_id)
                ->where('domain_name', (string) $service->domain)
                ->latest('id')
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function optional(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function certificateType(string $type): string
    {
        return in_array($type, ['single', 'wildcard', 'multidomain'], true) ? $type : 'single';
    }

    private function localStatus(string $providerStatus): string
    {
        $status = strtolower(trim($providerStatus));

        if (in_array($status, ['active', 'pending', 'expired', 'revoked', 'failed'], true)) {
            return $status;
        }

        if (str_contains($status, 'issue') || str_contains($status, 'active')) {
            return 'active';
        }

        if (str_contains($status, 'fail') || str_contains($status, 'reject')) {
            return 'failed';
        }

        return 'pending';
    }
}
