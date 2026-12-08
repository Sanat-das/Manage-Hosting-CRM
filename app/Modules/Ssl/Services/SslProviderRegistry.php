<?php

declare(strict_types=1);

namespace App\Modules\Ssl\Services;

use App\Modules\Ssl\Contracts\SslProvider;
use App\Modules\Ssl\Providers\CustomHttpSslProvider;
use Throwable;

/**
 * The certificate-authority drivers the SSL module can use.
 *
 * Built once per process: 'none' is the explicit unconfigured choice, and
 * every other entry is a provider class resolved through the container.
 * Adding an authority means registering it here (or from a service provider)
 * with a slug and a label the product config select can show.
 */
final class SslProviderRegistry
{
    /** @var array<string, array{label: string, class: class-string<SslProvider>}> */
    private array $providers = [
        'custom' => ['label' => 'Custom HTTP API', 'class' => CustomHttpSslProvider::class],
    ];

    /**
     * @param  class-string<SslProvider>  $class
     */
    public function register(string $slug, string $label, string $class): void
    {
        $slug = strtolower(trim($slug));

        if ($slug === '' || $slug === 'none') {
            return;
        }

        $this->providers[$slug] = ['label' => $label, 'class' => $class];
    }

    /**
     * Select options: the explicit "not configured" choice first.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = ['none' => 'Not configured'];

        foreach ($this->providers as $slug => $provider) {
            $options[$slug] = $provider['label'];
        }

        return $options;
    }

    public function has(string $slug): bool
    {
        return isset($this->providers[strtolower(trim($slug))]);
    }

    /**
     * The provider driver for a slug, or null when unconfigured/unknown.
     */
    public function make(string $slug, array $config = []): ?SslProvider
    {
        $slug = strtolower(trim($slug));
        $entry = $this->providers[$slug] ?? null;

        if ($entry === null) {
            return null;
        }

        try {
            $instance = app($entry['class']);
        } catch (Throwable) {
            return null;
        }

        return $instance instanceof SslProvider ? $instance : null;
    }
}
