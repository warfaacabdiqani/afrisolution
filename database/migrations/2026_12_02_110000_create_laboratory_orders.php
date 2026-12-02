<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->unsignedBigInteger('lab_order_sequence')->default(0));

        Schema::create('lab_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $t->string('name', 255);
            $t->string('code', 50)->nullable();
            $t->string('category', 100)->nullable();
            $t->string('specimen_type', 100)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'name']);
        });

        Schema::create('lab_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->restrictOnDelete();
            foreach (['branch_id' => 'branches', 'patient_id' => 'patients', 'doctor_id' => 'doctors', 'appointment_id' => 'appointments'] as $field => $table) {
                $t->unsignedBigInteger($field)->nullable($field === 'appointment_id');
                $t->foreign(['tenant_id', $field])->references(['tenant_id', 'id'])->on($table)->restrictOnDelete();
                $t->index(['tenant_id', $field]);
            }
            $t->string('order_number', 50);
            $t->date('order_date');
            $t->string('priority', 20)->default('routine');
            $t->string('status', 30)->default('ordered');
            $t->text('clinical_indication')->nullable();
            $t->text('notes')->nullable();
            $t->text('cancellation_reason')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'order_number']);
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'patient_id', 'order_date']);
            $t->index(['tenant_id', 'doctor_id', 'order_date']);
            $t->index(['tenant_id', 'status']);
        });

        Schema::create('lab_order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('lab_order_id');
            $t->unsignedBigInteger('lab_test_id')->nullable();
            $t->foreign(['tenant_id', 'lab_order_id'])->references(['tenant_id', 'id'])->on('lab_orders')->restrictOnDelete();
            $t->foreign(['tenant_id', 'lab_test_id'])->references(['tenant_id', 'id'])->on('lab_tests')->restrictOnDelete();
            $t->string('test_name', 255);
            $t->string('test_code', 50)->nullable();
            $t->string('category', 100)->nullable();
            $t->string('specimen_type', 100)->nullable();
            $t->text('instructions')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'lab_order_id']);
            $t->index(['tenant_id', 'test_name']);
        });
    }

    public function down(): void
    {
        foreach (['lab_order_items', 'lab_orders', 'lab_tests'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('lab_order_sequence'));
    }
};
