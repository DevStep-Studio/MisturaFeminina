<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Services;

use App\Domain\Shared\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SlugRedirect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Junta produtos simples repetidos em um único produto com variação
 * (ex.: 3 Lixas OPI viram "Lixa OPI 100/180" com variação "Formato").
 *
 * Preserva preço, estoque, SKU e pedidos de cada variação: as variações são MOVIDAS
 * para o produto principal (não recriadas). Fotos vão junto e viram a foto da variação.
 * Os produtos de origem são arquivados (soft delete) com redirecionamento 301 do slug antigo.
 */
class ProductMergeService
{
    /** Tabelas que apontam para o produto e devem acompanhar a variação movida. */
    private const PRODUCT_REF_TABLES = ['cart_items', 'reviews', 'restock_requests', 'replenishment_list_items'];

    /**
     * @param  list<array{product_id:int, value:string}>  $options  inclui o próprio produto principal
     */
    public function merge(Product $target, string $attributeName, array $options, ?string $newName = null): Product
    {
        $attributeName = trim($attributeName);
        $attrSlug = Str::slug($attributeName);
        if ($attrSlug === '' || count($options) < 2) {
            throw ValidationException::withMessages(['options' => ['Informe a variação e ao menos 2 produtos.']]);
        }
        $ids = array_map(fn (array $o): int => (int) $o['product_id'], $options);
        if (! in_array($target->id, $ids, true) || count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['options' => ['O produto principal deve estar na lista, sem repetição.']]);
        }
        $values = array_map(fn (array $o): string => trim((string) $o['value']), $options);
        if (in_array('', $values, true) || count(array_unique(array_map(fn ($v) => Str::slug($v), $values))) !== count($values)) {
            throw ValidationException::withMessages(['options' => ['Cada produto precisa de um valor de variação diferente.']]);
        }

        $products = Product::query()->with(['variants', 'images', 'categories'])->whereIn('id', $ids)->get()->keyBy('id');
        if ($products->count() !== count($ids)) {
            throw ValidationException::withMessages(['options' => ['Produto não encontrado ou já arquivado.']]);
        }

        // Cada produto precisa ter exatamente 1 variação ativa (produto simples).
        $variantFor = [];
        foreach ($ids as $pid) {
            $active = $products[$pid]->variants->filter(fn (ProductVariant $v): bool => $v->is_active && $v->archived_at === null)->values();
            if ($active->count() !== 1) {
                throw ValidationException::withMessages(['options' => ["O produto {$products[$pid]->name} precisa ter exatamente 1 variação ativa."]]);
            }
            $variantFor[$pid] = $active->first();
        }

        return DB::transaction(function () use ($target, $attributeName, $attrSlug, $options, $newName, $products, $variantFor): Product {
            $nextSort = (int) ($target->images->max('sort_order') ?? 0) + 1;
            $attrValues = [];
            $categoryIds = [];

            foreach ($options as $idx => $opt) {
                $pid = (int) $opt['product_id'];
                $value = trim((string) $opt['value']);
                $valueSlug = Str::slug($value);
                $source = $products[$pid];
                $variant = $variantFor[$pid];
                $categoryIds = array_merge($categoryIds, $source->categories->pluck('id')->all());

                $primary = $source->images->sortBy('sort_order')->sortByDesc('is_primary')->first();
                if ($pid !== $target->id) {
                    foreach ($source->images as $img) {
                        ProductImage::query()->whereKey($img->id)->update([
                            'product_id' => $target->id,
                            'is_primary' => false,
                            'sort_order' => $nextSort++,
                        ]);
                    }
                }

                $variant->forceFill([
                    'product_id' => $target->id,
                    'name' => $value,
                    'option_values' => [[
                        'attribute_name' => $attributeName,
                        'attribute_slug' => $attrSlug,
                        'value' => $value,
                        'value_slug' => $valueSlug,
                    ]],
                    'variant_signature' => $attrSlug.':'.$valueSlug,
                    'image_id' => $primary?->id,
                    'image_path' => $primary?->path,
                    'inherits_image' => $primary === null,
                    // Preço da variação = preço do produto de origem; herda só se for igual ao do principal.
                    'inherits_price' => (int) $source->price_cents === (int) $target->price_cents
                        && $source->promo_price_cents === $target->promo_price_cents,
                    'price_cents' => (int) $source->price_cents,
                    'promo_price_cents' => $source->promo_price_cents,
                    'weight_grams' => $variant->weight_grams ?? $source->weight_grams,
                    'inherits_weight' => false,
                    'is_default' => $idx === 0,
                    'sort_order' => $idx,
                ])->save();

                $attrValues[] = ['value' => $value, 'slug' => $valueSlug, 'sort_order' => $idx + 1];

                if ($pid !== $target->id) {
                    foreach (self::PRODUCT_REF_TABLES as $table) {
                        if (Schema::hasTable($table) && Schema::hasColumn($table, 'product_id')) {
                            DB::table($table)->where('product_id', $pid)->update(['product_id' => $target->id]);
                        }
                    }
                    // Favoritos/coleções têm chave única (dono, produto): remove o que já existe no principal.
                    foreach (['wishlists' => 'user_id', 'collection_items' => 'collection_id'] as $table => $owner) {
                        if (Schema::hasTable($table) && Schema::hasColumn($table, 'product_id')) {
                            $owners = DB::table($table)->where('product_id', $target->id)->pluck($owner)->all();
                            DB::table($table)->where('product_id', $pid)->whereIn($owner, $owners)->delete();
                            DB::table($table)->where('product_id', $pid)->update(['product_id' => $target->id]);
                        }
                    }
                    SlugRedirect::query()->updateOrCreate(
                        ['entity_type' => 'product', 'old_slug' => $source->slug],
                        ['new_slug' => $target->slug],
                    );
                    SlugRedirect::query()->where('entity_type', 'product')->where('new_slug', $source->slug)
                        ->update(['new_slug' => $target->slug]);
                    $source->forceFill(['is_active' => false])->save();
                    $source->delete();
                }
            }

            $target->categories()->syncWithoutDetaching(array_values(array_unique($categoryIds)));
            $target->forceFill([
                'name' => $newName !== null && trim($newName) !== '' ? trim($newName) : $target->name,
                'has_variants' => true,
                'product_type' => ProductType::Variable->value,
                'variation_attributes' => [[
                    'name' => $attributeName,
                    'slug' => $attrSlug,
                    'display_type' => 'pill',
                    'sort_order' => 1,
                    'values' => $attrValues,
                ]],
            ])->save();

            return $target->fresh(['variants', 'images', 'categories']);
        });
    }
}
