<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Disable stale product_module links and detach option groups only they required.
 *
 * The Details tab's `products.provisioning_module` is the single module
 * selector, but the per-save ProvisioningModuleLinker only disables stale
 * *builtin* links when a product is saved. Links from earlier selections
 * (including non-provisioning plugin modules such as rdp-console) therefore
 * stay enabled and keep imposing their required option keys.
 *
 * This one-time cleanup, per product:
 * - disables every enabled link whose module is not the Details selection,
 *   keeping the link rows and their config,
 * - detaches only the option groups whose key was required by the disabled
 *   links and is no longer required by the Details selection or another
 *   still-enabled link.
 */
return new class extends Migration
{
    /**
     * Snapshot of App\Services\Provisioning\ModuleRequiredOptions::MAP at the
     * time of this migration. Copied verbatim rather than referenced so a
     * later MAP change cannot silently alter this one-time cleanup.
     *
     * @var array<string, list<string>>
     */
    private const REQUIRED_KEYS = [
        'hyperv' => ['cpu', 'ram', 'disk'],
        'virtualizor' => ['cpu', 'ram', 'disk'],
        'proxmox' => ['cpu', 'ram', 'disk'],
        'cpanel' => ['plan'],
        'plesk' => ['plan'],
        'directadmin' => ['plan'],
        'ssh-console' => [],
        'rdp-console' => [],
        'snmp-monitor' => [],
        'manual' => [],
        'custom' => [],
    ];

    public function up(): void
    {
        foreach (['products', 'product_module', 'product_option_group_product', 'product_option_groups'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        $now = now();

        // One transaction for the whole cleanup: the migration is not
        // reversible, so a mid-run failure must not leave links disabled
        // while their released option pivots stay attached (a rerun would
        // see no enabled stale links and could never finish the job).
        DB::transaction(function () use ($now): void {
            $products = DB::table('products')->orderBy('id')->get(['id', 'provisioning_module']);

            foreach ($products as $product) {
                $selected = strtolower(trim((string) ($product->provisioning_module ?? '')));

                $links = DB::table('product_module')
                    ->where('product_id', $product->id)
                    ->get(['id', 'module_slug', 'enabled']);

                $staleIds = [];
                $staleSlugs = [];

                foreach ($links as $link) {
                    if (! $link->enabled) {
                        continue;
                    }

                    $slug = strtolower(trim((string) ($link->module_slug ?? '')));

                    if ($slug === $selected) {
                        continue;
                    }

                    $staleIds[] = (int) $link->id;
                    $staleSlugs[] = $slug;
                }

                if ($staleIds === []) {
                    continue;
                }

                // Keep the rows and their config; only the enabled flag goes off.
                DB::table('product_module')
                    ->whereIn('id', $staleIds)
                    ->update(['enabled' => false, 'updated_at' => $now]);

                $releasedKeys = $this->requiredKeysFor($staleSlugs);

                $stillEnabledSlugs = DB::table('product_module')
                    ->where('product_id', $product->id)
                    ->where('enabled', true)
                    ->pluck('module_slug')
                    ->all();

                $stillRequiredKeys = $this->requiredKeysFor(array_merge([$selected], $stillEnabledSlugs));

                $toDetach = array_values(array_diff($releasedKeys, $stillRequiredKeys));

                if ($toDetach === []) {
                    continue;
                }

                $pivotRows = DB::table('product_option_group_product as pivot')
                    ->join('product_option_groups as groups', 'groups.id', '=', 'pivot.option_group_id')
                    ->where('pivot.product_id', $product->id)
                    ->get(['pivot.id as pivot_id', 'groups.key as group_key']);

                $detachIds = [];

                foreach ($pivotRows as $row) {
                    $key = strtolower(trim((string) ($row->group_key ?? '')));

                    if ($key !== '' && in_array($key, $toDetach, true)) {
                        $detachIds[] = (int) $row->pivot_id;
                    }
                }

                if ($detachIds !== []) {
                    // Detaching the pivot is the approved detach; FK cascades
                    // handle the link's child tables.
                    DB::table('product_option_group_product')->whereIn('id', $detachIds)->delete();
                }
            }
        });
    }

    /**
     * Not reversible: the deleted option-group pivots cannot be reconstructed
     * from what remains, and the stale links are meant to stay disabled.
     * Same precedent as 2026_11_07_000001_backfill_missing_roles.
     */
    public function down(): void
    {
        //
    }

    /**
     * Union of the required option keys for the given module slugs.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function requiredKeysFor(array $slugs): array
    {
        $keys = [];

        foreach ($slugs as $slug) {
            $canonical = strtolower(trim((string) $slug));

            foreach (self::REQUIRED_KEYS[$canonical] ?? [] as $key) {
                if (! in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }
};
