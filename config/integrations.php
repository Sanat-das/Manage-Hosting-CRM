<?php

use App\Modules\Cpanel\Cpanel;
use App\Modules\DirectAdmin\DirectAdmin;
use App\Modules\HyperV\HyperV;
use App\Modules\Plesk\Plesk;
use App\Modules\Proxmox\Proxmox;
use App\Modules\Virtualizor\Virtualizor;

/**
 * Built-in server integrations — always available, no activation step.
 *
 * Add a class under app/Modules/<Name>/ implementing
 * App\Contracts\Integrations\Capabilities\ProvisioningModule (plus
 * TestableServerModule when it can act as a server type), then add an entry
 * here. `group` must be one of panel|virtualization|compute.
 */
return [
    'builtins' => [
        'cpanel' => [
            'class' => Cpanel::class,
            'name' => 'cPanel/WHM Provisioning',
            'group' => 'panel',
            'description' => '',
        ],
        'plesk' => [
            'class' => Plesk::class,
            'name' => 'Plesk Provisioning',
            'group' => 'panel',
            'description' => '',
        ],
        'directadmin' => [
            'class' => DirectAdmin::class,
            'name' => 'DirectAdmin Provisioning',
            'group' => 'panel',
            'description' => '',
        ],
        'virtualizor' => [
            'class' => Virtualizor::class,
            'name' => 'Virtualizor Provisioning',
            'group' => 'virtualization',
            'description' => '',
        ],
        'hyperv' => [
            'class' => HyperV::class,
            'name' => 'Hyper-V Compute',
            'group' => 'virtualization',
            'description' => '',
        ],
        'proxmox' => [
            'class' => Proxmox::class,
            'name' => 'Proxmox VE',
            'group' => 'virtualization',
            'description' => 'Proxmox VE QEMU/KVM virtual machines.',
        ],
    ],
];
