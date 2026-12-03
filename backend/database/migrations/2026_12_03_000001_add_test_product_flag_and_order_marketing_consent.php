<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Não destrutiva: apenas adiciona colunas com default seguro.
 * - products.is_test: produto interno de teste (fora de vitrine, busca, sitemap e feeds).
 * - orders.marketing_opt_in(_at): escolha opcional do cliente no checkout (nunca implícita).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'is_test')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('is_test')->default(false)->index();
            });
        }

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'marketing_opt_in')) {
                $table->boolean('marketing_opt_in')->default(false);
            }
            if (! Schema::hasColumn('orders', 'marketing_opt_in_at')) {
                $table->timestamp('marketing_opt_in_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'is_test')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex(['is_test']);
                $table->dropColumn('is_test');
            });
        }
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['marketing_opt_in', 'marketing_opt_in_at'] as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
