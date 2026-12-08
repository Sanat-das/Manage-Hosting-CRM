<?php

use App\Modules\Cpanel\Cpanel;
use App\Modules\DirectAdmin\DirectAdmin;
use App\Modules\HyperV\HyperV;
use App\Modules\Plesk\Plesk;
use App\Modules\Proxmox\Proxmox;
use App\Modules\Ssl\Ssl;
use App\Modules\Virtualizor\Virtualizor;

/**
 * Built-in server integrations — always available, no activation step.
 *
 * Add a class under app/Modules/<Name>/ implementing
 * App\Contracts\Integrations\Capabilities\ProvisioningModule (plus
 * TestableServerModule when it can act as a server type), then add an entry
 * here. Server modules use group panel|virtualization|compute; a service-only
 * module with no Server row (SSL certificates) uses 'service'.
 */
return [
    'builtins' => [
        'cpanel' => [
            'class' => Cpanel::class,
            'name' => 'cPanel/WHM Provisioning',
            'group' => 'panel',
            'description' => '',
            'product_types' => ['shared_hosting', 'reseller_hosting'],
        ],
        'plesk' => [
            'class' => Plesk::class,
            'name' => 'Plesk Provisioning',
            'group' => 'panel',
            'description' => '',
            'product_types' => ['shared_hosting', 'reseller_hosting'],
        ],
        'directadmin' => [
            'class' => DirectAdmin::class,
            'name' => 'DirectAdmin Provisioning',
            'group' => 'panel',
            'description' => '',
            'product_types' => ['shared_hosting', 'reseller_hosting'],
        ],
        'virtualizor' => [
            'class' => Virtualizor::class,
            'name' => 'Virtualizor Provisioning',
            'group' => 'virtualization',
            'description' => '',
            'product_types' => ['vps'],
        ],
        'hyperv' => [
            'class' => HyperV::class,
            'name' => 'Hyper-V Compute',
            'group' => 'virtualization',
            'description' => '',
            'product_types' => ['vps', 'dedicated'],
        ],
        'proxmox' => [
            'class' => Proxmox::class,
            'name' => 'Proxmox VE',
            'group' => 'virtualization',
            'description' => 'Proxmox VE QEMU/KVM virtual machines.',
            'product_types' => ['vps', 'dedicated'],
        ],
        'ssl' => [
            'class' => Ssl::class,
            'name' => 'SSL Certificate Provisioning',
            'group' => 'service',
            'description' => 'Issues and manages SSL certificates through a provider API.',
            'product_types' => ['ssl_certificate'],
        ],
    ],
];
