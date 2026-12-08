<?php

declare(strict_types=1);

namespace App\Modules\Ssl\Providers;

use App\Modules\Ssl\Contracts\SslProvider;
use App\Modules\Ssl\Data\SslIssueRequest;
use App\Modules\Ssl\Data\SslIssueResult;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Generic JSON-over-HTTP bridge for any certificate authority that can be
 * fronted by a small endpoint.
 *
 * Contract the remote endpoint must honour:
 *   POST   {api_url}/certificates
 *          Authorization: Bearer {api_key}; body = SslIssueRequest::toArray()
 *          -> 2xx JSON {id: string, status?: string, issued_at?: date,
 *                       expires_at?: date, message?: string}
 *   DELETE {api_url}/certificates/{id}
 *          Authorization: Bearer {api_key}; 2xx means revoked.
 *
 * A real authority with a different shape gets its own SslProvider driver;
 * nothing else in the module changes.
 */
final class CustomHttpSslProvider implements SslProvider
{
    public function isConfigured(array $config): bool
    {
        return trim((string) ($config['api_url'] ?? '')) !== ''
            && trim((string) ($config['api_key'] ?? '')) !== '';
    }

    public function issue(SslIssueRequest $request, array $config): SslIssueResult
    {
        try {
            $response = $this->client($config)
                ->post($this->baseUrl($config).'/certificates', $request->toArray());
        } catch (Throwable $e) {
            return SslIssueResult::fail('The SSL provider could not be reached: '.$e->getMessage());
        }

        if ($response->failed()) {
            return SslIssueResult::fail($this->errorMessage($response->json(), $response->status()));
        }

        $payload = $response->json();
        $id = is_array($payload) ? trim((string) ($payload['id'] ?? '')) : '';

        if ($id === '') {
            return SslIssueResult::fail('The SSL provider returned no certificate id.');
        }

        return SslIssueResult::ok(
            externalId: $id,
            status: (string) ($payload['status'] ?? 'pending'),
            issueDate: $this->date($payload['issued_at'] ?? null),
            expiryDate: $this->date($payload['expires_at'] ?? null),
            message: isset($payload['message']) ? (string) $payload['message'] : 'Certificate request accepted by the provider.',
            data: $payload,
        );
    }

    public function revoke(string $externalId, array $config): bool
    {
        if ($externalId === '' || ! $this->isConfigured($config)) {
            return false;
        }

        try {
            return $this->client($config)
                ->delete($this->baseUrl($config).'/certificates/'.rawurlencode($externalId))
                ->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function baseUrl(array $config): string
    {
        return rtrim(trim((string) ($config['api_url'] ?? '')), '/');
    }

    private function client(array $config): PendingRequest
    {
        return Http::withToken((string) ($config['api_key'] ?? ''))
            ->acceptJson()
            ->withOptions([
                'verify' => filter_var($config['verify_tls'] ?? true, FILTER_VALIDATE_BOOL),
            ]);
    }

    private function errorMessage(mixed $payload, int $status): string
    {
        $message = is_array($payload)
            ? trim((string) ($payload['message'] ?? $payload['error'] ?? ''))
            : '';

        return 'The SSL provider rejected the request'.($message !== '' ? ': '.$message : ' (HTTP '.$status.').');
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
