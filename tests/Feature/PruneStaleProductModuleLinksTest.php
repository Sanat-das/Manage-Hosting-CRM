<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProductOptionGroup;
use App\Models\ProductOptionGroupProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026_12_09_000004_prune_stale_product_module_links: disables every enabled
 * product_module link that does not match the Details-tab provisioning module
 * (including console plugin modules), keeps the link rows and their config,
 * and detaches only the option groups whose key was required by the disabled
 * links and is no longer required by the Details selection or another
 * still-enabled link.
 */
class PruneStaleProductModuleLinksTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_09_000004_prune_stale_product_module_links.php');

        $migration->up();
    }

    private function makeProduct(string $provisioningModule): Product
    {
        return Product::create([
            'name' => 'Prune Product '.uniqid(),
            'price' => 100,
            'provisioning_module' => $provisioningModule,
        ]);
    }

    private function makeLink(Product $product, string $slug, array $config = []): ProductModule
    {
        return ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => $slug,
            'enabled' => true,
            'config' => $config,
        ]);
    }

    private function attachGroup(Product $product, string $key): ProductOptionGroupProduct
    {
        $group = ProductOptionGroup::create([
            'name' => ucfirst($key).' Group '.uniqid(),
            'key' => $key,
            'type' => 'number',
        ]);

        return ProductOptionGroupProduct::create([
            'product_id' => $product->id,
            'option_group_id' => $group->id,
        ]);
    }

    private function linkEnabled(int $linkId): bool
    {
        return (bool) DB::table('product_module')->where('id', $linkId)->value('enabled');
    }

    private function pivotExists(int $pivotId): bool
    {
        return DB::table('product_option_group_product')->where('id', $pivotId)->exists();
    }

    public function test_disables_stale_builtin_and_console_links_and_detaches_only_their_exclusive_groups(): void
    {
        $product = $this->makeProduct('cpanel');

        $cpanel = $this->makeLink($product, 'cpanel');
        $proxmox = $this->makeLink($product, 'proxmox', ['cpu' => 2]);
        $rdpConsole = $this->makeLink($product, 'rdp-console');

        $plan = $this->attachGroup($product, 'plan');
        $cpu = $this->attachGroup($product, 'cpu');
        $ram = $this->attachGroup($product, 'ram');
        $disk = $this->attachGroup($product, 'disk');

        // Same cpu group attached to a second product that is unaffected:
        // guards the destructive delete against cross-product leakage.
        $otherProduct = $this->makeProduct('proxmox');
        $this->makeLink($otherProduct, 'proxmox');
        $sharedCpu = ProductOptionGroupProduct::create([
            'product_id' => $otherProduct->id,
            'option_group_id' => $cpu->option_group_id,
        ]);

        $this->runMigration();

        $this->assertTrue($this->linkEnabled($cpanel->id));
        $this->assertFalse($this->linkEnabled($proxmox->id));
        $this->assertFalse($this->linkEnabled($rdpConsole->id));

        // Link rows (and their config) are kept, only the flag is turned off.
        $this->assertSame(3, DB::table('product_module')->where('product_id', $product->id)->count());
        $this->assertSame(
            ['cpu' => 2],
            json_decode((string) DB::table('product_module')->where('id', $proxmox->id)->value('config'), true),
        );

        // plan is still required by the Details selection; cpu/ram/disk were
        // required only by the disabled proxmox link.
        $this->assertTrue($this->pivotExists($plan->id));
        $this->assertFalse($this->pivotExists($cpu->id));
        $this->assertFalse($this->pivotExists($ram->id));
        $this->assertFalse($this->pivotExists($disk->id));

        // The second product's pivot on the same group survives.
        $this->assertTrue($this->pivotExists($sharedCpu->id));

        // Only the pivot is detached; the catalog group itself survives.
        $this->assertTrue(ProductOptionGroup::whereKey($cpu->option_group_id)->exists());
    }

    public function test_key_required_by_both_a_stale_and_a_kept_link_is_not_detached(): void
    {
        $product = $this->makeProduct('hyperv');

        $hyperv = $this->makeLink($product, 'hyperv');
        $proxmox = $this->makeLink($product, 'proxmox');

        $cpu = $this->attachGroup($product, 'cpu');

        $this->runMigration();

        $this->assertTrue($this->linkEnabled($hyperv->id));
        $this->assertFalse($this->linkEnabled($proxmox->id));

        // cpu was released by the stale proxmox link but is still required by
        // the kept hyperv link.
        $this->assertTrue($this->pivotExists($cpu->id));
    }

    public function test_details_selection_keys_count_even_without_an_enabled_link_for_it(): void
    {
        $product = $this->makeProduct('proxmox');

        $cpanel = $this->makeLink($product, 'cpanel');
        $hyperv = $this->makeLink($product, 'hyperv');

        $plan = $this->attachGroup($product, 'plan');
        $cpu = $this->attachGroup($product, 'cpu');

        $this->runMigration();

        $this->assertFalse($this->linkEnabled($cpanel->id));
        $this->assertFalse($this->linkEnabled($hyperv->id));

        // plan was required only by the disabled cpanel link.
        $this->assertFalse($this->pivotExists($plan->id));
        // cpu was released by the stale hyperv link but is required by the
        // Details selection, even though no proxmox link exists: dropping the
        // selection from the still-required union would detach it.
        $this->assertTrue($this->pivotExists($cpu->id));
    }

    public function test_running_up_twice_is_a_no_op_the_second_time(): void
    {
        $product = $this->makeProduct('cpanel');

        $cpanel = $this->makeLink($product, 'cpanel');
        $proxmox = $this->makeLink($product, 'proxmox');

        $this->attachGroup($product, 'plan');
        $this->attachGroup($product, 'cpu');

        $this->runMigration();

        $pivotsAfterFirst = DB::table('product_option_group_product')->orderBy('id')->pluck('id')->all();

        // A second run must not touch already-disabled rows.
        DB::table('product_module')->where('enabled', false)->update(['updated_at' => '2000-01-01 00:00:00']);

        $this->runMigration();

        $this->assertTrue($this->linkEnabled($cpanel->id));
        $this->assertFalse($this->linkEnabled($proxmox->id));
        $this->assertSame(
            '2000-01-01 00:00:00',
            DB::table('product_module')->where('id', $proxmox->id)->value('updated_at'),
        );
        $this->assertSame($pivotsAfterFirst, DB::table('product_option_group_product')->orderBy('id')->pluck('id')->all());
    }
}
