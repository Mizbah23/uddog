<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('customer_points_enabled')->default(false);
        });
        Schema::table('documents', function (Blueprint $table): void {
            $table->decimal('customer_point_rate', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('customer_point_rate'));
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('customer_points_enabled'));
    }
};
