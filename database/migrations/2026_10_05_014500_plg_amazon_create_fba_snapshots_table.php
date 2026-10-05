<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The latest Fulfillment by Amazon inventory summary per seller SKU, for
 * display and reports. One row per (connection, SKU), replaced on every
 * FBA read. These quantities are Amazon's, held in Amazon's fulfillment
 * centres: they never change Inventoros stock unless the connection
 * reconciles them into a warehouse dedicated to FBA (opt-in).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_amazon_fba_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('plg_amazon_connections')->cascadeOnDelete();
            $table->string('marketplace_id', 20);
            $table->string('seller_sku', 191);
            $table->string('asin', 20)->nullable();
            $table->string('fn_sku', 20)->nullable();
            $table->string('condition', 40)->nullable();
            $table->string('product_name', 255)->nullable();
            $table->integer('fulfillable')->default(0);
            $table->integer('inbound_working')->default(0);
            $table->integer('inbound_shipped')->default(0);
            $table->integer('inbound_receiving')->default(0);
            $table->integer('reserved')->default(0);
            $table->integer('unfulfillable')->default(0);
            $table->integer('researching')->default(0);
            $table->integer('total')->default(0);
            $table->timestamp('amazon_updated_at')->nullable();
            $table->timestamp('captured_at');
            $table->timestamp('reconciled_at')->nullable();
            $table->integer('reconciled_quantity')->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'seller_sku'], 'plg_amazon_fba_conn_sku_uq');
            $table->index(['organization_id', 'captured_at'], 'plg_amazon_fba_org_captured_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_amazon_fba_snapshots');
    }
};
