<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            Schema::table('pharmacy_sales', function (Blueprint $t) {
                $t->dropForeign(['tenant_id', 'patient_id']);
            });
        }

        Schema::table('pharmacy_sales', function (Blueprint $t) {
            $t->unsignedBigInteger('patient_id')->nullable()->change();
            $t->string('customer_type', 20)->default('patient')->after('patient_id');
            $t->string('customer_name', 150)->nullable()->after('customer_type');
            $t->string('customer_phone', 40)->nullable()->after('customer_name');
        });

        if ($driver === 'mysql' || $driver === 'mariadb') {
            Schema::table('pharmacy_sales', function (Blueprint $t) {
                $t->foreign(['tenant_id', 'patient_id'])
                    ->references(['tenant_id', 'id'])
                    ->on('patients')
                    ->restrictOnDelete();
            });
        }

        DB::table('pharmacy_sales')->whereNull('customer_type')->update(['customer_type' => 'patient']);
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            Schema::table('pharmacy_sales', function (Blueprint $t) {
                $t->dropForeign(['tenant_id', 'patient_id']);
            });
        }

        Schema::table('pharmacy_sales', function (Blueprint $t) {
            $t->dropColumn(['customer_type', 'customer_name', 'customer_phone']);
            $t->unsignedBigInteger('patient_id')->nullable(false)->change();
        });

        if ($driver === 'mysql' || $driver === 'mariadb') {
            Schema::table('pharmacy_sales', function (Blueprint $t) {
                $t->foreign(['tenant_id', 'patient_id'])
                    ->references(['tenant_id', 'id'])
                    ->on('patients')
                    ->restrictOnDelete();
            });
        }
    }
};
