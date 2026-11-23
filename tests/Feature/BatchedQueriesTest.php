<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Device;
use App\Models\DeviceType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Tag;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BatchedQueriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetScopedInstances();

        $ref = new \ReflectionClass(AppSettings::class);
        $prop = $ref->getProperty('cache');
        $prop->setValue(null, null);
    }

    /**
     * @param  callable(): mixed  $action
     * @return list<array{query: string, bindings: array<int, mixed>, time: float}>
     */
    private function captureQueries(callable $action): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $action();
        } finally {
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return $queries;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function actingAsAdminWith(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => $name]);
            $role->permissions()->syncWithoutDetaching($permission->id);
        }
        $user->assignRole('admin');
        $this->actingAs($user);

        return $user;
    }

    public function test_deleting_a_tag_batches_asset_reads_and_preserves_audit_rows(): void
    {
        $this->actingAsAdminWith(['devices.view', 'devices.manage']);

        $tag = Tag::factory()->create(['name' => 'Disposable']);
        $keptTag = Tag::factory()->create(['name' => 'Kept']);

        $assets = [];
        foreach (range(1, 3) as $i) {
            $asset = Device::create([
                'asset_tag' => 'BATCH-'.$i,
                'device_type_id' => (int) DeviceType::factory()->create(['category' => 'server'])->id,
            ]);
            $asset->tags()->attach([$tag->id, $keptTag->id]);
            $assets[] = $asset;
        }

        $response = null;
        $queries = $this->captureQueries(function () use (&$response, $tag): void {
            $response = $this->delete(route('admin.tags.destroy', $tag));
        });

        $response->assertRedirect(route('admin.tags.index'));

        $perAssetSelects = collect($queries)
            ->filter(fn (array $q): bool => str_contains($q['query'], 'from "devices"')
                && str_contains($q['query'], 'where "id" =')
                && str_contains($q['query'], 'limit 1'))
            ->count();
        $this->assertSame(0, $perAssetSelects, 'Per-asset Device::find() queries must be replaced by the loaded collection.');

        $this->assertDatabaseMissing('tags', ['id' => $tag->id]);
        foreach ($assets as $asset) {
            $this->assertDatabaseMissing('taggables', ['tag_id' => $tag->id, 'taggable_id' => $asset->id]);
            $this->assertDatabaseHas('taggables', ['tag_id' => $keptTag->id, 'taggable_id' => $asset->id]);
            $this->assertDatabaseHas('audit_log', [
                'entity_type' => 'device',
                'entity_id' => $asset->id,
                'action' => 'tags_updated',
            ]);
        }
    }

    public function test_settings_update_batches_legacy_old_value_lookups_and_keeps_audit_diff(): void
    {
        $this->actingAsAdminWith(['settings.view', 'settings.manage']);

        foreach ([
            'quote_prefix' => 'Q-OLD',
            'auto_generate_invoice' => '0',
            'due_days' => '15',
            'ticket_next_number' => '7',
        ] as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['setting_key' => $key],
                ['setting_value' => $value]
            );
        }
        AppSettings::flush();

        $response = null;
        $queries = $this->captureQueries(function () use (&$response): void {
            $response = $this->post(route('admin.settings.update'), [
                'active_tab' => 'billing',
                'settings' => [
                    'quote_prefix' => 'Q-NEW',
                    'auto_generate_invoice' => '1',
                    'due_days' => '30',
                    'ticket_next_number' => '8',
                ],
            ]);
        });

        $response->assertRedirect(route('admin.settings.index', ['tab' => 'billing']));

        $perKeySelects = collect($queries)
            ->filter(fn (array $q): bool => preg_match('/select\s+["`]?setting_value["`]?\s+from\s+["`]?settings["`]?/i', $q['query']) === 1)
            ->count();
        $this->assertSame(0, $perKeySelects, 'Per-key legacy value() selects must be replaced by one whereIn lookup.');

        $batchedSelects = collect($queries)
            ->filter(fn (array $q): bool => str_contains(
                $q['query'],
                'select "setting_value", "setting_key" from "settings" where "setting_key" in ('
            ))
            ->count();
        $this->assertSame(1, $batchedSelects, 'Exactly one batched legacy-settings lookup expected.');

        $audit = DB::table('activity_log')->where('action', 'settings.updated')->orderByDesc('id')->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->metadata, true)['changes'];
        $this->assertSame(['old' => 'Q-OLD', 'new' => 'Q-NEW'], $changes['quote_prefix']);
        $this->assertSame(['old' => '0', 'new' => '1'], $changes['auto_generate_invoice']);
        $this->assertSame(['old' => '15', 'new' => '30'], $changes['due_days']);
        $this->assertSame(['old' => '7', 'new' => '8'], $changes['ticket_next_number']);

        $this->assertDatabaseHas('settings', ['setting_key' => 'quote_prefix', 'setting_value' => 'Q-NEW']);
    }

    public function test_server_show_batches_usage_record_reads_and_keeps_consumption_totals(): void
    {
        $this->actingAsAdminWith(['hosting.view']);

        $server = Server::create([
            'name' => 'Batch Usage Server',
            'ip_address' => '192.0.2.210',
            'server_type' => 'cpanel',
            'status' => 'active',
            'connection_status' => 'connected',
        ]);
        $service = ServiceInstance::create([
            'customer_id' => Customer::create([
                'user_id' => User::factory()->create()->id,
                'status' => 'active',
            ])->id,
            'server_id' => $server->id,
            'service_tag' => 'BATCH-'.random_int(100000, 999999),
            'username' => 'batchuser',
            'domain' => 'batch.test',
            'provisioning_method' => 'cpanel',
            'status' => 'active',
        ]);

        $resourceTypeId = (int) DB::table('resource_types')->value('id');
        $dayOne = now()->startOfMonth()->addDay()->toDateTimeString();
        $dayTwo = now()->startOfMonth()->addDays(2)->toDateTimeString();
        DB::table('usage_records')->insert([
            ['service_id' => $service->id, 'resource_type_id' => $resourceTypeId, 'metric' => 'license_seat_hours', 'value' => 100, 'unit' => 'seats', 'recorded_at' => $dayOne, 'created_at' => now()],
            ['service_id' => $service->id, 'resource_type_id' => $resourceTypeId, 'metric' => 'license_seat_hours', 'value' => 50, 'unit' => 'seats', 'recorded_at' => $dayTwo, 'created_at' => now()],
            ['service_id' => $service->id, 'resource_type_id' => $resourceTypeId, 'metric' => 'iops', 'value' => 300, 'unit' => 'ops', 'recorded_at' => $dayTwo, 'created_at' => now()],
        ]);

        $response = null;
        $queries = $this->captureQueries(function () use (&$response, $server): void {
            $response = $this->get(route('admin.servers.show', $server));
        });

        $response->assertOk();

        $perMetricSelects = collect($queries)
            ->filter(fn (array $q): bool => str_contains($q['query'], 'from "usage_records"')
                && str_contains($q['query'], 'order by "recorded_at" desc'))
            ->count();
        $this->assertSame(1, $perMetricSelects, 'Per-metric usage queries must be batched into one.');

        $response->assertSee('usage:license_seat_hours', false);
        $response->assertSee('150 seats', false);
        $response->assertSee('usage:iops', false);
        $response->assertSee('300 ops', false);
    }

    public function test_server_show_caps_recent_usage_rows_per_metric_in_sql(): void
    {
        $this->actingAsAdminWith(['hosting.view']);

        $server = Server::create([
            'name' => 'Cap Usage Server',
            'ip_address' => '192.0.2.211',
            'server_type' => 'cpanel',
            'status' => 'active',
            'connection_status' => 'connected',
        ]);
        $service = ServiceInstance::create([
            'customer_id' => Customer::create([
                'user_id' => User::factory()->create()->id,
                'status' => 'active',
            ])->id,
            'server_id' => $server->id,
            'service_tag' => 'CAP-'.random_int(100000, 999999),
            'username' => 'capuser',
            'domain' => 'cap.test',
            'provisioning_method' => 'cpanel',
            'status' => 'active',
        ]);

        $resourceTypeId = (int) DB::table('resource_types')->value('id');
        $rows = [];
        foreach (['license_seat_hours' => 0, 'iops' => 100] as $metric => $offset) {
            foreach (range(1, 60) as $day) {
                $rows[] = [
                    'service_id' => $service->id,
                    'resource_type_id' => $resourceTypeId,
                    'metric' => $metric,
                    'value' => $offset + $day,
                    'unit' => 'units',
                    'recorded_at' => now()->startOfMonth()->addDays($day)->toDateTimeString(),
                    'created_at' => now(),
                ];
            }
        }
        DB::table('usage_records')->insert($rows);

        $response = null;
        $queries = $this->captureQueries(function () use (&$response, $server): void {
            $response = $this->get(route('admin.servers.show', $server));
        });

        $response->assertOk();

        $usageSelects = collect($queries)
            ->filter(fn (array $q): bool => str_contains($q['query'], 'from "usage_records"')
                && str_contains($q['query'], 'order by "recorded_at" desc'))
            ->count();
        $this->assertSame(1, $usageSelects, 'Exactly one capped usage query expected for both metrics.');

        // 50 most recent per metric: values 11..60 => 1775, values 111..160 => 6775.
        $response->assertSee('usage:license_seat_hours', false);
        $response->assertSee('1775 units', false);
        $response->assertSee('usage:iops', false);
        $response->assertSee('6775 units', false);

        // All 60 rows per metric would sum to 1830 / 7830 — the SQL cap must exclude the 10 oldest.
        $response->assertDontSee('1830 units', false);
        $response->assertDontSee('7830 units', false);
    }
}
