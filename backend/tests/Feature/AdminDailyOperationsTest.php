<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\OrderStatus;
use App\Domain\Shared\Enums\RoleSlug;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DemoStoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DemoStoreSeeder::class);
    $this->admin = User::factory()->create(['email' => 'ops-super@misturafeminina.com.br', 'is_active' => true]);
    $this->admin->roles()->sync([Role::query()->where('slug', RoleSlug::Superadmin->value)->firstOrFail()->id]);
});

function dailyOpsOrder(array $overrides = []): Order
{
    static $n = 5000;
    $n++;

    return Order::query()->create(array_merge([
        'order_number' => "MF-OPS-{$n}",
        'public_token' => Str::uuid()->toString(),
        'idempotency_key' => "ops-{$n}-".Str::random(6),
        'is_guest' => true,
        'customer_name' => 'Cliente Ops',
        'customer_email' => 'ops@cliente.com.br',
        'customer_phone' => '11988887777',
        'shipping_address_snapshot' => ['cep' => '01001000', 'street' => 'Rua A', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP'],
        'shipping_service_snapshot' => ['carrier' => 'Correios', 'service_name' => 'PAC'],
        'subtotal_cents' => 1000, 'discount_cents' => 0, 'shipping_cents' => 0, 'tax_cents' => 0, 'total_cents' => 1000,
        'status' => OrderStatus::Paid,
        'paid_at' => now(),
    ], $overrides));
}

test('Trabalho de hoje mostra pedidos novos, pagamentos pendentes e estoque baixo', function (): void {
    $today = dailyOpsOrder(['status' => OrderStatus::Paid]);
    $pending = dailyOpsOrder(['status' => OrderStatus::PendingPayment, 'paid_at' => null]);
    $old = dailyOpsOrder(['status' => OrderStatus::Paid]);
    $old->forceFill(['created_at' => now()->subDays(3)])->save();

    $variant = ProductVariant::query()->where('is_active', true)->firstOrFail();
    $variant->forceFill(['stock_qty' => 2, 'reserved_qty' => 0, 'min_stock_alert' => 5])->save();

    $this->actingAs($this->admin);
    $data = $this->getJson('/api/v1/admin/today-work')->assertOk()->json('data');

    expect($data['cards']['new_orders_today_count'])->toBeGreaterThanOrEqual(2);
    expect($data['cards']['pending_payment_count'])->toBeGreaterThanOrEqual(1);
    expect($data['cards']['low_stock_variants_count'])->toBeGreaterThanOrEqual(1);
    expect(collect($data['low_stock_variants'])->pluck('id'))->toContain($variant->id);

    $ids = collect($this->getJson('/api/v1/admin/orders?filter=new_today')->assertOk()->json('data'))->pluck('id');
    expect($ids)->toContain($today->id)->toContain($pending->id)->not->toContain($old->id);

    $pendingIds = collect($this->getJson('/api/v1/admin/orders?status=pending_payment')->assertOk()->json('data'))->pluck('id');
    expect($pendingIds)->toContain($pending->id)->not->toContain($today->id);
});

test('Busca de pedidos por nome, telefone e número', function (): void {
    $o = dailyOpsOrder(['customer_name' => 'Joana Buscável', 'customer_phone' => '(31) 97777-1234']);
    $this->actingAs($this->admin);
    foreach (['Joana Busc', '977771234', $o->order_number] as $term) {
        $ids = collect($this->getJson('/api/v1/admin/orders?search='.urlencode($term))->assertOk()->json('data'))->pluck('id');
        expect($ids)->toContain($o->id);
    }
});

test('Histórico filtra por entidade', function (): void {
    AuditLog::query()->create(['action' => 'order.status_updated', 'entity_type' => 'order', 'entity_id' => '10']);
    AuditLog::query()->create(['action' => 'order.status_updated', 'entity_type' => 'order', 'entity_id' => '11']);
    AuditLog::query()->create(['action' => 'product.updated', 'entity_type' => 'product', 'entity_id' => '10']);
    $this->actingAs($this->admin);
    $rows = $this->getJson('/api/v1/admin/audit-logs?entity_type=order&entity_id=10')->assertOk()->json('data');
    expect($rows)->toHaveCount(1);
    expect($rows[0]['entity_id'])->toBe('10');
});

test('Exclusão em massa atinge só os produtos selecionados', function (): void {
    $products = Product::query()->whereNotIn('id', \App\Models\OrderItem::query()->whereNotNull('product_id')->select('product_id'))->take(3)->get();
    expect($products)->toHaveCount(3);
    [$a, $b, $keep] = [$products[0], $products[1], $products[2]];
    $totalBefore = Product::withTrashed()->count();

    $this->actingAs($this->admin);
    $this->postJson('/api/v1/admin/products/bulk-lifecycle/commit', [
        'selection' => ['product_ids' => [$a->id, $b->id]],
        'action' => 'delete',
        'idempotency_key' => 'ops-del-scope',
    ])->assertOk();

    expect(Product::query()->find($a->id))->toBeNull();
    expect(Product::query()->find($b->id))->toBeNull();
    expect(Product::query()->find($keep->id))->not->toBeNull();
    expect(Product::withTrashed()->count())->toBeGreaterThanOrEqual($totalBefore - 2);
});

test('Exclusão individual não afeta outros produtos', function (): void {
    $products = Product::query()->whereNotIn('id', \App\Models\OrderItem::query()->whereNotNull('product_id')->select('product_id'))->take(2)->get();
    $countBefore = Product::query()->count();
    $this->actingAs($this->admin);
    $this->deleteJson('/api/v1/admin/products/'.$products[0]->id)->assertSuccessful();
    expect(Product::query()->count())->toBe($countBefore - 1);
    expect(Product::query()->find($products[1]->id))->not->toBeNull();
});

test('Foto enviada ganha miniatura 480px automaticamente', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    $this->actingAs($this->admin);
    $path = (string) $this->postJson('/api/v1/admin/media/upload', [
        'file' => \Illuminate\Http\UploadedFile::fake()->image('foto-produto.jpg', 1200, 1200),
        'folder' => 'catalog',
    ])->assertCreated()->json('data.path');

    $thumb = preg_replace('/\.jpe?g$/', '-480.webp', str_replace('/storage/', '', $path));
    \Illuminate\Support\Facades\Storage::disk('public')->assertExists($thumb);
    [$w] = getimagesizefromstring(\Illuminate\Support\Facades\Storage::disk('public')->get($thumb));
    expect($w)->toBe(480);
});

test('Atualização de peso não mexe em preço nem estoque', function (): void {
    $product = Product::query()->whereHas('variants')->with('variants')->firstOrFail();
    $v = $product->variants->first();
    $before = [$product->price_cents, $v->price_cents, $v->stock_qty];
    $this->actingAs($this->admin);
    $this->patchJson("/api/v1/admin/products/{$product->id}/weights", [
        'weight_grams' => 75,
        'variants' => [['id' => $v->id, 'weight_grams' => 560]],
    ])->assertOk();
    $product->refresh(); $v->refresh();
    expect($product->weight_grams)->toBe(75);
    expect($v->weight_grams)->toBe(560);
    expect($v->inherits_weight)->toBeFalse();
    expect([$product->price_cents, $v->price_cents, $v->stock_qty])->toBe($before);

    $other = ProductVariant::query()->where('product_id', '!=', $product->id)->firstOrFail();
    $this->patchJson("/api/v1/admin/products/{$product->id}/weights", ['variants' => [['id' => $other->id, 'weight_grams' => 10]]])->assertStatus(422);
});

test('Juntar produtos repetidos vira um produto com variação, sem perder preço, estoque nem link', function (): void {
    $mk = function (string $name, int $price, int $stock) {
        $p = Product::query()->create([
            'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'sku' => 'MRG-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(5)),
            'product_type' => \App\Domain\Shared\Enums\ProductType::Simple, 'price_cents' => $price, 'weight_grams' => 15, 'is_active' => true,
        ]);
        $p->variants()->create(['sku' => $p->sku, 'name' => 'Padrão', 'price_cents' => $price, 'stock_qty' => $stock, 'is_active' => true, 'is_default' => true]);
        $p->images()->create(['disk' => 'public', 'path' => '/storage/products/'.$p->slug.'.jpg', 'sort_order' => 0, 'is_primary' => true]);

        return $p->fresh('variants');
    };
    $a = $mk('Lixa Teste Caixão', 199, 30);
    $b = $mk('Lixa Teste Quadrada', 199, 12);
    $c = $mk('Lixa Teste Banana', 250, 7);
    $bVariant = $b->variants->first();

    $this->actingAs($this->admin);
    $this->postJson("/api/v1/admin/products/{$a->id}/merge", [
        'attribute_name' => 'Formato',
        'name' => 'Lixa Teste 100/180',
        'options' => [
            ['product_id' => $a->id, 'value' => 'Caixão'],
            ['product_id' => $b->id, 'value' => 'Quadrada'],
            ['product_id' => $c->id, 'value' => 'Banana'],
        ],
    ])->assertOk();

    $a->refresh();
    expect($a->name)->toBe('Lixa Teste 100/180');
    expect($a->has_variants)->toBeTrue();
    expect($a->variants()->count())->toBe(3);
    expect($a->images()->count())->toBe(3);
    $bVariant->refresh();
    expect($bVariant->product_id)->toBe($a->id);
    expect($bVariant->stock_qty)->toBe(12);
    expect($bVariant->name)->toBe('Quadrada');
    expect((int) $a->variants()->where('name', 'Banana')->value('price_cents'))->toBe(250);
    expect(Product::query()->find($b->id))->toBeNull();
    expect(Product::withTrashed()->find($b->id))->not->toBeNull();

    $this->getJson('/api/v1/catalog/products/'.$b->slug)->assertJsonPath('redirect_to', fn ($v) => true);
    expect(\App\Models\SlugRedirect::query()->where('old_slug', $b->slug)->value('new_slug'))->toBe($a->slug);
    $this->getJson('/api/v1/catalog/products/'.$a->slug)->assertOk()->assertJsonCount(3, 'data.variants');
});
