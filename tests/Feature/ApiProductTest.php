<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductOptionGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The products API reuses ProductRequest, so it must persist the same payload
 * the admin form does instead of silently dropping validated fields.
 */
final class ApiProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_persists_the_full_payload_and_attaches_option_groups(): void
    {
        $group = ProductOptionGroup::create(['name' => 'CPU', 'key' => 'cpu', 'type' => 'number']);

        $this->actingAsApi($this->apiUser())
            ->postJson('/api/products', [
                'name' => 'API Plan',
                'billing_cycle' => 'monthly',
                'provisioning_module' => 'manual',
                'product_type' => 'other',
                'status' => 'active',
                'gst_type' => 'standard',
                'quantity_behaviour' => 'scaling',
                'recurring_cycles_limit' => 3,
                'auto_terminate_value' => 10,
                'auto_terminate_unit' => 'days',
                'prorata_enabled' => true,
                'prorata_date' => 5,
                'require_public_ip' => true,
                'pricing' => ['monthly' => ['price' => '10.00', 'setup_fee' => '1.00']],
                'option_groups' => [
                    $group->id => ['selected' => true, 'unit_pricing' => ['monthly' => '2.00']],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.product_type', 'other')
            ->assertJsonPath('data.quantity_behaviour', 'scaling')
            ->assertJsonPath('data.require_public_ip', true);

        $product = Product::where('name', 'API Plan')->sole();

        $this->assertSame('scaling', $product->quantity_behaviour);
        $this->assertSame(3, $product->recurring_cycles_limit);
        $this->assertSame(10, $product->auto_terminate_value);
        $this->assertSame('days', $product->auto_terminate_unit);
        $this->assertTrue((bool) $product->prorata_enabled);
        $this->assertSame(5, (int) $product->prorata_date);
        $this->assertTrue((bool) $product->require_public_ip);
        $this->assertDatabaseHas('product_option_group_product', [
            'product_id' => $product->id,
            'option_group_id' => $group->id,
        ]);
    }

    private function apiUser(): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->assignRole('admin');

        return $user;
    }

    private function actingAsApi(User $user): self
    {
        $token = $user->createToken('test-token')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    }
}
