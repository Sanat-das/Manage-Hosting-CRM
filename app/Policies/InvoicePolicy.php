<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

/**
 * Who may act on an invoice.
 *
 * The routes already carry the coarse gates (invoices.view / invoices.create
 * / invoices.edit), but a middleware string is not an authority: nothing
 * checks it when an invoice is reached by another path, and nothing says
 * what the decision was. This policy is the single place the answer lives,
 * and the controller asks it on every write.
 */
class InvoicePolicy
{
    public function view(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoices.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('invoices.create');
    }

    /**
     * Editing an invoice.
     *
     * The permission is the whole decision: an invoice is a document of
     * record for the customer it belongs to, and the customer is not
     * reassignable here (the edit form does not offer it).
     */
    public function update(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoices.edit');
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoices.delete');
    }

    /**
     * Editing the money fields of an invoice that already carries payments.
     *
     * Such an edit reconciles the new amounts against money already recorded,
     * so it is a higher-risk ability than the plain update above.
     */
    public function editPaid(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.edit_paid');
    }

    /**
     * Reassigning the invoice to another customer.
     */
    public function changeCustomer(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.change_customer');
    }

    /**
     * Restoring a previous version of the invoice as a new version.
     */
    public function restore(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.restore');
    }

    /**
     * Issuing or applying a credit note against the invoice.
     */
    public function creditNote(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.credit_note');
    }

    /**
     * Issuing or applying a debit note against the invoice.
     */
    public function debitNote(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.debit_note');
    }

    /**
     * Changing the invoice's statutory tax state: recording or cancelling
     * its IRN, or recording its GSTR-1 entry.
     */
    public function changeTax(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('invoice.change_tax');
    }
}
