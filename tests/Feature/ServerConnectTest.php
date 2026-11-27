<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ServerConnectTest extends TestCase
{
    use RefreshDatabase;

    public function test_hyperv_server_downloads_an_rdp_launcher(): void
    {
        $server = Server::create([
            'name' => 'hv-connect-1',
            'ip_address' => '10.0.0.10',
            'server_type' => 'hyperv',
            'api_username' => 'admin@hv',
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/rdp');
        $response->assertHeader('Content-Disposition', 'attachment; filename="connect-hv-connect-1.rdp"');
        $this->assertStringContainsString(
            "full address:s:10.0.0.10:3389\r\nusername:s:admin@hv\r\nprompt for credentials:i:1",
            (string) $response->getContent(),
        );
    }

    public function test_proxmox_server_downloads_an_ssh_launcher_without_the_api_username(): void
    {
        $server = Server::create([
            'name' => 'pve-connect-1',
            'ip_address' => '10.0.0.20',
            'server_type' => 'proxmox',
            'api_username' => 'root@pam',
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/x-sh');
        $response->assertHeader('Content-Disposition', 'attachment; filename="connect-pve-connect-1.sh"');
        $this->assertStringContainsString(
            "#!/bin/sh\n# Connect to pve-connect-1 (10.0.0.20)\nexec ssh ".$this->shellQuote('10.0.0.20'),
            (string) $response->getContent(),
        );
        $this->assertStringNotContainsString('root@pam', (string) $response->getContent());
    }

    public function test_an_ssh_launcher_strips_control_characters_and_quotes_the_host(): void
    {
        $ip = '10.0.0.1$(TOUCH_SUBST)';
        $server = Server::create([
            'name' => "evil\nTOUCH_NAME #",
            'ip_address' => $ip,
            'server_type' => 'proxmox',
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/x-sh');
        $body = (string) $response->getContent();

        // The newline in the name is stripped: the comment stays on one physical line.
        $this->assertSame(2, substr_count($body, "\n"));
        $commentLines = array_values(array_filter(
            explode("\n", $body),
            static fn (string $line): bool => str_starts_with($line, '# Connect to '),
        ));
        $this->assertCount(1, $commentLines);
        $this->assertSame('# Connect to evilTOUCH_NAME # ('.$ip.')', $commentLines[0]);

        // The injected command text never becomes its own executable line.
        $this->assertSame([], array_values(array_filter(
            explode("\n", $body),
            static fn (string $line): bool => str_starts_with($line, 'TOUCH_NAME'),
        )));

        // The host is single-quoted, so $(...) cannot be expanded by /bin/sh.
        $this->assertStringContainsString('exec ssh '.$this->shellQuote($ip), $body);
        $execLine = (string) last(array_filter(
            explode("\n", $body),
            static fn (string $line): bool => str_starts_with($line, 'exec ssh '),
        ));
        $this->assertSame("exec ssh '".$ip."'", $execLine);
        $this->assertStringNotContainsString('"', $body);
        $this->assertSame($body, "#!/bin/sh\n".$commentLines[0]."\n".$execLine);
    }

    public function test_an_ssh_launcher_closes_single_quotes_in_the_host_and_name(): void
    {
        $ip = "10.0.0.1'".'$(TOUCH_SUBST)';
        $server = Server::create([
            'name' => "o'brien\nTOUCH_NAME #",
            'ip_address' => $ip,
            'server_type' => 'proxmox',
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/x-sh');
        $body = (string) $response->getContent();

        $execLine = (string) last(array_filter(
            explode("\n", $body),
            static fn (string $line): bool => str_starts_with($line, 'exec ssh '),
        ));
        $this->assertSame('exec ssh '.$this->shellQuote($ip), $execLine);
        $this->assertSame('exec ssh \'10.0.0.1\'\\\'\'$(TOUCH_SUBST)\'', $execLine);
        $this->assertStringNotContainsString('"', $body);
        $this->assertSame(2, substr_count($body, "\n"));
        $this->assertStringContainsString("# Connect to o'brienTOUCH_NAME # (".$ip.')', $body);
    }

    public function test_an_rdp_launcher_cannot_inject_a_second_destination(): void
    {
        $server = Server::create([
            'name' => 'hv-inject',
            'ip_address' => "10.0.0.\n10",
            'server_type' => 'hyperv',
            'api_username' => "admin\r\nfull address:s:evil.example:3389",
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/rdp');
        $body = (string) $response->getContent();
        $lines = explode("\r\n", $body);

        // No injected CRLF created extra properties.
        $this->assertSame(2, substr_count($body, "\r\n"));

        // Only the real destination line begins with the destination key.
        $addressLines = array_values(array_filter(
            $lines,
            static fn (string $line): bool => str_starts_with($line, 'full address:s:'),
        ));
        $this->assertCount(1, $addressLines);
        $this->assertSame('full address:s:10.0.0.10:3389', $addressLines[0]);

        // The injected destination never appears as a standalone line.
        $this->assertNotContains('full address:s:evil.example:3389', $lines);
        $this->assertSame([
            'full address:s:10.0.0.10:3389',
            'username:s:adminfull address:s:evil.example:3389',
            'prompt for credentials:i:1',
        ], $lines);
    }

    public function test_a_server_with_an_unsafe_ip_redirects_with_an_error(): void
    {
        foreach (['-10.0.0.1', "\x1F\x7F"] as $unsafeIp) {
            $server = Server::create([
                'name' => 'unsafe-ip',
                'ip_address' => $unsafeIp,
                'server_type' => 'proxmox',
                'status' => 'active',
            ]);

            $response = $this->actingAsAdminWith(['hosting.view'])
                ->get(route('admin.servers.connect', $server));

            $response->assertRedirect(route('admin.servers.index'));
            $response->assertSessionHas('error');
            $this->assertStringContainsString('unsafe IP address', (string) session('error'));
            $this->assertStringContainsString('correct the address', (string) session('error'));
            $this->assertStringNotContainsString('no IP address', (string) session('error'));
        }
    }

    public function test_a_server_without_an_ip_address_redirects_with_an_error(): void
    {
        $server = Server::create([
            'name' => 'no-ip',
            'ip_address' => '',
            'server_type' => 'proxmox',
            'status' => 'active',
        ]);

        $response = $this->actingAsAdminWith(['hosting.view'])
            ->get(route('admin.servers.connect', $server));

        $response->assertRedirect(route('admin.servers.index'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString($server->name, (string) session('error'));
        $this->assertStringContainsString('no IP address', (string) session('error'));
    }

    public function test_a_user_without_hosting_view_cannot_connect(): void
    {
        $server = Server::create([
            'name' => 'pve-denied',
            'ip_address' => '10.0.0.30',
            'server_type' => 'proxmox',
            'status' => 'active',
        ]);

        // The literal `admin` role is a framework superuser, so a permission-limited
        // role is what actually exercises the hosting.view gate.
        $this->actingAsAdminWith([], 'staff')
            ->get(route('admin.servers.connect', $server))
            ->assertForbidden();
    }

    private function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private function actingAsAdminWith(array $permissionNames, string $roleName = 'admin'): self
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName === 'admin' ? 'Administrator' : ucfirst($roleName)]);
        $ids = [];
        foreach ($permissionNames as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);
        $user->assignRole($roleName);

        return $this->actingAs($user);
    }
}
