<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The read-only invoice version history screen: the list, the side-by-side
 * comparison and the CSV export. No restore path is exposed here.
 */
final class InvoiceVersionHistoryUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_with_the_view_permission_sees_the_history_page_with_versions_and_reasons(): void
    {
        $invoice = $this->invoiceWithHistory();

        $response = $this->actingAsUser(['invoices.view'])->get(route('admin.invoices.history', $invoice));

        $response->assertOk();
        $response->assertSeeText($invoice->invoice_no);
        $response->assertSeeText('Invoice created');
        $response->assertSeeText('Corrected the amount');
        $response->assertSee('v2', false);
        $response->assertSee(route('admin.invoices.history.compare', [$invoice, $this->version($invoice, 2)]), false);
        $response->assertSee(route('admin.invoices.history.export', $invoice), false);
    }

    public function test_the_invoice_show_page_links_to_the_history(): void
    {
        $invoice = $this->invoiceWithHistory();

        $this->actingAsUser(['invoices.view'])
            ->get(route('admin.invoices.show', $invoice))
            ->assertOk()
            ->assertSee(route('admin.invoices.history', $invoice), false);
    }

    public function test_a_user_without_the_view_permission_is_forbidden(): void
    {
        $invoice = $this->invoiceWithHistory();

        $this->actingAsUser(['invoices.create'])
            ->get(route('admin.invoices.history', $invoice))
            ->assertForbidden();

        $this->actingAsUser(['invoices.create'])
            ->get(route('admin.invoices.history.export', $invoice))
            ->assertForbidden();
    }

    public function test_compare_shows_the_before_and_after_value_of_a_changed_field(): void
    {
        $invoice = $this->invoiceWithHistory();

        $response = $this->actingAsUser(['invoices.view'])
            ->get(route('admin.invoices.history.compare', [$invoice, $this->version($invoice, 2)]));

        $response->assertOk();
        $response->assertSeeText('invoice.status');
        $response->assertSeeText('draft');
        $response->assertSeeText('sent');
    }

    public function test_a_version_belonging_to_another_invoice_returns_404(): void
    {
        $invoice = $this->invoiceWithHistory();
        $otherInvoice = $this->invoiceWithHistory();

        $this->actingAsUser(['invoices.view'])
            ->get(route('admin.invoices.history.compare', [$invoice, $this->version($otherInvoice, 1)]))
            ->assertNotFound();
    }

    public function test_export_streams_a_csv_with_the_version_rows(): void
    {
        $invoice = $this->invoiceWithHistory();

        $response = $this->actingAsUser(['invoices.view'])->get(route('admin.invoices.history.export', $invoice));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString($invoice->invoice_no, (string) $response->headers->get('Content-Disposition'));

        $csv = ltrim($response->streamedContent(), "\xEF\xBB\xBF");
        $rows = array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|\r/', $csv))));

        $this->assertCount(3, $rows);
        $this->assertSame(
            ['Version', 'Change Type', 'Reason', 'Actor', 'Created At', 'Tax Impact', 'Payment Impact', 'Accounting Impact', 'Changed Fields'],
            str_getcsv($rows[0]),
        );

        $first = str_getcsv($rows[1]);
        $second = str_getcsv($rows[2]);

        $this->assertSame(['1', 'created'], array_slice($first, 0, 2));
        $this->assertSame('Invoice created', $first[2]);
        $this->assertSame(['2', 'edited'], array_slice($second, 0, 2));
        $this->assertSame('Corrected the amount', $second[2]);
    }

    public function test_export_neutralizes_formula_injection_in_string_cells(): void
    {
        $invoice = $this->invoiceWithHistory();

        $formula = '=HYPERLINK("http://evil.example","click")';

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->put(route('admin.invoices.update', $invoice), [
                'status' => Invoice::STATUS_SENT,
                'due_date' => $invoice->due_date->toDateString(),
                'edit_reason' => $formula,
                'items' => [
                    ['id' => $invoice->items()->sole()->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.0],
                ],
            ])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $response = $this->get(route('admin.invoices.history.export', $invoice));

        $response->assertOk();

        $csv = ltrim($response->streamedContent(), "\xEF\xBB\xBF");
        $rows = array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|\r/', $csv))));

        $reasons = array_map(
            fn (string $row): string => str_getcsv($row)[2],
            array_slice($rows, 1),
        );

        // The formula leaves as inert text, apostrophe-prefixed…
        $this->assertContains("'".$formula, $reasons);

        // …and no cell starts with it as a live formula any more.
        foreach ($rows as $row) {
            foreach (str_getcsv($row) as $cell) {
                $this->assertFalse(
                    str_starts_with((string) $cell, '=HYPERLINK'),
                    'Raw formula cell exported: '.$cell,
                );
            }
        }
    }

    /**
     * History is read-only apart from one scoped restore POST that appends a
     * new version. There is still no route that updates or deletes history.
     */
    public function test_version_history_registers_read_routes_and_a_scoped_restore_post(): void
    {
        $historyRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'admin.invoices.history'))
            ->keyBy(fn ($route): string => (string) $route->getName());

        $this->assertCount(5, $historyRoutes);

        foreach ($historyRoutes as $name => $route) {
            $expected = $name === 'admin.invoices.history.restore' ? ['POST'] : ['GET'];

            $this->assertSame($expected, array_values(array_diff($route->methods(), ['HEAD'])), "Unexpected methods on {$name}");
        }

        $this->assertFalse(Route::has('admin.invoices.history.update'));
        $this->assertFalse(Route::has('admin.invoices.history.destroy'));
        $this->assertFalse(Route::has('admin.invoices.history.store'));
    }

    /**
     * An invoice with a created version and one edited version carrying a
     * reason and a real field diff.
     */
    private function invoiceWithHistory(): Invoice
    {
        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $this->customer()->id,
            'amount' => 100.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00, 'total' => 100.00],
        ]);

        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 100.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => $invoice->due_date->toDateString(),
        ], [
            ['id' => $invoice->items()->sole()->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00],
        ], null, 'Corrected the amount');

        return $invoice->fresh();
    }

    private function version(Invoice $invoice, int $version): InvoiceVersion
    {
        return InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->where('version', $version)
            ->firstOrFail();
    }

    /**
     * A panel user holding exactly the given permissions.
     *
     * The seeded viewer role already carries invoices.view, so the role's
     * permissions are reset to the requested set to keep each test exact.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsUser(array $permissions): self
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);

        $permissionIds = [];

        foreach ($permissions as $name) {
            $permissionIds[] = Permission::firstOrCreate(
                ['name' => $name],
                ['label' => ucfirst(str_replace('.', ' ', $name))],
            )->id;
        }

        $role->permissions()->sync($permissionIds);

        $user->assignRole('viewer');

        return $this->actingAs($user);
    }

    private function customer(): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
        ]);
    }
}
