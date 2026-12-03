<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\ProductType;
use App\Domain\Shared\Enums\RoleSlug;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DemoStoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DemoStoreSeeder::class);
});

function createCompletionAdmin(string $email = 'completion-admin@misturafeminina.com.br'): User
{
    $user = User::factory()->create([
        'name' => 'Admin Completion',
        'email' => $email,
        'is_active' => true,
    ]);
    $role = Role::query()->where('slug', RoleSlug::Admin->value)->firstOrFail();
    $user->roles()->sync([$role->id]);

    return $user;
}

test('storefront events endpoint accepts public telemetry without CSRF 419 error', function (): void {
    $response = $this->withHeaders([
        'Origin' => 'https://misturafeminina.com.br',
        'Referer' => 'https://misturafeminina.com.br/produto/esmalte-gel',
    ])->postJson('/api/v1/storefront/events', [
        'session_id' => 'test-sess-csrf-01',
        'event_name' => 'page_view',
        'page_path' => '/produto/esmalte-gel',
    ]);

    expect($response->status())->not->toBe(419);
    $response->assertSuccessful();
});

test('newly created products with initial stock can be permanently deleted individually and in bulk without affecting unselected or order-linked products', function (): void {
    $admin = createCompletionAdmin('delete-test@misturafeminina.com.br');
    $this->actingAs($admin);

    $category = Category::query()->where('is_active', true)->firstOrFail();

    // Create 3 products via admin API with positive initial stock (creates initial seed StockMovement)
    $createProduct = function (string $name, string $sku) use ($category): int {
        $res = $this->postJson('/api/v1/admin/products', [
            'name' => $name,
            'sku' => $sku,
            'product_type' => 'simple',
            'price_cents' => 2990,
            'stock_qty' => 15,
            'weight_grams' => 120,
            'is_active' => true,
            'category_ids' => [$category->id],
        ])->assertCreated();

        return (int) $res->json('data.id');
    };

    $singleId = $createProduct('Produto Teste Exclusao Individual', 'TEST-DEL-01');
    $bulkAId = $createProduct('Produto Teste Exclusao Lote A', 'TEST-DEL-02');
    $bulkBId = $createProduct('Produto Teste Exclusao Lote B', 'TEST-DEL-03');
    $untouchedId = $createProduct('Produto Teste Preservado', 'TEST-KEEP-01');
    $orderedId = $createProduct('Produto Teste Com Pedido', 'TEST-ORD-01');

    // Confirm initial seed stock movement exists (the exact condition that previously blocked permanent delete)
    $singleProduct = Product::query()->with('variants')->findOrFail($singleId);
    expect(InventoryMovement::query()->whereIn('product_variant_id', $singleProduct->variants->pluck('id'))->count())->toBeGreaterThan(0);

    // Link orderedId to an order
    $orderedProduct = Product::query()->with('variants')->findOrFail($orderedId);
    $order = Order::query()->create([
        'order_number' => 'MF-TEST-DEL-001',
        'public_token' => Str::uuid()->toString(),
        'idempotency_key' => 'idem-test-del-'.Str::random(6),
        'is_guest' => true,
        'customer_name' => 'Cliente Teste',
        'customer_email' => 'cliente-del@example.com',
        'customer_phone' => '21999990000',
        'shipping_address_snapshot' => ['cep' => '26383000', 'street' => 'Rua Teste', 'number' => '10', 'neighborhood' => 'Centro', 'city' => 'Queimados', 'state' => 'RJ'],
        'shipping_service_snapshot' => ['carrier' => 'Correios', 'service_name' => 'PAC'],
        'status' => 'pending_payment',
        'subtotal_cents' => 2990,
        'discount_cents' => 0,
        'shipping_cents' => 0,
        'tax_cents' => 0,
        'total_cents' => 2990,
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $orderedProduct->id,
        'product_variant_id' => $orderedProduct->variants->first()?->id,
        'sku_snapshot' => $orderedProduct->sku,
        'product_name_snapshot' => $orderedProduct->name,
        'variant_name_snapshot' => 'Padrão',
        'unit_price_cents' => 2990,
        'quantity' => 1,
        'total_cents' => 2990,
    ]);

    // 1. Individual permanent delete succeeds even with initial seed StockMovement
    $this->deleteJson("/api/v1/admin/products/{$singleId}/force")->assertOk();
    expect(Product::withTrashed()->find($singleId))->toBeNull();

    // 2. Order-linked product CANNOT be force-deleted
    $this->deleteJson("/api/v1/admin/products/{$orderedId}/force")->assertStatus(409);
    expect(Product::withTrashed()->find($orderedId))->not->toBeNull();

    // 3. Bulk lifecycle preview reports bulkA and bulkB as deletable and orderedId as blocked
    $preview = $this->postJson('/api/v1/admin/products/bulk-lifecycle/preview', [
        'selection' => ['product_ids' => [$bulkAId, $bulkBId, $orderedId]],
        'action' => 'delete',
    ])->assertOk()->json('data');

    expect((int) $preview['deletable_count'])->toBe(2);
    expect((int) $preview['blocked_count'])->toBe(1);

    // 4. Bulk commit permanently deletes bulkA & bulkB, archives orderedId, leaves untouchedId intact
    $commit = $this->postJson('/api/v1/admin/products/bulk-lifecycle/commit', [
        'selection' => ['product_ids' => [$bulkAId, $bulkBId, $orderedId]],
        'action' => 'delete',
        'idempotency_key' => 'test-bulk-del-with-initial-stock',
        'archive_blocked' => true,
    ])->assertOk()->json('data');

    expect((int) $commit['counts']['completed'])->toBe(3);
    expect(Product::withTrashed()->find($bulkAId))->toBeNull();
    expect(Product::withTrashed()->find($bulkBId))->toBeNull();
    expect(Product::withTrashed()->find($orderedId)?->trashed())->toBeTrue();
    expect(Product::query()->find($untouchedId))->not->toBeNull();
});

test('spreadsheet import groups variants under one product, re-imports idempotently without duplicates, and reports per-row errors', function (): void {
    $admin = createCompletionAdmin('import-test@misturafeminina.com.br');
    $this->actingAs($admin);

    $category = Category::query()->where('is_active', true)->firstOrFail();

    $csvContent = implode("\n", [
        'Nome;Categoria;Marca;Preco;Estoque;Peso;Cor;Tamanho',
        "Gel Construtor Planilha;{$category->name};Marca Planilha;34,90;12;0,18;Nude;15g",
        "Gel Construtor Planilha;{$category->name};Marca Planilha;39,90;8;0,25;Nude;30g",
        "Gel Construtor Planilha;{$category->name};Marca Planilha;34,90;5;0,18;Rosa Bebê;15g",
        "Esmalte Cor Unica;{$category->name};Marca Planilha;19,90;20;0,08;Vermelho Rubi;",
        "Top Coat Simples Planilha;{$category->name};Marca Planilha;24,90;15;0,10;;",
        "Produto Linha Invalida;{$category->name};Marca Planilha;0;-3;abc;;",
    ]);

    $makeFile = static fn (): UploadedFile => UploadedFile::fake()->createWithContent('catalogo-variantes.csv', $csvContent);

    // 1. Dry-run preview does not persist anything
    $beforeCount = Product::query()->count();
    $preview = $this->post('/api/v1/admin/catalog/import-csv', [
        'file' => $makeFile(),
        'dry_run' => '1',
    ], ['Accept' => 'application/json'])->assertOk()->json('data');

    expect($preview['dry_run'])->toBeTrue();
    expect((int) $preview['unique_products'])->toBe(3);
    expect(count($preview['errors']))->toBeGreaterThanOrEqual(1);
    expect(Product::query()->count())->toBe($beforeCount);

    // 2. Commit with skip_invalid=0 is blocked by invalid row; skip_invalid=1 commits valid rows and reports invalid row error
    $blocked = $this->post('/api/v1/admin/catalog/import-csv', [
        'file' => $makeFile(),
        'dry_run' => '0',
        'skip_invalid' => '0',
    ], ['Accept' => 'application/json'])->assertOk()->json('data');
    expect((int) $blocked['variants_created'])->toBe(0);
    expect(Product::query()->count())->toBe($beforeCount);

    $commit = $this->post('/api/v1/admin/catalog/import-csv', [
        'file' => $makeFile(),
        'dry_run' => '0',
        'skip_invalid' => '1',
    ], ['Accept' => 'application/json'])->assertOk()->json('data');

    expect((int) $commit['created'])->toBe(3);
    expect((int) $commit['variants_created'])->toBe(5);
    expect(count($commit['errors']))->toBeGreaterThanOrEqual(1);

    $gel = Product::query()->where('name', 'Gel Construtor Planilha')->with(['variants', 'brand', 'categories'])->first();
    expect($gel)->not->toBeNull();
    expect($gel?->product_type)->toBe(ProductType::Variable);
    expect((bool) $gel?->has_variants)->toBeTrue();
    expect($gel?->variants)->toHaveCount(3);
    expect($gel?->brand?->name)->toBe('Marca Planilha');
    expect($gel?->categories->pluck('id')->all())->toContain($category->id);

    $simple = Product::query()->where('name', 'Top Coat Simples Planilha')->with('variants')->first();
    expect($simple)->not->toBeNull();
    expect($simple?->product_type)->toBe(ProductType::Simple);
    expect($simple?->variants)->toHaveCount(1);
    expect($simple?->weight_grams)->toBe(100);

    // 3. Re-import same spreadsheet produces zero duplicate products and zero duplicate variants
    $reimport = $this->post('/api/v1/admin/catalog/import-csv', [
        'file' => $makeFile(),
        'dry_run' => '0',
        'skip_invalid' => '1',
    ], ['Accept' => 'application/json'])->assertOk()->json('data');

    expect((int) $reimport['created'])->toBe(0);
    expect((int) $reimport['variants_created'])->toBe(0);
    expect((int) $reimport['updated'])->toBe(3);
    expect((int) $reimport['variants_updated'])->toBe(5);
    expect(Product::query()->where('name', 'Gel Construtor Planilha')->count())->toBe(1);
    expect(ProductVariant::query()->where('product_id', $gel?->id)->count())->toBe(3);
});

test('admin categories list excludes soft-deleted products from counts and brands CRUD preserves linked products', function (): void {
    $admin = createCompletionAdmin('brands-cats-test@misturafeminina.com.br');
    $this->actingAs($admin);

    // Create brand
    $brandRes = $this->postJson('/api/v1/admin/brands', [
        'name' => 'Marca Completa Teste',
        'logo_path' => '/storage/brands/teste.webp',
        'description' => 'Descricao inicial da marca',
        'seo_title' => 'Marca Completa',
        'seo_description' => 'SEO inicial',
        'is_featured' => true,
        'is_active' => true,
    ])->assertCreated()->json('data');

    $brandId = (int) $brandRes['id'];

    // Duplicate brand name returns 422
    $this->postJson('/api/v1/admin/brands', [
        'name' => 'Marca Completa Teste',
    ])->assertStatus(422);

    // Link a product to brand & category
    $category = Category::query()->where('is_active', true)->firstOrFail();
    $productRes = $this->postJson('/api/v1/admin/products', [
        'name' => 'Produto Vinculado Marca',
        'sku' => 'TEST-BRAND-01',
        'brand_id' => $brandId,
        'product_type' => 'simple',
        'price_cents' => 1990,
        'stock_qty' => 5,
        'weight_grams' => 80,
        'is_active' => true,
        'category_ids' => [$category->id],
    ])->assertCreated()->json('data');
    $productId = (int) $productRes['id'];

    // Admin brands list returns accurate products_count
    $brandsList = $this->getJson('/api/v1/admin/brands')->assertOk()->json('data');
    $foundBrand = collect($brandsList)->firstWhere('id', $brandId);
    expect((int) $foundBrand['products_count'])->toBe(1);

    // Update brand including clearing nullable fields -> linked product stays attached
    $updatedBrand = $this->putJson("/api/v1/admin/brands/{$brandId}", [
        'name' => 'Marca Completa Editada',
        'logo_path' => null,
        'description' => null,
        'seo_title' => 'Marca Editada SEO',
        'seo_description' => null,
        'is_featured' => false,
        'is_active' => true,
    ])->assertOk()->json('data');

    expect($updatedBrand['name'])->toBe('Marca Completa Editada');
    expect($updatedBrand['logo_path'])->toBeNull();
    expect($updatedBrand['description'])->toBeNull();
    expect(Product::query()->find($productId)?->brand_id)->toBe($brandId);

    // Soft-delete product and confirm admin category count excludes trashed product
    $beforeCats = collect($this->getJson('/api/v1/admin/categories')->assertOk()->json('data'));
    $beforeCount = (int) $beforeCats->firstWhere('id', $category->id)['direct_products_count'];

    $this->deleteJson("/api/v1/admin/products/{$productId}")->assertOk();

    $afterCats = collect($this->getJson('/api/v1/admin/categories')->assertOk()->json('data'));
    $afterCount = (int) $afterCats->firstWhere('id', $category->id)['direct_products_count'];
    expect($afterCount)->toBe($beforeCount - 1);

    // Clean up test brand
    $this->deleteJson("/api/v1/admin/brands/{$brandId}")->assertOk();
    expect(Brand::query()->find($brandId))->toBeNull();
});
