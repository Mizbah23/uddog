<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('opening_due_payments')) {
            Schema::create('opening_due_payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->foreignId('contact_id')->constrained()->restrictOnDelete();
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('created_by');
                $table->decimal('amount', 14, 2);
                $table->string('payment_method');
                $table->date('payment_date');
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('opening_due_payments', function (Blueprint $table) {
            $table->index(['organization_id', 'branch_id', 'payment_date'], 'opening_due_branch_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_due_payments');
    }
};
