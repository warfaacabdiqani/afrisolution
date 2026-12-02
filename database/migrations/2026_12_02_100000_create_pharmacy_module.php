<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->unsignedBigInteger('pharmacy_purchase_sequence')->default(0);
            $t->unsignedBigInteger('pharmacy_sale_sequence')->default(0);
        });

        Schema::table('medications', function (Blueprint $t) {
            $t->string('sku', 60)->nullable()->after('dosage_form');
            $t->string('barcode', 80)->nullable()->after('sku');
            $t->string('category', 100)->nullable()->after('barcode');
            $t->string('unit', 50)->default('unit')->after('category');
            $t->decimal('reorder_level', 12, 2)->nullable()->after('unit');
            $t->decimal('default_cost_price', 12, 2)->nullable()->after('reorder_level');
            $t->decimal('default_selling_price', 12, 2)->nullable()->after('default_cost_price');
            $t->boolean('track_inventory')->default(true)->after('default_selling_price');
            $t->boolean('is_controlled')->default(false)->after('track_inventory');
            $t->unique(['tenant_id', 'sku']);
        });

        Schema::create('pharmacy_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('medication_id');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
            $t->foreign(['tenant_id', 'medication_id'])->references(['tenant_id', 'id'])->on('medications')->restrictOnDelete();
            $t->string('batch_number', 80)->nullable();
            $t->date('expiry_date')->nullable();
            $t->decimal('quantity_received', 12, 2);
            $t->decimal('quantity_on_hand', 12, 2);
            $t->decimal('unit_cost', 12, 2)->default(0);
            $t->decimal('selling_price', 12, 2)->nullable();
            $t->string('status', 20)->default('active');
            $t->timestamp('received_at')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'branch_id', 'medication_id', 'status', 'expiry_date'], 'pharmacy_batches_fefo_idx');
        });

        Schema::create('pharmacy_stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('medication_id');
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
            $t->foreign(['tenant_id', 'medication_id'])->references(['tenant_id', 'id'])->on('medications')->restrictOnDelete();
            $t->foreign(['tenant_id', 'batch_id'])->references(['tenant_id', 'id'])->on('pharmacy_batches')->restrictOnDelete();
            $t->string('movement_type', 30);
            $t->decimal('quantity_delta', 12, 2);
            $t->decimal('balance_after', 12, 2);
            $t->string('reference_type', 50)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->text('reason')->nullable();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'branch_id', 'medication_id', 'created_at'], 'pharmacy_movements_lookup_idx');
        });

        Schema::create('pharmacy_suppliers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('code', 40)->nullable();
            $t->string('contact_name', 150)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->text('address')->nullable();
            $t->string('tax_number', 80)->nullable();
            $t->string('status', 20)->default('active');
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'code']);
        });

        Schema::create('pharmacy_purchases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('supplier_id');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
            $t->foreign(['tenant_id', 'supplier_id'])->references(['tenant_id', 'id'])->on('pharmacy_suppliers')->restrictOnDelete();
            $t->string('purchase_number', 50);
            $t->string('supplier_invoice_no', 80)->nullable();
            $t->date('order_date');
            $t->date('received_date')->nullable();
            $t->string('status', 30)->default('draft');
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'purchase_number']);
            $t->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('pharmacy_purchase_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('purchase_id');
            $t->unsignedBigInteger('medication_id');
            $t->foreign(['tenant_id', 'purchase_id'])->references(['tenant_id', 'id'])->on('pharmacy_purchases')->restrictOnDelete();
            $t->foreign(['tenant_id', 'medication_id'])->references(['tenant_id', 'id'])->on('medications')->restrictOnDelete();
            $t->decimal('ordered_quantity', 12, 2);
            $t->decimal('received_quantity', 12, 2)->default(0);
            $t->decimal('unit_cost', 12, 2);
            $t->decimal('selling_price', 12, 2)->nullable();
            $t->string('batch_number', 80)->nullable();
            $t->date('expiry_date')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'purchase_id']);
        });

        Schema::create('pharmacy_sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('patient_id');
            $t->unsignedBigInteger('prescription_id')->nullable();
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
            $t->foreign(['tenant_id', 'patient_id'])->references(['tenant_id', 'id'])->on('patients')->restrictOnDelete();
            $t->foreign(['tenant_id', 'prescription_id'])->references(['tenant_id', 'id'])->on('prescriptions')->restrictOnDelete();
            $t->string('sale_number', 50);
            $t->date('sale_date');
            $t->string('status', 20)->default('draft');
            $t->string('currency', 3);
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->decimal('discount', 12, 2)->default(0);
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'sale_number']);
            $t->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('pharmacy_sale_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('sale_id');
            $t->unsignedBigInteger('medication_id')->nullable();
            $t->foreign(['tenant_id', 'sale_id'])->references(['tenant_id', 'id'])->on('pharmacy_sales')->restrictOnDelete();
            $t->foreign(['tenant_id', 'medication_id'])->references(['tenant_id', 'id'])->on('medications')->restrictOnDelete();
            $t->foreignId('prescription_item_id')->nullable()->constrained('prescription_items')->restrictOnDelete();
            $t->string('description', 255);
            $t->decimal('quantity', 12, 2);
            $t->decimal('unit_price', 12, 2);
            $t->decimal('line_total', 12, 2);
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'sale_id']);
        });

        Schema::create('pharmacy_dispense_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('medication_id');
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
            $t->foreign(['tenant_id', 'medication_id'])->references(['tenant_id', 'id'])->on('medications')->restrictOnDelete();
            $t->foreign(['tenant_id', 'batch_id'])->references(['tenant_id', 'id'])->on('pharmacy_batches')->restrictOnDelete();
            $t->foreignId('prescription_item_id')->nullable()->constrained('prescription_items')->restrictOnDelete();
            $t->unsignedBigInteger('sale_item_id')->nullable();
            $t->foreign(['tenant_id', 'sale_item_id'])->references(['tenant_id', 'id'])->on('pharmacy_sale_items')->restrictOnDelete();
            $t->decimal('quantity', 12, 2);
            $t->decimal('unit_cost', 12, 2)->default(0);
            $t->decimal('unit_price', 12, 2)->default(0);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'prescription_item_id'], 'phm_alloc_rx_item_idx');
            $t->index(['tenant_id', 'sale_item_id'], 'phm_alloc_sale_item_idx');
        });
    }

    public function down(): void
    {
        foreach ([
            'pharmacy_dispense_allocations',
            'pharmacy_sale_items',
            'pharmacy_sales',
            'pharmacy_purchase_items',
            'pharmacy_purchases',
            'pharmacy_suppliers',
            'pharmacy_stock_movements',
            'pharmacy_batches',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('medications', function (Blueprint $t) {
            $t->dropUnique(['tenant_id', 'sku']);
            $t->dropColumn([
                'sku', 'barcode', 'category', 'unit', 'reorder_level',
                'default_cost_price', 'default_selling_price', 'track_inventory', 'is_controlled',
            ]);
        });

        Schema::table('tenants', function (Blueprint $t) {
            $t->dropColumn(['pharmacy_purchase_sequence', 'pharmacy_sale_sequence']);
        });
    }
};
