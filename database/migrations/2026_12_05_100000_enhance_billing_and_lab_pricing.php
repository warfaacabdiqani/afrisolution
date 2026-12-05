<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('billing_invoices', 'voided_by')) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE billing_invoices ADD COLUMN voided_by INTEGER REFERENCES users(id) ON DELETE RESTRICT');
            } else {
                Schema::table('billing_invoices', function (Blueprint $table) {
                    $table->foreignId('voided_by')->nullable()->after('voided_at')->constrained('users')->restrictOnDelete();
                });
            }
        }

        if (! Schema::hasColumn('tenants', 'billing_manual_sequence')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->unsignedBigInteger('billing_manual_sequence')->default(0);
            });
        }

        if (! Schema::hasColumn('lab_tests', 'price')) {
            Schema::table('lab_tests', function (Blueprint $table) {
                $table->decimal('price', 12, 2)->default(0)->after('specimen_type');
            });
        }

        if (! Schema::hasColumn('lab_order_items', 'unit_price')) {
            Schema::table('lab_order_items', function (Blueprint $table) {
                $table->decimal('unit_price', 12, 2)->default(0)->after('specimen_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('lab_order_items', 'unit_price')) {
            Schema::table('lab_order_items', fn (Blueprint $table) => $table->dropColumn('unit_price'));
        }
        if (Schema::hasColumn('lab_tests', 'price')) {
            Schema::table('lab_tests', fn (Blueprint $table) => $table->dropColumn('price'));
        }
        if (Schema::hasColumn('tenants', 'billing_manual_sequence')) {
            Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('billing_manual_sequence'));
        }
        if (Schema::hasColumn('billing_invoices', 'voided_by')) {
            Schema::table('billing_invoices', function (Blueprint $table) {
                if (DB::connection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign(['voided_by']);
                }
                $table->dropColumn('voided_by');
            });
        }
    }
};
