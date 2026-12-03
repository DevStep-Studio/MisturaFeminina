<?php

declare(strict_types=1);

use App\Console\Commands\EnsureTestProductCommand;
use App\Domain\Orders\Services\OrderAdminInsightsService;
use App\Domain\Shared\Enums\OrderStatus;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\User;
use Database\Seeders\DemoStoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DemoStoreSeeder::class);
    Mail::fake();
    realPaymentFakes();
});

function ensureTestProduct(): Product
{
    test()->artisan('catalog:ensure-test-product')->assertSuccessful();

    return Product::query()->where('is_test', true)->firstOrFail();
}

function makeOrderWith(ProductVariant $variant, array $overrides = []): Order
{
    $order = Order::query()->create(array_merge([
        'order_number' => 'MF-'.date('Ymd').'-'.strtoupper(Str::random(6)),
        'public_token' => Str::uuid()->toString(),
        'idempotency_key' => Str::uuid()->toString(),
        'customer_name' => 'Cliente Teste',
        'customer_email' => 'pedido-teste@example.com',
        'customer_phone' => '(11) 98888-7777',
        'status' => OrderStatus::PendingPayment,
        'payment_provider' => 'mercadopago',
        'payment_environment' => 'sandbox',
        'payment_method' => 'pix',
        'subtotal_cents' => 1, 'discount_cents' => 0, 'shipping_cents' => 0, 'total_cents' => 1,
        'shipping_address_snapshot' => ['cep' => '01310100', 'street' => 'Av Paulista', 'number' => '1000', 'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'state' => 'SP'],
        'shipping_service_snapshot' => ['service_name' => 'PAC'],
    ], $overrides));
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_id' => $variant->product_id, 'product_variant_id' => $variant->id,
        'product_name_snapshot' => $variant->product->name, 'variant_name_snapshot' => $variant->name, 'sku_snapshot' => $variant->sku,
        'quantity' => 1, 'unit_price_cents' => 1, 'total_cents' => 1,
    ]);

    return $order;
}

test('ensure-test-product is idempotent, costs exactly R$ 0,01 and has the expected slug', function (): void {
    $first = ensureTestProduct();
    $this->artisan('catalog:ensure-test-product')->assertSuccessful();

    expect(Product::query()->where('is_test', true)->count())->toBe(1)
        ->and(Product::query()->where('slug', EnsureTestProductCommand::SLUG)->count())->toBe(1);
    $product = $first->fresh();
    expect($product->slug)->toBe('produto-de-teste-uso-interno')
        ->and($product->name)->toBe('Produto de teste — uso interno')
        ->and($product->price_cents)->toBe(1)
        ->and($product->promo_price_cents)->toBeNull()
        ->and($product->images()->count())->toBe(0)
        ->and($product->description)->toBe('Produto exclusivo para testes do processo de compra e pagamento.');
    $variants = ProductVariant::query()->where('product_id', $product->id)->get();
    expect($variants)->toHaveCount(1)
        ->and($variants->first()->price_cents)->toBe(1)
        ->and($variants->first()->stock_qty)->toBeGreaterThanOrEqual(1);
});

test('test product is reachable by slug but excluded from listings, search, sitemap and feeds', function (): void {
    $product = ensureTestProduct();

    $this->getJson("/api/v1/catalog/products/{$product->slug}")->assertOk()->assertJsonPath('data.slug', $product->slug);

    $slugs = fn ($res) => collect($res->json('data'))->pluck('slug')->all();
    expect($slugs($this->getJson('/api/v1/catalog/products?per_page=100')))->not->toContain($product->slug);
    expect($this->getJson('/api/v1/catalog/search?q=teste')->getContent())->not->toContain($product->slug);
    expect($this->getJson('/api/v1/storefront/bootstrap')->getContent())->not->toContain($product->slug);
    expect($this->getJson('/api/v1/storefront/home')->getContent())->not->toContain($product->slug);
    expect($this->get('/sitemap.xml')->getContent())->not->toContain($product->slug);
    expect($this->get('/merchant-feed.xml')->getContent())->not->toContain($product->slug);
});

test('orders with test product get flag, filter and search; consent states derive from real records', function (): void {
    $product = ensureTestProduct();
    $testVariant = ProductVariant::query()->where('product_id', $product->id)->firstOrFail();
    $normalVariant = ProductVariant::query()->where('product_id', '!=', $product->id)->where('is_active', true)->firstOrFail();
    $testOrder = makeOrderWith($testVariant, ['customer_name' => 'Fulana Teste']);
    $normalOrder = makeOrderWith($normalVariant, ['customer_name' => 'Cliente Normal', 'customer_phone' => '1133334444']);
    $admin = User::query()->where('email', 'admin@misturafeminina.local')->firstOrFail();

    $list = $this->actingAs($admin)->getJson('/api/v1/admin/orders?has_test_product=1')->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$testOrder->id])
        ->and($list->json('data.0.contains_test_product'))->toBeTrue();

    $all = collect($this->actingAs($admin)->getJson('/api/v1/admin/orders')->json('data'))->keyBy('id');
    expect($all[$normalOrder->id]['contains_test_product'])->toBeFalse();

    $bySearch = fn (string $q) => collect($this->actingAs($admin)->getJson('/api/v1/admin/orders?search='.urlencode($q))->json('data'))->pluck('id')->all();
    expect($bySearch((string) $testOrder->id))->toContain($testOrder->id)
        ->and($bySearch($testOrder->order_number))->toBe([$testOrder->id])
        ->and($bySearch('Produto de teste'))->toBe([$testOrder->id])
        ->and($bySearch('98888-7777'))->toContain($testOrder->id)
        ->and($bySearch('Cliente Normal'))->toBe([$normalOrder->id]);

    $detail = $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$testOrder->id}")->assertOk();
    expect($detail->json('data.contains_test_product'))->toBeTrue()
        ->and($detail->json('data.cancellation_state.states'))->toBe([])
        ->and($detail->json('data.whatsapp_phone'))->toBe('5511988887777')
        ->and($detail->json('data.marketing_preference.checkout_opt_in'))->toBeFalse();

    // Nunca auto-cancela
    expect($testOrder->fresh()->status)->toBe(OrderStatus::PendingPayment);

    $payment = Payment::query()->create([
        'order_id' => $testOrder->id, 'provider' => 'mercadopago', 'idempotency_key' => Str::uuid()->toString(),
        'method' => 'pix', 'gross_amount_cents' => 1, 'status' => 'cancelled',
    ]);
    Refund::query()->create(['order_id' => $testOrder->id, 'payment_id' => $payment->id, 'amount_cents' => 1, 'reason' => 'teste', 'status' => 'pending']);
    $testOrder->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
    $states = $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$testOrder->id}")->json('data.cancellation_state.states');
    expect($states)->toEqualCanonicalizing(['order_cancelled', 'payment_cancelled', 'refund_requested']);
});

test('admin order routes require auth and orders.view permission', function (): void {
    $product = ensureTestProduct();
    $order = makeOrderWith(ProductVariant::query()->where('product_id', $product->id)->firstOrFail());
    $customer = User::query()->where('email', 'cliente@misturafeminina.local')->firstOrFail();

    $this->getJson('/api/v1/admin/orders')->assertUnauthorized();
    $this->actingAs($customer)->getJson('/api/v1/admin/orders')->assertForbidden();
    $this->actingAs($customer)->getJson("/api/v1/admin/orders/{$order->id}")->assertForbidden();

    // Endpoint público de rastreio não expõe PII
    $public = $this->getJson("/api/v1/orders/track/{$order->public_token}")->assertOk()->getContent();
    expect($public)->not->toContain('pedido-teste@example.com')->not->toContain('98888')->not->toContain('Av Paulista');
});

test('WhatsApp normalization only accepts valid BR mobile numbers', function (?string $raw, ?string $expected): void {
    expect(OrderAdminInsightsService::normalizeWhatsappPhone($raw))->toBe($expected);
})->with([
    ['(11) 98888-7777', '5511988887777'],
    ['+55 21 99999-0000', '5521999990000'],
    ['5511988887777', '5511988887777'],
    ['1133334444', null],
    ['11 8888-7777', null],
    ['98888-7777', null],
    ['', null],
    [null, null],
    ['(10) 98888-7777', null],
]);

test('checkout marketing consent is optional, unchecked by default and recorded with timestamp', function (): void {
    $product = ensureTestProduct();
    $variant = ProductVariant::query()->where('product_id', $product->id)->firstOrFail();

    $buy = function (array $extra, string $email) use ($variant): Order {
        $token = $this->withHeader('X-Cart-Token', Str::uuid()->toString())->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'quantity' => 1])->assertCreated()->json('data.token');
        $quote = $this->withHeader('X-Cart-Token', $token)->postJson('/api/v1/cart/shipping/quote', ['cep' => '01310100'])->assertOk()->json('data.options.0.quote_id');
        $body = ['customer_name' => 'Cliente Checkout', 'customer_email' => $email, 'customer_phone' => '11999999999', 'customer_cpf_cnpj' => '52998224725', 'shipping_quote_id' => $quote, 'shipping_address' => ['cep' => '01310100', 'street' => 'Av Paulista', 'number' => '100', 'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'state' => 'SP'], 'payment_method' => 'pix'];
        $res = $this->withHeaders(['X-Cart-Token' => $token, 'X-Idempotency-Key' => Str::uuid()->toString()])->postJson('/api/v1/checkout', [...$body, ...$extra])->assertCreated();
        expect($res->json('data.order.is_test'))->toBeTrue();

        return Order::query()->where('public_token', $res->json('data.order.public_token'))->firstOrFail();
    };

    $without = $buy([], 'sem-consent@example.com');
    expect($without->marketing_opt_in)->toBeFalse()
        ->and($without->marketing_opt_in_at)->toBeNull()
        ->and(NewsletterSubscription::query()->where('email', 'sem-consent@example.com')->exists())->toBeFalse()
        ->and($without->total_cents)->toBeGreaterThanOrEqual(1);
    expect(OrderItem::query()->where('order_id', $without->id)->value('unit_price_cents'))->toBe(1);

    $with = $buy(['marketing_opt_in' => true], 'com-consent@example.com');
    expect($with->marketing_opt_in)->toBeTrue()
        ->and($with->marketing_opt_in_at)->not->toBeNull();
    $sub = NewsletterSubscription::query()->where('email', 'com-consent@example.com')->firstOrFail();
    expect($sub->unsubscribed_at)->toBeNull()->and($sub->unsubscribe_token)->not->toBeEmpty();
});
