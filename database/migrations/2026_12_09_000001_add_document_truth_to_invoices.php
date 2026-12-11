<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Document-truth snapshots and the missing editable document fields on
 * sales invoices.
 *
 * An invoice is a document of record: the buyer it names, the seller it
 * states and the date it carries must not silently change when the
 * customer's profile or the company settings change afterwards. These
 * columns are copied onto the invoice when it is raised; the legacy rows are
 * backfilled from the master data as it stands today, which is the best
 * available approximation of what they stated. Seller fields, payment terms,
 * reference and remarks stay null on legacy rows so the views keep falling
 * back to the live settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->date('invoice_date')->nullable()->after('invoice_no')->index();
            $table->string('billing_name', 255)->nullable()->after('invoice_date');
            $table->string('billing_email', 255)->nullable()->after('billing_name');
            $table->text('billing_address')->nullable()->after('billing_email');
            $table->text('shipping_address')->nullable()->after('billing_address');
            $table->string('customer_gstin', 20)->nullable()->after('shipping_address');
            $table->string('seller_gstin', 20)->nullable()->after('customer_gstin');
            $table->string('seller_state_code', 2)->nullable()->after('seller_gstin');
            $table->string('payment_terms', 50)->nullable()->after('seller_state_code');
            $table->string('reference', 255)->nullable()->after('payment_terms');
            $table->text('remarks')->nullable()->after('reference');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->string('hsn_sac_code', 20)->nullable()->after('description');
        });

        $this->backfillDocumentTruth();
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'invoice_date')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex(['invoice_date']);
            });
        }

        $invoiceColumns = array_values(array_filter(
            [
                'invoice_date',
                'billing_name',
                'billing_email',
                'billing_address',
                'shipping_address',
                'customer_gstin',
                'seller_gstin',
                'seller_state_code',
                'payment_terms',
                'reference',
                'remarks',
            ],
            fn (string $column): bool => Schema::hasColumn('invoices', $column)
        ));

        if ($invoiceColumns !== []) {
            Schema::table('invoices', function (Blueprint $table) use ($invoiceColumns) {
                $table->dropColumn($invoiceColumns);
            });
        }

        if (Schema::hasColumn('invoice_items', 'hsn_sac_code')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                $table->dropColumn('hsn_sac_code');
            });
        }
    }

    /**
     * Fill the new snapshot columns of every existing invoice from the
     * customer/user master data. Plain per-row reads and updates in PHP keep
     * it portable across every supported driver (no MySQL-only joins).
     */
    private function backfillDocumentTruth(): void
    {
        DB::table('invoices')->chunkById(200, function ($invoices): void {
            foreach ($invoices as $invoice) {
                $customer = DB::table('customers')->where('id', $invoice->customer_id)->first();
                $user = $customer !== null
                    ? DB::table('users')->where('id', $customer->user_id)->first()
                    : null;

                $invoiceDate = $invoice->created_at !== null
                    ? Carbon::parse($invoice->created_at)->toDateString()
                    : Carbon::today()->toDateString();

                $billingName = trim(trim((string) ($user->first_name ?? '')).' '.trim((string) ($user->last_name ?? '')));

                if ($billingName === '') {
                    $billingName = trim((string) ($user->email ?? ''));
                }

                if ($billingName === '') {
                    $billingName = trim((string) ($customer->company ?? ''));
                }

                $addressParts = array_filter([
                    $user->address_line1 ?? null,
                    $user->address_line2 ?? null,
                    $user->city ?? null,
                    $user->state ?? null,
                    $user->postcode ?? null,
                    $user->country ?? null,
                ], fn ($part): bool => $part !== null && trim((string) $part) !== '');

                $billingAddress = $addressParts !== []
                    ? implode(', ', $addressParts)
                    : ($user->address ?? null);

                DB::table('invoices')->where('id', $invoice->id)->update([
                    'invoice_date' => $invoiceDate,
                    'billing_name' => $billingName !== '' ? $billingName : null,
                    'billing_email' => $user->email ?? null,
                    'billing_address' => $billingAddress,
                    'shipping_address' => $billingAddress,
                    'customer_gstin' => $customer->tax_id ?? null,
                ]);
            }
        });
    }
};
