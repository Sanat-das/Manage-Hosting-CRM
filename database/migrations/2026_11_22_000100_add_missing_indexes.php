<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->index('order_id');
            $table->index('server_id');
            $table->index('provisioning_adapter_id');
            $table->index('external_id');
        });

        Schema::table('hosting_accounts', function (Blueprint $table): void {
            $table->index('order_id');
            $table->index('panel_account_id');
        });

        Schema::table('domains', function (Blueprint $table): void {
            $table->index('order_id');
            $table->index('registrar_id');
            $table->index('subscription_id');
        });

        Schema::table('resource_allocations', function (Blueprint $table): void {
            $table->index('pool_id');
            $table->index('device_id');
        });

        Schema::table('racks', function (Blueprint $table): void {
            $table->index('datacenter_id');
        });

        Schema::table('resource_pools', function (Blueprint $table): void {
            $table->index('datacenter_id');
        });

        Schema::table('vlans', function (Blueprint $table): void {
            $table->index('subnet_id');
        });

        Schema::table('dns_records', function (Blueprint $table): void {
            $table->index('service_id');
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->index('product_id');
        });

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->index('invoice_item_id');
        });

        Schema::table('subscription_changes', function (Blueprint $table): void {
            $table->index('invoice_id');
        });

        Schema::table('chat_sessions', function (Blueprint $table): void {
            $table->index('customer_id');
            $table->index('operator_id');
        });

        Schema::table('panel_accounts', function (Blueprint $table): void {
            $table->index('external_id');
        });

        // Redundant: a unique index on the same column already enforces uniqueness.
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex('invoices_invoice_no_index');
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_ticket_no_index');
        });
    }

    public function down(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropIndex(['order_id']);
            $table->dropIndex(['server_id']);
            $table->dropIndex(['provisioning_adapter_id']);
            $table->dropIndex(['external_id']);
        });

        Schema::table('hosting_accounts', function (Blueprint $table): void {
            $table->dropIndex(['order_id']);
            $table->dropIndex(['panel_account_id']);
        });

        Schema::table('domains', function (Blueprint $table): void {
            $table->dropIndex(['order_id']);
            $table->dropIndex(['registrar_id']);
            $table->dropIndex(['subscription_id']);
        });

        Schema::table('resource_allocations', function (Blueprint $table): void {
            $table->dropIndex(['pool_id']);
            $table->dropIndex(['device_id']);
        });

        Schema::table('racks', function (Blueprint $table): void {
            $table->dropIndex(['datacenter_id']);
        });

        Schema::table('resource_pools', function (Blueprint $table): void {
            $table->dropIndex(['datacenter_id']);
        });

        Schema::table('vlans', function (Blueprint $table): void {
            $table->dropIndex(['subnet_id']);
        });

        Schema::table('dns_records', function (Blueprint $table): void {
            $table->dropIndex(['service_id']);
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropIndex(['product_id']);
        });

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropIndex(['invoice_item_id']);
        });

        Schema::table('subscription_changes', function (Blueprint $table): void {
            $table->dropIndex(['invoice_id']);
        });

        Schema::table('chat_sessions', function (Blueprint $table): void {
            $table->dropIndex(['customer_id']);
            $table->dropIndex(['operator_id']);
        });

        Schema::table('panel_accounts', function (Blueprint $table): void {
            $table->dropIndex(['external_id']);
        });

        // Restore the two redundant non-unique indexes removed in up().
        Schema::table('invoices', function (Blueprint $table): void {
            $table->index('invoice_no');
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->index('ticket_no');
        });
    }
};
