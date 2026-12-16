<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_offers', function (Blueprint $table): void {
            $table->foreignId('cancellation_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancellation_confirmed_at')->nullable();
            $table->json('cancellation_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_offers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cancellation_confirmed_by');
            $table->dropColumn(['cancellation_confirmed_at', 'cancellation_snapshot']);
        });
    }
};
