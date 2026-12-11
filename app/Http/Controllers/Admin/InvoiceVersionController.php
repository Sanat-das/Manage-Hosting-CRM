<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Services\Billing\InvoiceRestoreService;
use App\Services\Exports\CsvStreamService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invoice version history and restore.
 *
 * Route contract: routes/admin/billing.php
 * Permission gates: invoices.view for the history, invoices.edit for restore
 *
 * The history is an immutable legal record: no version is ever updated or
 * deleted, and the restore path does not rewrite it either. A restore applies
 * an earlier version to the invoice and appends a new restored version, so the
 * history keeps growing instead of being replaced.
 */
class InvoiceVersionController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Invoice $invoice): View
    {
        $this->authorize('view', $invoice);

        $invoice->loadMissing('customer');

        $versions = InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->with('actor')
            ->orderByDesc('version')
            ->paginate(self::PER_PAGE);

        $totals = InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->selectRaw('COUNT(*) as version_count, MAX(version) as latest_version, MAX(created_at) as latest_change_at, COALESCE(SUM(tax_impact), 0) as tax_impact, COALESCE(SUM(payment_impact), 0) as payment_impact')
            ->first();

        $summary = [
            'versions' => (int) ($totals?->version_count ?? 0),
            'latest_version' => (int) ($totals?->latest_version ?? 0),
            'latest_at' => $totals?->latest_change_at !== null ? Carbon::parse($totals->latest_change_at) : null,
            'tax_impact' => (float) ($totals?->tax_impact ?? 0),
            'payment_impact' => (float) ($totals?->payment_impact ?? 0),
        ];

        return view('admin.invoices.history', compact('invoice', 'versions', 'summary'));
    }

    public function compare(Invoice $invoice, InvoiceVersion $version): View
    {
        $this->authorize('view', $invoice);

        abort_unless((int) $version->invoice_id === (int) $invoice->id, 404);

        $version->loadMissing('actor');

        $previous = InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->where('version', '<', $version->version)
            ->orderByDesc('version')
            ->first();

        return view('admin.invoices.history-compare', [
            'invoice' => $invoice,
            'version' => $version,
            'previous' => $previous,
            'before' => $previous?->snapshot ?? [],
            'after' => $version->snapshot,
        ]);
    }

    public function restorePreview(Invoice $invoice, InvoiceVersion $version): View
    {
        $this->authorize('update', $invoice);
        $this->authorize('restore', $invoice);

        abort_unless((int) $version->invoice_id === (int) $invoice->id, 404);

        $preview = app(InvoiceRestoreService::class)->preview($invoice, $version);

        return view('admin.invoices.history-restore', [
            'invoice' => $invoice,
            'version' => $version,
            'preview' => $preview,
        ]);
    }

    /**
     * Apply a previous version as a new version.
     *
     * The service throws a ValidationException for a blocked restore (latest
     * version, blocked amounts, unfinancial invoice date); Laravel redirects
     * back with those errors, so the preview page explains what went wrong.
     */
    public function restore(Request $request, Invoice $invoice, InvoiceVersion $version): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize('restore', $invoice);

        abort_unless((int) $version->invoice_id === (int) $invoice->id, 404);

        $validated = $request->validate([
            'restore_amounts' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        app(InvoiceRestoreService::class)->restore(
            $invoice,
            $version,
            (bool) ($validated['restore_amounts'] ?? false),
            $validated['reason'],
            $request->user(),
        );

        return redirect()
            ->route('admin.invoices.history', $invoice)
            ->with('success', 'Version '.$version->version.' restored into a new version.');
    }

    public function export(Invoice $invoice): StreamedResponse
    {
        $this->authorize('view', $invoice);

        $filename = 'invoice-'.$invoice->invoice_no.'-history-'.now()->format('Y-m-d_His').'.csv';

        $headers = [
            'Version',
            'Change Type',
            'Reason',
            'Actor',
            'Created At',
            'Tax Impact',
            'Payment Impact',
            'Accounting Impact',
            'Changed Fields',
        ];

        /** @var CsvStreamService $csv */
        $csv = app(CsvStreamService::class);

        return $csv->stream($filename, $headers, function ($handle) use ($invoice): void {
            InvoiceVersion::query()
                ->where('invoice_id', $invoice->id)
                ->with('actor')
                ->orderBy('version')
                ->chunk(CsvStreamService::chunkSize(), function ($versions) use ($handle): void {
                    foreach ($versions as $version) {
                        $changedFields = $version->changed_fields;

                        fputcsv($handle, [
                            $version->version,
                            $this->csvSafe($version->change_type),
                            $this->csvSafe($version->reason),
                            $this->csvSafe($version->actor?->name),
                            $this->csvSafe($version->created_at?->format('Y-m-d H:i:s')),
                            number_format((float) $version->tax_impact, 2, '.', ''),
                            number_format((float) $version->payment_impact, 2, '.', ''),
                            number_format((float) $version->accounting_impact, 2, '.', ''),
                            $this->csvSafe(is_array($changedFields) ? implode(', ', array_keys($changedFields)) : ''),
                        ]);
                    }
                });
        });
    }

    /**
     * A CSV string cell a spreadsheet cannot evaluate as a formula.
     *
     * Excel and Sheets treat a cell starting with =, +, -, @, tab or CR as a
     * formula, so a reason or actor name could execute when the export is
     * opened. A leading single quote keeps the value literal text; numeric
     * cells are left untouched.
     */
    private function csvSafe(?string $value): string
    {
        $value ??= '';

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
