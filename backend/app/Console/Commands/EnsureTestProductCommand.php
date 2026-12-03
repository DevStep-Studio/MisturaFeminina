<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cria/atualiza (idempotente) o produto interno de teste do fluxo de compra e pagamento.
 * Fica comprável por link direto, mas fora de vitrine, busca, categorias, sitemap e feeds (is_test = true).
 */
class EnsureTestProductCommand extends Command
{
    public const NAME = 'Produto de teste — uso interno';

    public const SLUG = 'produto-de-teste-uso-interno';

    public const SKU = 'MF-TESTE-INTERNO';

    public const PRICE_CENTS = 1;

    public const MIN_STOCK = 10;

    protected $signature = 'catalog:ensure-test-product';

    protected $description = 'Cria ou atualiza o produto interno de teste (R$ 0,01, oculto de listagens e feeds)';

    public function handle(): int
    {
        $product = DB::transaction(function (): Product {
            $existing = Product::withTrashed()
                ->where('is_test', true)
                ->orWhere('slug', self::SLUG)
                ->orWhere('sku', self::SKU)
                ->orWhere('name', self::NAME)
                ->orderByDesc('is_test')
                ->orderBy('id')
                ->first();

            $attributes = [
                'name' => self::NAME,
                'short_description' => 'Produto exclusivo para testes do processo de compra e pagamento.',
                'description' => 'Produto exclusivo para testes do processo de compra e pagamento.',
                'product_type' => 'simple',
                'price_cents' => self::PRICE_CENTS,
                'promo_price_cents' => null,
                'promo_starts_at' => null,
                'promo_ends_at' => null,
                'cost_cents' => 0,
                'is_active' => true,
                'is_test' => true,
                'is_featured' => false,
                'is_new_arrival' => false,
                'is_best_seller' => false,
                'wholesale_enabled' => false,
                'seo_title' => self::NAME,
                'seo_description' => 'Produto interno de teste. Não indexar.',
            ];

            if ($existing) {
                if (method_exists($existing, 'trashed') && $existing->trashed()) {
                    $existing->restore();
                }
                $existing->fill($attributes)->save();
                $product = $existing;
            } else {
                $product = Product::query()->create($attributes + ['slug' => self::SLUG, 'sku' => self::SKU]);
            }

            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();

            $variantData = [
                'name' => 'Padrão',
                'price_cents' => self::PRICE_CENTS,
                'promo_price_cents' => null,
                'cost_cents' => 0,
                'min_stock_alert' => 0,
                'is_default' => true,
                'is_active' => true,
                'archived_at' => null,
            ];

            if ($variant) {
                $variantData['stock_qty'] = max((int) $variant->stock_qty, self::MIN_STOCK);
                $variant->fill($variantData)->save();
            } else {
                ProductVariant::query()->create($variantData + [
                    'product_id' => $product->id,
                    'sku' => self::SKU.'-01',
                    'stock_qty' => self::MIN_STOCK,
                    'weight_grams' => $product->weight_grams ?? 200,
                ]);
            }

            return $product->fresh();
        });

        $this->info("Produto de teste pronto: id={$product->id} slug={$product->slug} preço=R$ 0,01");

        return self::SUCCESS;
    }
}
