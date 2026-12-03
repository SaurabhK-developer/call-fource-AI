<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('support')->index();
        });

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name')->index();
            $table->string('email')->nullable();
            $table->string('industry')->nullable();
            $table->string('status')->default('active')->index();
            $table->boolean('sms_enabled')->default(false);
            $table->boolean('call_transfer_enabled')->default(false);
            $table->boolean('caller_memory_enabled')->default(false);
            $table->decimal('wallet_balance', 14, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone_number')->nullable();
            $table->string('voice')->default('Nova');
            $table->json('languages')->nullable();
            $table->string('direction')->default('outbound');
            $table->string('call_type')->default('web');
            $table->string('status')->default('active')->index();
            $table->boolean('transfer_enabled')->default(false);
            $table->string('transfer_number')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('price', 10, 2);
            $table->unsignedInteger('credits');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type')->default('call')->index();
            $table->decimal('cost', 12, 4)->default(0);
            $table->decimal('revenue', 12, 4)->default(0);
            $table->decimal('profit', 12, 4)->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('reference')->nullable();
            $table->timestamps();
            $table->index(['created_at', 'organization_id']);
            $table->index(['organization_id', 'type', 'created_at']);
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->string('checkout_session_id')->unique();
            $table->string('payment_intent_id')->nullable();
            $table->string('status')->default('pending')->index();
            $table->decimal('amount', 10, 2);
            $table->unsignedInteger('credits');
            $table->timestamps();
        });

        Schema::create('stripe_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->timestamps();
        });

        Schema::create('gateway_settings', function (Blueprint $table) {
            $table->id();
            $table->string('gateway')->unique();
            $table->text('secret_key')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->timestamps();
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('outbound_number');
            $table->string('status')->default('queued')->index();
            $table->unsignedInteger('concurrency_limit')->default(3);
            $table->timestamps();
            $table->index(['organization_id', 'status']);
            $table->index(['agent_id', 'status']);
        });

        Schema::create('campaign_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number');
            $table->string('name')->nullable();
            $table->text('context')->nullable();
            $table->json('custom_data')->nullable();
            $table->string('status')->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->timestamps();
            $table->unique(['campaign_id', 'phone_number']);
            $table->index(['campaign_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_contacts');
        Schema::dropIfExists('campaigns');
        Schema::dropIfExists('gateway_settings');
        Schema::dropIfExists('stripe_events');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('ledger_transactions');
        Schema::dropIfExists('packages');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('organizations');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('role'));
    }
};
