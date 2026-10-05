<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Inventoros shipment of an imported Amazon order: whether it
 * was confirmed to Amazon (confirmShipment), so it is confirmed exactly
 * once however often the shipment's hooks fire or the sweep runs. The
 * unique (connection, shipment) key is what makes that hold under
 * concurrent workers.
 *
 * shipment_id and order_id point at core records; deleting either removes
 * the row (nothing is left to confirm).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_amazon_shipment_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('plg_amazon_connections')->cascadeOnDelete();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('amazon_order_id', 40);
            $table->string('package_reference_id', 64);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->json('package')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'shipment_id'], 'plg_amazon_ship_conn_shipment_uq');
            $table->index(['connection_id', 'status'], 'plg_amazon_ship_conn_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_amazon_shipment_confirmations');
    }
};
