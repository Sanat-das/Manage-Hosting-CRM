<?php

namespace Tests\Feature;

use App\Models\Datacenter;
use App\Models\Device;
use App\Models\DeviceType;
use App\Models\Manufacturer;
use App\Models\Rack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevicePickerPopupTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_returns_envelope_with_expected_key_order_and_null_relations(): void
    {
        $bare = $this->makeDevice([
            'asset_tag' => 'PICKER-A-001',
            'serial_number' => null,
            'device_type_id' => null,
        ]);
        $manufacturer = Manufacturer::factory()->create(['name' => 'Acme Networks']);
        $deviceType = DeviceType::factory()->create([
            'manufacturer_id' => $manufacturer->id,
            'model' => 'Shelf-48',
            'category' => 'switch',
        ]);
        $datacenter = $this->makeDatacenter('Primary DC');
        $rack = $this->makeRack($datacenter, 'Rack 12');
        $linked = $this->makeDevice([
            'asset_tag' => 'PICKER-B-002',
            'model' => 'Edge-1',
            'device_type_id' => $deviceType->id,
            'datacenter_id' => $datacenter->id,
            'rack_id' => $rack->id,
            'status' => 'installed',
        ]);

        $response = $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search'))
            ->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('has_more', false);

        $this->assertSame(
            [$bare->id, $linked->id],
            collect($response->json('results'))->pluck('id')->all(),
        );
        $this->assertSame([
            'id', 'asset_tag', 'serial_number', 'model', 'manufacturer_name',
            'datacenter_name', 'rack_name', 'device_type_name', 'category',
            'status', 'status_label',
        ], array_keys($response->json('results.0')));

        $this->assertSame('PICKER-A-001', $response->json('results.0.asset_tag'));
        $this->assertNull($response->json('results.0.serial_number'));
        $this->assertNull($response->json('results.0.manufacturer_name'));
        $this->assertNull($response->json('results.0.datacenter_name'));
        $this->assertNull($response->json('results.0.rack_name'));
        $this->assertNull($response->json('results.0.device_type_name'));
        $this->assertNull($response->json('results.0.category'));
        $this->assertSame('in_stock', $response->json('results.0.status'));
        $this->assertSame('In stock', $response->json('results.0.status_label'));

        $this->assertSame('Acme Networks', $response->json('results.1.manufacturer_name'));
        $this->assertSame('Primary DC', $response->json('results.1.datacenter_name'));
        $this->assertSame('Rack 12', $response->json('results.1.rack_name'));
        $this->assertSame('Shelf-48', $response->json('results.1.device_type_name'));
        $this->assertSame('switch', $response->json('results.1.category'));
        $this->assertSame('Installed', $response->json('results.1.status_label'));
    }

    public function test_search_matches_asset_tag_serial_number_model_vendor_and_manufacturer_name(): void
    {
        $manufacturer = Manufacturer::factory()->create(['name' => 'Acme Networks']);
        $deviceType = DeviceType::factory()->create(['manufacturer_id' => $manufacturer->id]);
        $target = $this->makeDevice([
            'asset_tag' => 'TAG-UNIQUE-1',
            'serial_number' => 'SN-UNIQUE-1',
            'model' => 'Model-Unique-1',
            'vendor' => 'Vendor-Unique-1',
            'device_type_id' => $deviceType->id,
        ]);
        $this->makeDevice([
            'asset_tag' => 'OTHER-DEVICE',
            'serial_number' => 'SN-OTHER',
            'model' => 'Model-Other',
            'vendor' => 'Vendor-Other',
        ]);

        foreach (['TAG-UNIQUE-1', 'SN-UNIQUE-1', 'Model-Unique-1', 'Vendor-Unique-1', 'Acme Networks'] as $term) {
            $this->actingAsAdmin()
                ->get(route('admin.devices.picker-search', ['q' => $term]))
                ->assertOk()
                ->assertJsonCount(1, 'results')
                ->assertJsonPath('results.0.id', $target->id);
        }

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['q' => 'no-such-device']))
            ->assertOk()
            ->assertJsonCount(0, 'results')
            ->assertJsonPath('has_more', false);
    }

    public function test_datacenter_filter_returns_only_devices_in_that_datacenter(): void
    {
        $first = $this->makeDatacenter('DC One');
        $second = $this->makeDatacenter('DC Two');
        $inFirst = $this->makeDevice(['datacenter_id' => $first->id]);
        $this->makeDevice(['datacenter_id' => $second->id]);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['datacenter_id' => $first->id]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $inFirst->id);
    }

    public function test_rack_filter_returns_only_devices_in_that_rack(): void
    {
        $datacenter = $this->makeDatacenter('DC Racks');
        $rack = $this->makeRack($datacenter, 'Rack A');
        $inRack = $this->makeDevice(['rack_id' => $rack->id]);
        $this->makeDevice(['rack_id' => null]);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['rack_id' => $rack->id]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $inRack->id);
    }

    public function test_device_type_filter_returns_only_devices_of_that_type(): void
    {
        $wantedType = DeviceType::factory()->create(['model' => 'Wanted-Type']);
        $wanted = $this->makeDevice(['device_type_id' => $wantedType->id]);
        $this->makeDevice();

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['device_type_id' => $wantedType->id]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $wanted->id);
    }

    public function test_status_filter_returns_only_devices_with_that_status(): void
    {
        $installed = $this->makeDevice(['status' => 'installed']);
        $this->makeDevice(['status' => 'retired']);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['status' => 'installed']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $installed->id);
    }

    public function test_invalid_filter_values_are_ignored(): void
    {
        $first = $this->makeDevice();
        $second = $this->makeDevice();

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', [
                'datacenter_id' => 'not-a-number',
                'rack_id' => 'not-a-number',
                'device_type_id' => 'not-a-number',
                'exclude_id' => 'not-a-number',
                'status' => 'not-a-status',
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'results');

        $this->assertSame(
            [$first->id, $second->id],
            collect($this->actingAsAdmin()
                ->get(route('admin.devices.picker-search'))
                ->json('results'))->pluck('id')->all(),
        );
    }

    public function test_exclude_id_omits_the_selected_device(): void
    {
        $first = $this->makeDevice(['asset_tag' => 'PICKER-EX-1']);
        $second = $this->makeDevice(['asset_tag' => 'PICKER-EX-2']);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['exclude_id' => $first->id]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $second->id);
    }

    public function test_limit_is_clamped_and_has_more_reports_a_full_page(): void
    {
        for ($index = 1; $index <= 11; $index++) {
            $this->makeDevice(['asset_tag' => "PICKER-LIMIT-{$index}"]);
        }

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['limit' => 10]))
            ->assertOk()
            ->assertJsonCount(10, 'results')
            ->assertJsonPath('has_more', true);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['limit' => 1000]))
            ->assertOk()
            ->assertJsonCount(11, 'results')
            ->assertJsonPath('has_more', false);

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search', ['limit' => 1]))
            ->assertOk()
            ->assertJsonCount(10, 'results')
            ->assertJsonPath('has_more', true);
    }

    public function test_requires_devices_view_permission(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'sales']))
            ->get(route('admin.devices.picker-search'))
            ->assertForbidden();
    }

    public function test_soft_deleted_devices_are_excluded(): void
    {
        $active = $this->makeDevice(['asset_tag' => 'PICKER-LIVE-1']);
        $trashed = $this->makeDevice(['asset_tag' => 'PICKER-DEAD-1']);
        $trashed->delete();

        $this->actingAsAdmin()
            ->get(route('admin.devices.picker-search'))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $active->id);
    }

    private function actingAsAdmin(): self
    {
        return $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeDevice(array $attributes = []): Device
    {
        static $sequence = 0;
        $sequence++;

        return Device::create(array_merge([
            'asset_tag' => "PICKER-DEV-{$sequence}",
            'serial_number' => "PICKER-SN-{$sequence}",
            'device_type_id' => DeviceType::factory()->create()->id,
            'status' => 'in_stock',
        ], $attributes));
    }

    private function makeDatacenter(string $name): Datacenter
    {
        static $sequence = 0;
        $sequence++;

        return Datacenter::create([
            'name' => $name,
            'code' => "PDC{$sequence}",
        ]);
    }

    private function makeRack(Datacenter $datacenter, string $name): Rack
    {
        return Rack::create([
            'datacenter_id' => $datacenter->id,
            'name' => $name,
        ]);
    }
}
