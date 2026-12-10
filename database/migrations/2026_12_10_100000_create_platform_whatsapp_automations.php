<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone', 40)->nullable()->after('email');
            });
        }

        Schema::create('platform_whatsapp_automation_rules', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 40)->unique();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('platform_whatsapp_template_id')->nullable();
            $table->foreign('platform_whatsapp_template_id', 'pwa_rule_tpl_fk')
                ->references('id')
                ->on('platform_whatsapp_templates')
                ->nullOnDelete();
            $table->unsignedSmallInteger('days_offset')->default(0);
            $table->json('parameter_map')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_whatsapp_automation_dispatches', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 40);
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('cycle_key', 64);
            $table->unsignedBigInteger('platform_whatsapp_message_id')->nullable();
            $table->foreign('platform_whatsapp_message_id', 'pwa_disp_msg_fk')
                ->references('id')
                ->on('platform_whatsapp_messages')
                ->nullOnDelete();
            $table->timestamp('dispatched_at');
            $table->timestamps();
            $table->unique(['event_key', 'tenant_id', 'cycle_key'], 'pwa_auto_dispatch_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_whatsapp_automation_dispatches');
        Schema::dropIfExists('platform_whatsapp_automation_rules');
        if (Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('phone');
            });
        }
    }
};
