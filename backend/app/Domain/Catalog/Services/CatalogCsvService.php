<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Services;

use App\Domain\Shared\Enums\InventoryMovementType;
use App\Domain\Shared\Enums\ProductType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogCsvService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly CategoryPathResolver $categoryResolver,
        private readonly CategoryHierarchyService $categoryHierarchy,
    ) {}

    public function exportCsv(bool $includeCost = false): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        $headers = [
            'sku', 'name', 'slug', 'brand', 'categories', 'price_cents',
            'promo_price_cents', 'stock_qty', 'weight_grams', 'is_active',
            'variant_sku', 'variant_name',
        ];
        if ($includeCost) {
            $headers[] = 'custo_unitario';
        }
        fputcsv($handle, $headers, ';');

        $products = Product::query()->with(['brand', 'categories', 'variants'])->orderBy('id')->get();
        foreach ($products as $product) {
            $cats = $product->categories->pluck('slug')->implode('|');
            if ($product->variants->isEmpty()) {
                $row = [
                    $product->sku, $product->name, $product->slug,
                    $product->brand ? $product->brand->name : '', $cats, $product->price_cents,
                    $product->promo_price_cents ?? '', 0, $product->weight_grams,
                    $product->is_active ? '1' : '0', $product->sku, 'Padrão',
                ];
                if ($includeCost) {
                    $row[] = $product->cost_cents !== null
                        ? number_format($product->cost_cents / 100, 2, ',', '')
                        : '';
                }
                fputcsv($handle, $row, ';');

                continue;
            }
            foreach ($product->variants as $variant) {
                $row = [
                    $product->sku, $product->name, $product->slug,
                    $product->brand ? $product->brand->name : '', $cats, $variant->price_cents,
                    $variant->promo_price_cents ?? '', $variant->stock_qty,
                    $variant->weight_grams ?? $product->weight_grams,
                    $product->is_active && $variant->is_active ? '1' : '0',
                    $variant->sku, $variant->name,
                ];
                if ($includeCost) {
                    $effCost = $variant->effectiveCostCents();
                    $row[] = $effCost !== null
                        ? number_format($effCost / 100, 2, ',', '')
                        : '';
                }
                fputcsv($handle, $row, ';');
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }

    /**
     * @param  array<int|string, int|string>  $categoryOverrides
     * @return array<string, mixed>
     */
    public function importXlsxFile(
        string $filePath,
        bool $dryRun = true,
        ?User $actor = null,
        array $categoryOverrides = [],
        bool $skipInvalid = false,
    ): array {
        $sheets = $this->parseXlsxSheets($filePath);
        if ($sheets === []) {
            return [
                'dry_run' => true,
                'total_rows' => 0,
                'created' => 0,
                'updated' => 0,
                'pending_count' => 0,
                'pending_rows' => [],
                'errors' => [['row' => 1, 'message' => 'Planilha Excel (.xlsx) vazia ou sem cabeçalho.']],
                'preview' => [],
            ];
        }

        return $this->importSheets($sheets, $dryRun, $actor, $categoryOverrides, $skipInvalid);
    }

    /**
     * @param  array<int|string, int|string>  $categoryOverrides
     * @return array<string, mixed>
     */
    public function importCsv(
        string $csvContent,
        bool $dryRun = true,
        ?User $actor = null,
        array $categoryOverrides = [],
        bool $skipInvalid = false,
    ): array {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
        if (count($lines) < 2) {
            return [
                'dry_run' => $dryRun,
                'total_rows' => 0,
                'created' => 0,
                'updated' => 0,
                'pending_count' => 0,
                'pending_rows' => [],
                'errors' => [['row' => 1, 'message' => 'Arquivo CSV vazio ou sem cabeçalho.']],
                'preview' => [],
            ];
        }

        $delimiter = str_contains($lines[0], "\t") ? "\t" : (str_contains($lines[0], ';') ? ';' : ',');
        $matrix = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $matrix[] = array_map(fn ($v): string => trim((string) $v), str_getcsv($line, $delimiter));
        }

        return $this->importSheets(
            [['sheet' => 'CSV', 'matrix' => $matrix]],
            $dryRun,
            $actor,
            $categoryOverrides,
            $skipInvalid,
        );
    }

    /**
     * @param  list<list<string>>  $matrix
     * @param  array<int|string, int|string>  $categoryOverrides
     * @return array<string, mixed>
     */
    public function importMatrix(
        array $matrix,
        bool $dryRun = true,
        ?User $actor = null,
        array $categoryOverrides = [],
        bool $skipInvalid = false,
    ): array {
        if (count($matrix) < 2) {
            return [
                'dry_run' => true,
                'total_rows' => 0,
                'created' => 0,
                'updated' => 0,
                'pending_count' => 0,
                'pending_rows' => [],
                'errors' => [['row' => 1, 'message' => 'Planilha vazia ou sem cabeçalho.']],
                'preview' => [],
            ];
        }

        return $this->importSheets(
            [['sheet' => 'Planilha', 'matrix' => $matrix]],
            $dryRun,
            $actor,
            $categoryOverrides,
            $skipInvalid,
        );
    }

    /**
     * @param  list<array{sheet: string, matrix: list<list<string>>}>  $sheets
     * @param  array<int|string, int|string>  $categoryOverrides
     * @return array<string, mixed>
     */
    private function importSheets(
        array $sheets,
        bool $dryRun,
        ?User $actor,
        array $categoryOverrides,
        bool $skipInvalid,
    ): array {
        $allCategories = Category::query()->orderBy('sort_order')->orderBy('name')->get();
        $categoriesById = $allCategories->keyBy('id');

        // Pre-index existing non-deleted catalog products by normalized name and GTIN to prevent duplicates
        $existingCatalog = Product::query()->get();
        $productsByNormName = [];
        $productsByGtin = [];
        foreach ($existingCatalog as $prod) {
            $norm = CategoryHierarchyService::normalizeName((string) $prod->name);
            if ($norm !== '') {
                $productsByNormName[$norm][] = $prod;
            }
            $gtinVal = trim((string) ($prod->gtin ?? ''));
            if ($gtinVal !== '') {
                $productsByGtin[$gtinVal][] = $prod;
            }
        }

        $errors = [];
        $pendingRows = [];
        $preview = [];
        $rows = [];
        $seenVariantSkus = [];
        $seenAutoSimpleNames = [];
        $seenProductVariantSignatures = [];
        $batchProductSkuByNormName = [];
        $created = 0;
        $updated = 0;
        $variantsCreated = 0;
        $variantsUpdated = 0;
        $anyCostProvided = false;
        $globalRowNum = 1;

        foreach ($sheets as $sheetEntry) {
            $sheetName = $sheetEntry['sheet'];
            $matrix = $sheetEntry['matrix'];
            if (count($matrix) < 2) {
                continue;
            }

            $headers = array_map(fn (string $h): string => Str::ascii(mb_strtolower(trim($h))), $matrix[0]);
            $costColumnCents = $this->findHeaderKey($headers, ['cost_cents']);
            $costColumnBrl = $this->findHeaderKey($headers, ['custo_unitario', 'custo unitario (r$)', 'custo unitario', 'cost_brl', 'custo', 'cost']);
            $nameCol = $this->findHeaderKey($headers, ['name', 'nome', 'produto', 'nome_produto', 'nome do produto']);
            $catCol = $this->findHeaderKey($headers, ['categories', 'categoria', 'category', 'categorias']);
            $brandCol = $this->findHeaderKey($headers, ['brand', 'marca']);
            $skuCol = $this->findHeaderKey($headers, ['sku', 'codigo', 'cod', 'referencia']);
            $variantSkuCol = $this->findHeaderKey($headers, ['variant_sku', 'sku_variacao', 'sku variacao', 'codigo_variacao', 'cod_variacao', 'sku_variante']);
            $variantNameCol = $this->findHeaderKey($headers, ['variant_name', 'variacao', 'variante', 'nome_variacao', 'nome variacao', 'opcao']);
            $colorCol = $this->findHeaderKey($headers, ['cor', 'color', 'tonalidade', 'shade']);
            $sizeCol = $this->findHeaderKey($headers, ['tamanho', 'size', 'medida', 'volume']);
            $stockCol = $this->findHeaderKey($headers, ['stock_qty', 'estoque', 'quantidade', 'qtd', 'saldo']);
            $weightCol = $this->findHeaderKey($headers, ['weight_grams', 'peso_g', 'peso (g)', 'peso_gramas', 'peso', 'peso_kg', 'peso (kg)']);
            $activeCol = $this->findHeaderKey($headers, ['is_active', 'ativo', 'status']);
            $gtinCol = $this->findHeaderKey($headers, ['gtin', 'ean', 'codigo_barras', 'codigo de barras', 'barcode']);
            $reasonCol = $this->findHeaderKey($headers, ['motivo', 'observacao', 'obs', 'pendencia']);
            $priceHeaderPresent = $this->findHeaderKey($headers, ['price_cents', 'preco_venda', 'preco de venda', 'preco', 'valor', 'price_brl', 'price']) !== null;

            for ($i = 1, $len = count($matrix); $i < $len; $i++) {
                $cols = $matrix[$i];
                if (array_filter($cols, fn (string $c): bool => trim($c) !== '') === []) {
                    continue;
                }

                $globalRowNum++;
                $sheetRowNum = $i + 1;
                $assoc = [];
                foreach ($headers as $idx => $key) {
                    $assoc[$key] = trim((string) ($cols[$idx] ?? ''));
                }

                $rawName = $nameCol !== null ? ($assoc[$nameCol] ?? '') : ($assoc['name'] ?? '');
                $rawSku = $skuCol !== null ? ($assoc[$skuCol] ?? '') : ($assoc['sku'] ?? '');
                $rawBrand = $brandCol !== null ? ($assoc[$brandCol] ?? '') : (($assoc['brand'] ?? '') ?: ($assoc['marca'] ?? ''));
                $rawVariantSku = $variantSkuCol !== null ? ($assoc[$variantSkuCol] ?? '') : ($assoc['variant_sku'] ?? '');
                $rawVariantName = $variantNameCol !== null ? ($assoc[$variantNameCol] ?? '') : ($assoc['variant_name'] ?? '');
                $rawColor = $colorCol !== null ? ($assoc[$colorCol] ?? '') : '';
                $rawSize = $sizeCol !== null ? ($assoc[$sizeCol] ?? '') : '';
                $rawStock = $stockCol !== null ? ($assoc[$stockCol] ?? '') : ($assoc['stock_qty'] ?? '');
                $rawWeight = $weightCol !== null ? ($assoc[$weightCol] ?? '') : ($assoc['weight_grams'] ?? '');
                $rawActive = $activeCol !== null ? ($assoc[$activeCol] ?? '') : ($assoc['is_active'] ?? '');
                $rawGtin = $gtinCol !== null ? ($assoc[$gtinCol] ?? '') : '';
                $sheetNote = $reasonCol !== null ? ($assoc[$reasonCol] ?? '') : '';
                $sku = $rawSku !== '' ? strtoupper($rawSku) : '';

                $rowErrors = [];
                $existingProduct = null;
                $normName = $rawName !== '' ? CategoryHierarchyService::normalizeName($rawName) : '';

                if ($sku !== '') {
                    $existingProduct = Product::query()->where('sku', $sku)->first();
                } elseif ($rawGtin !== '') {
                    $gtinMatches = $productsByGtin[$rawGtin] ?? [];
                    if (count($gtinMatches) > 1) {
                        $rowErrors[] = "Correspondência incerta: múltiplos produtos encontrados com o código de barras \"{$rawGtin}\".";
                    } elseif (count($gtinMatches) === 1) {
                        $existingProduct = $gtinMatches[0];
                        $sku = (string) $existingProduct->sku;
                    }
                } elseif ($normName !== '') {
                    $nameMatches = $productsByNormName[$normName] ?? [];
                    if (count($nameMatches) > 1) {
                        $rowErrors[] = "Correspondência incerta: mais de um produto existente coincide com \"{$rawName}\". Informe o SKU.";
                    } elseif (count($nameMatches) === 1) {
                        $existingProduct = $nameMatches[0];
                        $sku = (string) $existingProduct->sku;
                    }
                }

                // Reuse deterministic SKU within the same import batch when multiple variant rows share the same product name
                if ($sku === '' && $rawName !== '') {
                    if ($normName !== '' && isset($batchProductSkuByNormName[$normName])) {
                        $sku = $batchProductSkuByNormName[$normName];
                    } else {
                        $sku = $this->generateDeterministicSku($rawName);
                        if ($normName !== '') {
                            $batchProductSkuByNormName[$normName] = $sku;
                        }
                    }
                } elseif ($sku !== '' && $normName !== '' && ! isset($batchProductSkuByNormName[$normName])) {
                    $batchProductSkuByNormName[$normName] = $sku;
                }

                // Compose optional variant attributes (Cor / Tamanho) and explicit variant label
                $optionValues = [];
                $labelParts = [];
                if ($rawColor !== '') {
                    $optionValues[] = [
                        'attribute_slug' => 'cor',
                        'attribute_name' => 'Cor',
                        'value' => $rawColor,
                        'value_slug' => Str::slug($rawColor),
                    ];
                    $labelParts[] = $rawColor;
                }
                if ($rawSize !== '') {
                    $optionValues[] = [
                        'attribute_slug' => 'tamanho',
                        'attribute_name' => 'Tamanho',
                        'value' => $rawSize,
                        'value_slug' => Str::slug($rawSize),
                    ];
                    $labelParts[] = $rawSize;
                }

                $computedVariantName = $rawVariantName !== ''
                    ? $rawVariantName
                    : ($labelParts !== [] ? implode(' · ', $labelParts) : '');
                $hasExplicitVariant = $rawColor !== ''
                    || $rawSize !== ''
                    || ($rawVariantName !== '' && mb_strtolower($rawVariantName) !== 'padrão' && mb_strtolower($rawVariantName) !== 'padrao')
                    || ($rawVariantSku !== '' && strtoupper($rawVariantSku) !== $sku);

                if ($hasExplicitVariant && $optionValues === [] && $computedVariantName !== '') {
                    $optionValues[] = [
                        'attribute_slug' => 'opcao',
                        'attribute_name' => 'Opção',
                        'value' => $computedVariantName,
                        'value_slug' => Str::slug($computedVariantName),
                    ];
                }

                $variantSignature = $this->buildVariantSignature($optionValues, $computedVariantName);

                if ($rawVariantSku !== '') {
                    $variantSku = strtoupper($rawVariantSku);
                } elseif ($hasExplicitVariant && $sku !== '') {
                    $variantSku = $this->buildDeterministicVariantSku($sku, $computedVariantName, $variantSignature);
                } else {
                    $variantSku = $sku;
                }

                $existingVariant = $variantSku !== '' ? ProductVariant::query()->where('sku', $variantSku)->first() : null;
                if (! $existingVariant && $existingProduct && $hasExplicitVariant && $variantSignature !== '') {
                    $existingVariant = $existingProduct->variants()
                        ->where('variant_signature', $variantSignature)
                        ->first();
                }

                $priceCents = $this->parsePriceField($assoc);
                if ($priceCents === 0 && ! $priceHeaderPresent) {
                    if ($existingVariant) {
                        $priceCents = $existingVariant->price_cents;
                    } elseif ($existingProduct) {
                        $priceCents = $existingProduct->price_cents;
                    }
                }

                $hasStockCol = $rawStock !== '';
                $parsedStockQty = null;
                if ($hasStockCol) {
                    if (! preg_match('/^\d+$/', $rawStock)) {
                        $rowErrors[] = "Estoque inválido: \"{$rawStock}\" (informe um número inteiro >= 0).";
                    } else {
                        $parsedStockQty = (int) $rawStock;
                    }
                }

                $parsedWeightGrams = null;
                if ($rawWeight !== '') {
                    $parsedWeightGrams = $this->parseWeightGrams($rawWeight, $weightCol ?? '');
                    if ($parsedWeightGrams === -1) {
                        $rowErrors[] = "Peso inválido: \"{$rawWeight}\" (informe em gramas, ex.: 250 ou 0,25 kg).";
                    }
                }

                $rawCategory = $catCol !== null ? ($assoc[$catCol] ?? '') : '';
                $catResolution = $this->resolveCategoriesForRow(
                    $rawCategory,
                    $globalRowNum,
                    $rawName !== '' ? $rawName : ($existingProduct ? (string) $existingProduct->name : ''),
                    $allCategories,
                    $categoriesById,
                    $categoryOverrides,
                );

                if ($sku === '' || ($rawName === '' && ! $existingProduct) || $priceCents <= 0) {
                    $missingMsg = 'Nome e valor (> R$ 0,00) são obrigatórios (SKU é opcional e gerado se ausente).';
                    if ($priceCents <= 0 && $sheetNote !== '') {
                        $missingMsg = "Valor obrigatório ausente — {$sheetNote}";
                    }
                    $rowErrors[] = $missingMsg;
                }

                if (! $hasExplicitVariant && $rawSku === '' && $rawVariantSku === '' && $normName !== '') {
                    if (isset($seenAutoSimpleNames[$normName])) {
                        $rowErrors[] = "Produto duplicado na própria planilha: \"{$rawName}\".";
                    }
                    $seenAutoSimpleNames[$normName] = true;
                } else {
                    if ($variantSku !== '' && isset($seenVariantSkus[$variantSku])) {
                        $rowErrors[] = "SKU de variação duplicado no arquivo: {$variantSku}.";
                    }
                    if ($hasExplicitVariant && $sku !== '' && $variantSignature !== '') {
                        $sigKey = $sku.'::'.$variantSignature;
                        if (isset($seenProductVariantSignatures[$sigKey])) {
                            $rowErrors[] = "Variação duplicada para \"{$rawName}\": {$computedVariantName}.";
                        }
                        $seenProductVariantSignatures[$sigKey] = true;
                    }
                }

                if ($catResolution['has_unresolved']) {
                    $rowErrors[] = $catResolution['error_message'];
                }

                // Parse cost cell independently — NEVER copy sale price to cost_cents
                $costProvided = false;
                $parsedCostCents = null;
                if ($costColumnBrl !== null && ($assoc[$costColumnBrl] ?? '') !== '') {
                    $costProvided = true;
                    $parsedCostCents = $this->parseBrazilianCost($assoc[$costColumnBrl]);
                    if ($parsedCostCents === -1) {
                        $rowErrors[] = "Custo unitário inválido para SKU {$variantSku}: \"{$assoc[$costColumnBrl]}\".";
                    }
                } elseif ($costColumnCents !== null && ($assoc[$costColumnCents] ?? '') !== '') {
                    $rawCostCents = $assoc[$costColumnCents];
                    if (! preg_match('/^\d+$/', $rawCostCents)) {
                        $rowErrors[] = "Valor em cost_cents inválido para SKU {$variantSku}.";
                    } else {
                        $costProvided = true;
                        $parsedCostCents = (int) $rawCostCents;
                    }
                }

                if ($costProvided) {
                    $anyCostProvided = true;
                }

                if ($variantSku !== '') {
                    $seenVariantSkus[$variantSku] = true;
                }

                $effectiveName = $rawName !== '' ? $rawName : ($existingProduct ? $existingProduct->name : '');
                $resolvedStockPreview = $parsedStockQty !== null
                    ? $parsedStockQty
                    : ($existingVariant ? $existingVariant->stock_qty : 0);
                $resolvedWeightPreview = ($parsedWeightGrams !== null && $parsedWeightGrams > 0)
                    ? $parsedWeightGrams
                    : (($existingVariant !== null && $existingVariant->weight_grams)
                        ? (int) $existingVariant->weight_grams
                        : (($existingProduct !== null && $existingProduct->weight_grams)
                            ? (int) $existingProduct->weight_grams
                            : 200));

                if ($rowErrors !== []) {
                    $reasonJoined = implode(' | ', $rowErrors);
                    foreach ($rowErrors as $msg) {
                        $errors[] = [
                            'row' => $globalRowNum,
                            'sheet' => $sheetName,
                            'sheet_row' => $sheetRowNum,
                            'name' => $effectiveName,
                            'message' => count($sheets) > 1 ? "[{$sheetName} #{$sheetRowNum}] {$msg}" : $msg,
                        ];
                    }
                    $pendingRows[] = [
                        'row' => $globalRowNum,
                        'sheet' => $sheetName,
                        'sheet_row' => $sheetRowNum,
                        'name' => $effectiveName,
                        'raw_category' => $rawCategory,
                        'matched_categories' => $catResolution['matched_labels'],
                        'reason' => $reasonJoined,
                    ];
                } else {
                    $assoc['_row'] = $globalRowNum;
                    $assoc['_sheet'] = $sheetName;
                    $assoc['_sheet_row'] = $sheetRowNum;
                    $assoc['_sku'] = $sku;
                    $assoc['_gtin'] = $rawGtin !== '' ? $rawGtin : null;
                    $assoc['_brand'] = $rawBrand;
                    $assoc['_variant_sku'] = $variantSku;
                    $assoc['_variant_name'] = $computedVariantName;
                    $assoc['_color'] = $rawColor;
                    $assoc['_size'] = $rawSize;
                    $assoc['_option_values'] = $optionValues;
                    $assoc['_variant_signature'] = $variantSignature;
                    $assoc['_has_explicit_variant'] = $hasExplicitVariant;
                    $assoc['_name'] = $effectiveName;
                    $assoc['_price_cents'] = $priceCents;
                    $assoc['_has_stock_col'] = $hasStockCol;
                    $assoc['_stock_qty'] = $parsedStockQty;
                    $assoc['_weight_grams'] = ($parsedWeightGrams !== null && $parsedWeightGrams > 0) ? $parsedWeightGrams : null;
                    $assoc['_is_active'] = $this->parseActiveFlag($rawActive);
                    $assoc['_cost_provided'] = $costProvided;
                    $assoc['_cost_cents'] = $parsedCostCents;
                    $assoc['_resolved_category_ids'] = $catResolution['category_ids'];
                    $assoc['_primary_category_id'] = $catResolution['primary_category_id'];
                    $assoc['_existing_product_id'] = $existingProduct?->id;
                    $rows[] = $assoc;
                }

                $oldCost = $existingVariant
                    ? $existingVariant->effectiveCostCents()
                    : $existingProduct?->cost_cents;
                $newCost = $costProvided ? $parsedCostCents : $oldCost;

                $preview[] = [
                    'row' => $globalRowNum,
                    'sheet' => $sheetName,
                    'sheet_row' => $sheetRowNum,
                    'sku' => $sku,
                    'variant_sku' => $variantSku,
                    'variant_name' => $computedVariantName !== '' ? $computedVariantName : 'Padrão',
                    'color' => $rawColor !== '' ? $rawColor : null,
                    'size' => $rawSize !== '' ? $rawSize : null,
                    'brand' => $rawBrand !== '' ? $rawBrand : null,
                    'name' => $effectiveName,
                    'price_cents' => $priceCents,
                    'stock_qty' => $resolvedStockPreview,
                    'weight_grams' => $resolvedWeightPreview,
                    'exists' => $existingProduct !== null || $existingVariant !== null,
                    'raw_category' => $rawCategory,
                    'category_status' => $catResolution['status'],
                    'matched_categories' => $catResolution['matched_labels'],
                    'category_ids' => $catResolution['category_ids'],
                    'category_suggestions' => $catResolution['suggestions'],
                    'row_errors' => $rowErrors,
                    'cost_provided' => $costProvided,
                    'old_cost_cents' => $oldCost,
                    'new_cost_cents' => $newCost,
                    'old_cost_display' => $this->formatCostDisplay($oldCost),
                    'new_cost_display' => $this->formatCostDisplay($newCost),
                    'cost_action' => $costProvided
                        ? ($parsedCostCents === 0 ? 'set_zero' : 'updated')
                        : 'preserved',
                ];
            }
        }

        if ($anyCostProvided && $actor !== null && ! $actor->hasPermission('catalog.cost.write')) {
            throw ValidationException::withMessages([
                'permissions' => ['Você não possui permissão para cadastrar ou alterar custos de mercadoria.'],
            ]);
        }

        // Group valid rows by product SKU so multi-variant spreadsheets create/update each product ONCE
        $groupedValidRows = [];
        foreach ($rows as $row) {
            $groupedValidRows[$row['_sku']][] = $row;
        }

        $validPreviewRows = array_filter($preview, fn (array $p): bool => $p['row_errors'] === []);
        $wouldCreate = 0;
        $wouldUpdate = 0;
        foreach ($groupedValidRows as $groupRows) {
            $isExistingGroup = ! empty($groupRows[0]['_existing_product_id']);
            if ($isExistingGroup) {
                $wouldUpdate++;
            } else {
                $wouldCreate++;
            }
        }

        if ($dryRun || (! $skipInvalid && count($errors) > 0)) {
            return [
                'dry_run' => true,
                'total_rows' => count($preview),
                'valid_rows' => count($validPreviewRows),
                'unique_products' => count($groupedValidRows),
                'created' => $wouldCreate,
                'updated' => $wouldUpdate,
                'variants_created' => 0,
                'variants_updated' => 0,
                'pending_count' => count($pendingRows),
                'pending_rows' => $pendingRows,
                'errors' => $errors,
                'preview' => array_slice($preview, 0, 200),
            ];
        }

        DB::transaction(function () use ($groupedValidRows, &$created, &$updated, &$variantsCreated, &$variantsUpdated, $actor): void {
            foreach ($groupedValidRows as $productSku => $groupRows) {
                $firstRow = $groupRows[0];
                $isMultiVariantGroup = count($groupRows) > 1
                    || collect($groupRows)->contains(fn (array $r): bool => (bool) $r['_has_explicit_variant']);

                $brandId = null;
                foreach ($groupRows as $gr) {
                    if (! empty($gr['_brand'])) {
                        $brandName = (string) $gr['_brand'];
                        $brand = Brand::query()->firstOrCreate(
                            ['slug' => Str::slug($brandName)],
                            ['name' => $brandName, 'is_active' => true]
                        );
                        $brandId = $brand->id;
                        break;
                    }
                }

                $existing = ! empty($firstRow['_existing_product_id'])
                    ? Product::query()->find((int) $firstRow['_existing_product_id'])
                    : Product::query()->where('sku', $productSku)->first();

                $minPriceCents = min(array_map(fn (array $r): int => (int) $r['_price_cents'], $groupRows));
                $promoCandidates = array_values(array_filter(array_map(
                    fn (array $r): ?int => ! empty($r['promo_price_cents']) ? (int) $r['promo_price_cents'] : null,
                    $groupRows
                )));
                $productPromoCents = $promoCandidates !== [] ? min($promoCandidates) : null;
                $firstWeight = null;
                foreach ($groupRows as $gr) {
                    if (! empty($gr['_weight_grams'])) {
                        $firstWeight = (int) $gr['_weight_grams'];
                        break;
                    }
                }
                $weightGrams = max(1, $firstWeight ?? ($existing !== null ? (int) $existing->weight_grams : 200));
                $anyActive = collect($groupRows)->contains(fn (array $r): bool => (bool) $r['_is_active']);

                $variationAttributes = $isMultiVariantGroup
                    ? $this->buildVariationAttributesForGroup($groupRows, $existing)
                    : null;

                $firstCostProvided = (bool) $firstRow['_cost_provided'];
                $firstCostCents = $firstRow['_cost_cents'];
                $isPrimarySimpleCost = ! $isMultiVariantGroup && $firstCostProvided;

                if ($existing) {
                    $prodUpdate = [
                        'name' => $firstRow['_name'],
                        'brand_id' => $brandId ?? $existing->brand_id,
                        'price_cents' => $minPriceCents,
                        'promo_price_cents' => $productPromoCents,
                        'weight_grams' => $weightGrams,
                        'is_active' => $anyActive,
                    ];
                    if ($isMultiVariantGroup) {
                        $prodUpdate['product_type'] = ProductType::Variable;
                        $prodUpdate['has_variants'] = true;
                        if ($variationAttributes !== null && $variationAttributes !== []) {
                            $prodUpdate['variation_attributes'] = $variationAttributes;
                        }
                    }
                    if (! empty($firstRow['_gtin']) && empty($existing->gtin)) {
                        $prodUpdate['gtin'] = $firstRow['_gtin'];
                    }
                    if ($isPrimarySimpleCost) {
                        $prodUpdate['cost_cents'] = $firstCostCents;
                    }
                    $existing->update($prodUpdate);
                    $product = $existing;
                    $updated++;
                } else {
                    $slug = $this->resolveAvailableProductSlug(
                        ! empty($firstRow['slug']) ? (string) $firstRow['slug'] : (string) $firstRow['_name']
                    );
                    $product = Product::query()->create([
                        'brand_id' => $brandId,
                        'name' => $firstRow['_name'],
                        'slug' => $slug,
                        'sku' => $productSku,
                        'gtin' => $firstRow['_gtin'] ?? null,
                        'product_type' => $isMultiVariantGroup ? ProductType::Variable : ProductType::Simple,
                        'has_variants' => $isMultiVariantGroup,
                        'variation_attributes' => $variationAttributes,
                        'cost_cents' => $isPrimarySimpleCost ? $firstCostCents : null,
                        'price_cents' => $minPriceCents,
                        'promo_price_cents' => $productPromoCents,
                        'weight_grams' => $weightGrams,
                        'is_active' => $anyActive,
                    ]);
                    $created++;
                }

                // Merge categories across all rows of this product group
                $resolvedCatIds = [];
                $primaryCatId = null;
                foreach ($groupRows as $gr) {
                    if (! empty($gr['_resolved_category_ids'])) {
                        $resolvedCatIds = array_merge($resolvedCatIds, $gr['_resolved_category_ids']);
                        if ($primaryCatId === null && ! empty($gr['_primary_category_id'])) {
                            $primaryCatId = (int) $gr['_primary_category_id'];
                        }
                    }
                }
                $resolvedCatIds = array_values(array_unique($resolvedCatIds));
                if ($resolvedCatIds !== []) {
                    $existingIds = $product->categories()->pluck('categories.id')->all();
                    $merged = array_values(array_unique(array_merge($resolvedCatIds, $existingIds)));
                    $this->categoryHierarchy->syncProductCategories(
                        $product,
                        $merged,
                        $primaryCatId ?? $resolvedCatIds[0]
                    );
                }

                foreach ($groupRows as $vIdx => $row) {
                    $priceCents = (int) $row['_price_cents'];
                    $promoCents = ! empty($row['promo_price_cents']) ? (int) $row['promo_price_cents'] : null;
                    $rowWeight = $row['_weight_grams'] !== null ? max(1, (int) $row['_weight_grams']) : $weightGrams;
                    $isActive = (bool) $row['_is_active'];
                    $costProvided = (bool) $row['_cost_provided'];
                    $costCents = $row['_cost_cents'];
                    $isPrimaryVariantRow = $vIdx === 0;
                    $variantLabel = $row['_variant_name'] !== '' ? (string) $row['_variant_name'] : 'Padrão';

                    $existingVariant = ProductVariant::query()->where('sku', $row['_variant_sku'])->first();
                    if (! $existingVariant && $row['_variant_signature'] !== '') {
                        $existingVariant = $product->variants()
                            ->where('variant_signature', $row['_variant_signature'])
                            ->first();
                    }
                    if (! $existingVariant && ! $isMultiVariantGroup) {
                        $existingVariant = $product->variants()->where('is_default', true)->first();
                    }

                    $hasStockCol = (bool) $row['_has_stock_col'];
                    $newStockQty = $hasStockCol
                        ? max(0, (int) $row['_stock_qty'])
                        : ($existingVariant ? $existingVariant->stock_qty : 0);

                    if ($existingVariant) {
                        $prevStockQty = $existingVariant->stock_qty;
                        $varUpdate = [
                            'product_id' => $product->id,
                            'name' => $variantLabel !== 'Padrão' ? $variantLabel : ($existingVariant->name ?: 'Padrão'),
                            'option_values' => $row['_option_values'] !== [] ? $row['_option_values'] : $existingVariant->option_values,
                            'variant_signature' => $row['_variant_signature'] !== '' ? $row['_variant_signature'] : $existingVariant->variant_signature,
                            'price_cents' => $priceCents,
                            'promo_price_cents' => $promoCents,
                            'weight_grams' => $rowWeight,
                            'inherits_weight' => $row['_weight_grams'] === null,
                            'is_default' => $existingVariant->is_default || ($isPrimaryVariantRow && ! $product->variants()->where('is_default', true)->exists()),
                            'is_active' => $isActive,
                            'sort_order' => $vIdx,
                        ];
                        if ($costProvided) {
                            $varUpdate['cost_cents'] = $costCents;
                        }
                        $existingVariant->update($varUpdate);
                        $variantsUpdated++;

                        if ($hasStockCol && $newStockQty !== $prevStockQty) {
                            $this->inventory->adjustStock(
                                $existingVariant,
                                $newStockQty - $prevStockQty,
                                InventoryMovementType::Adjustment,
                                $actor,
                                'Importação CSV/Excel de catálogo'
                            );
                        }
                    } else {
                        $savedVariant = ProductVariant::query()->create([
                            'product_id' => $product->id,
                            'sku' => $row['_variant_sku'],
                            'name' => $variantLabel,
                            'option_values' => $row['_option_values'] !== [] ? $row['_option_values'] : null,
                            'variant_signature' => $row['_variant_signature'] !== '' ? $row['_variant_signature'] : null,
                            'price_cents' => $priceCents,
                            'promo_price_cents' => $promoCents,
                            'cost_cents' => $costProvided ? $costCents : null,
                            'stock_qty' => 0,
                            'reserved_qty' => 0,
                            'weight_grams' => $rowWeight,
                            'inherits_weight' => $row['_weight_grams'] === null,
                            'is_default' => $isPrimaryVariantRow && ! $product->variants()->where('is_default', true)->exists(),
                            'is_active' => $isActive,
                            'sort_order' => $vIdx,
                        ]);
                        $variantsCreated++;
                        if ($newStockQty > 0) {
                            $this->inventory->adjustStock(
                                $savedVariant,
                                $newStockQty,
                                InventoryMovementType::In,
                                $actor,
                                'Importação CSV/Excel (saldo inicial)'
                            );
                        }
                    }
                }
            }
        });

        return [
            'dry_run' => false,
            'total_rows' => count($preview),
            'valid_rows' => count($rows),
            'unique_products' => count($groupedValidRows),
            'created' => $created,
            'updated' => $updated,
            'variants_created' => $variantsCreated,
            'variants_updated' => $variantsUpdated,
            'pending_count' => count($pendingRows),
            'pending_rows' => $pendingRows,
            'errors' => $errors,
            'preview' => array_slice($preview, 0, 200),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $optionValues
     */
    private function buildVariantSignature(array $optionValues, string $variantName): string
    {
        if ($optionValues !== []) {
            $pairs = [];
            foreach ($optionValues as $opt) {
                $a = Str::slug((string) ($opt['attribute_slug'] ?? $opt['attribute_name'] ?? ''));
                $v = Str::slug((string) ($opt['value_slug'] ?? $opt['value'] ?? ''));
                if ($a !== '' && $v !== '') {
                    $pairs[$a] = "{$a}={$v}";
                }
            }
            if ($pairs !== []) {
                ksort($pairs);

                return implode('|', $pairs);
            }
        }

        $slug = Str::slug($variantName);

        return $slug !== '' ? "nome={$slug}" : '';
    }

    private function buildDeterministicVariantSku(string $productSku, string $variantName, string $signature): string
    {
        $tokenSource = $variantName !== '' ? $variantName : $signature;
        $slugPart = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($tokenSource)) ?: 'VAR', 0, 12));
        $hashPart = strtoupper(substr(sprintf('%08x', crc32($signature !== '' ? $signature : mb_strtolower($tokenSource))), 0, 4));

        return substr("{$productSku}-{$slugPart}-{$hashPart}", 0, 80);
    }

    /**
     * @param  list<array<string, mixed>>  $groupRows
     * @return list<array<string, mixed>>
     */
    private function buildVariationAttributesForGroup(array $groupRows, ?Product $existing): array
    {
        $buckets = [];
        if ($existing && is_array($existing->variation_attributes)) {
            foreach ($existing->variation_attributes as $axis) {
                $aSlug = (string) ($axis['slug'] ?? Str::slug((string) ($axis['name'] ?? '')));
                if ($aSlug === '') {
                    continue;
                }
                $buckets[$aSlug] = [
                    'slug' => $aSlug,
                    'name' => (string) ($axis['name'] ?? ucfirst($aSlug)),
                    'display_type' => (string) ($axis['display_type'] ?? ($aSlug === 'cor' ? 'color_swatch' : 'pill')),
                    'values' => [],
                ];
                foreach (($axis['values'] ?? []) as $val) {
                    $vLabel = is_array($val) ? (string) ($val['value'] ?? '') : (string) $val;
                    $vSlug = is_array($val) ? (string) ($val['slug'] ?? Str::slug($vLabel)) : Str::slug($vLabel);
                    if ($vLabel !== '' && $vSlug !== '') {
                        $buckets[$aSlug]['values'][$vSlug] = [
                            'slug' => $vSlug,
                            'value' => $vLabel,
                            'color_hex' => is_array($val) ? ($val['color_hex'] ?? null) : null,
                        ];
                    }
                }
            }
        }

        foreach ($groupRows as $row) {
            foreach ($row['_option_values'] as $opt) {
                $aSlug = (string) ($opt['attribute_slug'] ?? 'opcao');
                $aName = (string) ($opt['attribute_name'] ?? ucfirst($aSlug));
                $vLabel = (string) ($opt['value'] ?? '');
                $vSlug = (string) ($opt['value_slug'] ?? Str::slug($vLabel));
                if ($vLabel === '' || $vSlug === '') {
                    continue;
                }
                if (! isset($buckets[$aSlug])) {
                    $buckets[$aSlug] = [
                        'slug' => $aSlug,
                        'name' => $aName,
                        'display_type' => $aSlug === 'cor' ? 'color_swatch' : 'pill',
                        'values' => [],
                    ];
                }
                $buckets[$aSlug]['values'][$vSlug] = [
                    'slug' => $vSlug,
                    'value' => $vLabel,
                    'color_hex' => $buckets[$aSlug]['values'][$vSlug]['color_hex'] ?? null,
                ];
            }
        }

        $out = [];
        foreach ($buckets as $bucket) {
            if ($bucket['values'] !== []) {
                $out[] = [
                    'slug' => $bucket['slug'],
                    'name' => $bucket['name'],
                    'display_type' => $bucket['display_type'],
                    'values' => array_values($bucket['values']),
                ];
            }
        }

        return $out;
    }

    private function parseWeightGrams(string $raw, string $headerKey): int
    {
        $lower = mb_strtolower(trim($raw));
        if ($lower === '') {
            return 0;
        }
        $isExplicitKg = str_contains($lower, 'kg') || str_contains($headerKey, 'kg');
        $isExplicitGrams = (! $isExplicitKg) && (
            preg_match('/\bg\b|grama/', $lower) === 1
            || str_contains($headerKey, 'gram')
            || str_ends_with($headerKey, '_g')
            || str_contains($headerKey, '(g)')
        );
        $clean = preg_replace('/[^0-9,.\-]/', '', $lower) ?? '';
        if ($clean === '' || str_starts_with($clean, '-')) {
            return -1;
        }
        $hasDecimal = str_contains($clean, ',') || str_contains($clean, '.');
        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        }
        if (! is_numeric($clean)) {
            return -1;
        }
        $val = (float) $clean;
        if ($val <= 0) {
            return -1;
        }

        // Brazilian spreadsheets commonly express "Peso" in kg as decimals < 10 (e.g., 0,10 = 100g, 0,25 = 250g)
        $isKg = $isExplicitKg || (! $isExplicitGrams && $hasDecimal && $val < 10.0);

        return $isKg ? max(1, (int) round($val * 1000)) : max(1, (int) round($val));
    }

    private function parseActiveFlag(string $raw): bool
    {
        $norm = Str::ascii(mb_strtolower(trim($raw)));
        if ($norm === '') {
            return true;
        }

        return ! in_array($norm, ['0', 'false', 'nao', 'inativo', 'off'], true);
    }

    private function generateDeterministicSku(string $name): string
    {
        $norm = CategoryHierarchyService::normalizeName($name);
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($name)) ?: 'PRD', 0, 6));
        $hash = strtoupper(substr(sprintf('%08x', crc32($norm)), 0, 4));
        $base = "MF-{$prefix}-{$hash}";
        $candidate = $base;
        $suffix = 2;
        while (
            Product::query()->where('sku', $candidate)->exists()
            || ProductVariant::query()->where('sku', $candidate)->exists()
        ) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    private function resolveAvailableProductSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'produto';
        $candidate = $base;
        $suffix = 2;
        while (Product::query()->where('slug', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param  Collection<int, Category>  $allCategories
     * @param  Collection<int, Category>  $categoriesById
     * @param  array<int|string, int|string>  $overrides
     * @return array{status: string, has_unresolved: bool, error_message: string, category_ids: list<int>, primary_category_id: int|null, matched_labels: list<string>, suggestions: list<array<string, mixed>>}
     */
    private function resolveCategoriesForRow(
        string $rawCategory,
        int $rowNum,
        string $productName,
        $allCategories,
        $categoriesById,
        array $overrides,
    ): array {
        $rowOverride = $overrides["row:{$rowNum}"] ?? $overrides[$rowNum] ?? ($rawCategory !== '' ? ($overrides[$rawCategory] ?? null) : null);
        if ($rowOverride !== null && $rowOverride !== '') {
            $overrideCat = $categoriesById->get((int) $rowOverride);
            if ($overrideCat) {
                $ancestors = $this->categoryHierarchy->getAncestors((int) $overrideCat->id);
                $label = implode(' > ', array_map(fn (array $a): string => $a['name'], $ancestors));

                return [
                    'status' => 'matched',
                    'has_unresolved' => false,
                    'error_message' => '',
                    'category_ids' => [(int) $overrideCat->id],
                    'primary_category_id' => (int) $overrideCat->id,
                    'matched_labels' => [$label],
                    'suggestions' => [],
                ];
            }
        }

        if (trim($rawCategory) === '') {
            return [
                'status' => 'empty',
                'has_unresolved' => false,
                'error_message' => '',
                'category_ids' => [],
                'primary_category_id' => null,
                'matched_labels' => [],
                'suggestions' => [],
            ];
        }

        $tokens = str_contains($rawCategory, '|') && ! str_contains($rawCategory, '>')
            ? array_values(array_filter(array_map('trim', explode('|', $rawCategory))))
            : [trim($rawCategory)];

        $matchedIds = [];
        $matchedLabels = [];

        foreach ($tokens as $token) {
            $res = $this->categoryResolver->resolve($token, $allCategories, $productName);
            if ($res['status'] === 'matched' && $res['matched_category'] !== null) {
                $matchedIds[] = (int) $res['matched_category']['id'];
                $matchedLabels[] = (string) $res['matched_category']['full_path'];
            } else {
                $suggestions = $res['suggestions'];
                $suggText = $suggestions !== []
                    ? ' Sugestões: '.implode(', ', array_map(fn (array $s): string => $s['full_path'], array_slice($suggestions, 0, 3))).'.'
                    : '';

                return [
                    'status' => $res['status'],
                    'has_unresolved' => true,
                    'error_message' => "Categoria \"{$token}\" não encontrada ou ambígua.{$suggText}",
                    'category_ids' => [],
                    'primary_category_id' => null,
                    'matched_labels' => [],
                    'suggestions' => $suggestions,
                ];
            }
        }

        $matchedIds = array_values(array_unique($matchedIds));

        return [
            'status' => 'matched',
            'has_unresolved' => false,
            'error_message' => '',
            'category_ids' => $matchedIds,
            'primary_category_id' => $matchedIds[0] ?? null,
            'matched_labels' => $matchedLabels,
            'suggestions' => [],
        ];
    }

    /**
     * Reads all worksheets inside an .xlsx workbook in sheet order (supports both default
     * and prefixed OpenXML namespaces like <x:worksheet> as well as UTF-8 BOM headers).
     *
     * @return list<array{sheet: string, matrix: list<list<string>>}>
     */
    private function parseXlsxSheets(string $path): array
    {
        if (! class_exists(\ZipArchive::class) || ! class_exists(\DOMDocument::class)) {
            return [];
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        $loadDom = static function (string $rawXml): ?\DOMDocument {
            $clean = preg_replace('/^\xEF\xBB\xBF/', '', $rawXml) ?? $rawXml;
            $dom = new \DOMDocument;
            if (! @$dom->loadXML($clean, LIBXML_NONET | LIBXML_NOCDATA)) {
                return null;
            }

            return $dom;
        };

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml)) {
            $sDom = $loadDom($sharedXml);
            if ($sDom !== null) {
                foreach ($sDom->getElementsByTagNameNS('*', 'si') as $si) {
                    $buf = '';
                    foreach ($si->getElementsByTagNameNS('*', 't') as $tNode) {
                        $buf .= $tNode->textContent;
                    }
                    $sharedStrings[] = $buf;
                }
            }
        }

        $sheetTargets = [];
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (is_string($wbXml) && is_string($relsXml)) {
            $wbDom = $loadDom($wbXml);
            $relsDom = $loadDom($relsXml);
            if ($wbDom !== null && $relsDom !== null) {
                $relMap = [];
                foreach ($relsDom->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                    $id = $rel->getAttribute('Id');
                    $target = ltrim($rel->getAttribute('Target'), '/');
                    if ($id !== '' && $target !== '') {
                        $relMap[$id] = str_starts_with($target, 'xl/') ? $target : "xl/{$target}";
                    }
                }
                foreach ($wbDom->getElementsByTagNameNS('*', 'sheet') as $sh) {
                    $name = $sh->getAttribute('name') ?: 'Planilha';
                    $rId = $sh->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id')
                        ?: $sh->getAttribute('r:id');
                    if ($rId !== '' && isset($relMap[$rId])) {
                        $sheetTargets[] = ['name' => $name, 'path' => $relMap[$rId]];
                    }
                }
            }
        }

        if ($sheetTargets === []) {
            $sheetTargets[] = ['name' => 'Planilha 1', 'path' => 'xl/worksheets/sheet1.xml'];
        }

        $sheets = [];
        foreach ($sheetTargets as $target) {
            $sheetXml = $zip->getFromName($target['path']);
            if (! is_string($sheetXml)) {
                continue;
            }
            $sheetDom = $loadDom($sheetXml);
            if ($sheetDom === null) {
                continue;
            }
            $matrix = $this->parseWorksheetDom($sheetDom, $sharedStrings);
            if (count($matrix) >= 2) {
                $sheets[] = ['sheet' => $target['name'], 'matrix' => $matrix];
            }
        }

        $zip->close();

        return $sheets;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<list<string>>
     */
    private function parseWorksheetDom(\DOMDocument $dom, array $sharedStrings): array
    {
        $matrix = [];
        foreach ($dom->getElementsByTagNameNS('*', 'row') as $xmlRow) {
            $rowCells = [];
            foreach ($xmlRow->getElementsByTagNameNS('*', 'c') as $cell) {
                $ref = $cell->getAttribute('r');
                $colIdx = $this->excelColumnToIndex($ref);
                $type = $cell->getAttribute('t');
                $val = '';
                if ($type === 'inlineStr') {
                    $buf = '';
                    foreach ($cell->getElementsByTagNameNS('*', 't') as $tNode) {
                        $buf .= $tNode->textContent;
                    }
                    $val = $buf;
                } else {
                    $vNode = $cell->getElementsByTagNameNS('*', 'v')->item(0);
                    $rawV = $vNode !== null ? $vNode->textContent : '';
                    if ($type === 's') {
                        $val = $rawV !== '' ? ($sharedStrings[(int) $rawV] ?? '') : '';
                    } else {
                        $val = $rawV;
                    }
                }
                while (count($rowCells) < $colIdx) {
                    $rowCells[] = '';
                }
                $rowCells[$colIdx] = trim($val);
            }
            if (array_filter($rowCells, fn (string $v): bool => $v !== '') !== []) {
                $matrix[] = $rowCells;
            }
        }

        return $matrix;
    }

    private function excelColumnToIndex(string $cellRef): int
    {
        if (! preg_match('/^([A-Z]+)/i', $cellRef, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $candidates
     */
    private function findHeaderKey(array $headers, array $candidates): ?string
    {
        foreach ($candidates as $cand) {
            if (in_array($cand, $headers, true)) {
                return $cand;
            }
        }

        return null;
    }

    /** @param array<string, string> $assoc */
    private function parsePriceField(array $assoc): int
    {
        if (isset($assoc['price_cents']) && $assoc['price_cents'] !== '' && preg_match('/^\d+$/', $assoc['price_cents'])) {
            return (int) $assoc['price_cents'];
        }
        foreach (['preco_venda', 'preco de venda', 'preco', 'valor', 'price_brl', 'price'] as $key) {
            if (isset($assoc[$key]) && $assoc[$key] !== '') {
                $cents = $this->parseBrazilianCost($assoc[$key]);

                return $cents > 0 ? $cents : 0;
            }
        }

        return 0;
    }

    private function parseBrazilianCost(string $raw): int
    {
        $clean = trim(str_ireplace('R$', '', $raw));
        $clean = preg_replace('/[^0-9,.\-]/', '', $clean) ?? '';
        if ($clean === '' || str_starts_with($clean, '-')) {
            return -1;
        }
        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        }
        if (! is_numeric($clean)) {
            return -1;
        }

        return (int) round((float) $clean * 100);
    }

    private function formatCostDisplay(?int $cents): string
    {
        if ($cents === null) {
            return 'Não informado';
        }

        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
