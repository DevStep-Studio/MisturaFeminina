<?php

declare(strict_types=1);

use App\Domain\Settings\Services\StoreSettingsService;
use App\Domain\Settings\Support\StoreOffers;
use App\Models\Coupon;
use App\Models\ProductVariant;
use Database\Seeders\DemoStoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DemoStoreSeeder::class);
});

function offerSettings(array $values): void
{
    app(StoreSettingsService::class)->setMany($values, 'storefront', true);
}

test('only one main coupon is advertised, with its real conditions', function (): void {
    offerSettings([
        'popup_coupon_code' => 'BEMVINDA10',
        'benefits_row' => [['icon' => 'tag', 'title' => 'Desconto de 10%', 'subtitle' => 'cupom: PRIMEIRACOMPRA']],
    ]);

    $data = $this->getJson('/api/v1/storefront/bootstrap')->assertOk()->json('data');

    expect($data['featured_coupon']['code'])->toBe('BEMVINDA10')
        ->and($data['featured_coupon']['headline'])->toBe('Na sua primeira compra, use o cupom BEMVINDA10 e ganhe 10% OFF')
        ->and($data['featured_coupon']['conditions'])->toContain('Compras a partir de R$ 50,00')
        ->and($data['featured_coupon']['conditions'])->toContain('Somente na primeira compra')
        ->and($data['settings']['benefits_row'][0]['subtitle'])->toBe('cupom: BEMVINDA10')
        ->and($data['settings']['popup_coupon_code'])->toBe('BEMVINDA10');
});

test('without the first-purchase rule the copy never says "primeira compra"', function (): void {
    Coupon::query()->where('code', 'BEMVINDA10')->update([
        'first_purchase_only' => false,
        'max_uses_per_user' => 3,
        'ends_at' => '2030-01-31 23:59:00',
    ]);
    offerSettings(['popup_coupon_code' => 'BEMVINDA10']);

    $coupon = $this->getJson('/api/v1/storefront/bootstrap')->json('data.featured_coupon');

    expect($coupon['headline'])->toBe('Use o cupom BEMVINDA10 e ganhe 10% OFF')
        ->and($coupon['conditions'])->toContain('Até 3 usos por cliente')
        ->and($coupon['conditions'])->not->toContain('Somente na primeira compra')
        ->and($coupon['conditions'])->toContain('Válido até 31/01/2030');
});

test('PRIMEIRACOMPRA is no longer accepted in the cart', function (): void {
    $variant = ProductVariant::query()->where('is_active', true)->firstOrFail();
    $token = $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'quantity' => 20])->headers->get('X-Cart-Token');

    $this->withHeader('X-Cart-Token', $token)
        ->postJson('/api/v1/cart/coupon', ['code' => 'PRIMEIRACOMPRA'])
        ->assertStatus(422)
        ->assertJsonPath('errors.code.0', 'Cupom inválido ou inativo.');
});

test('an inactive or expired configured coupon is never advertised', function (): void {
    offerSettings(['popup_coupon_code' => 'DESCONTO10']);

    $coupon = $this->getJson('/api/v1/storefront/bootstrap')->json('data.featured_coupon');
    expect($coupon['code'])->not->toBe('DESCONTO10');

    Coupon::query()->where('type', '!=', 'free_shipping')->update(['ends_at' => now()->subDay()]);
    $data = $this->getJson('/api/v1/storefront/bootstrap')->json('data');

    expect($data['featured_coupon'])->toBeNull()
        ->and($data['settings']['popup_enabled'])->toBeFalse()
        ->and(collect($data['settings']['benefits_row'])->pluck('subtitle')->implode(' '))->not->toContain('cupom');
});

test('Mercado Pago checkout is cash-only, so no installment promise is shown', function (): void {
    offerSettings([
        'payment_provider' => 'mercadopago',
        'max_installments' => 6,
        'benefits_ticker' => ['Frete grátis acima de R$ 299,00*', 'Parcelamento em 6x s/juros'],
        'benefits_row' => [['icon' => 'credit-card', 'title' => 'Parcelamento', 'subtitle' => 'Em até 6x sem juros']],
    ]);

    $data = $this->getJson('/api/v1/storefront/bootstrap')->assertOk()->json('data');
    $all = json_encode([$data['settings']['benefits_ticker'], $data['settings']['benefits_row']], JSON_UNESCAPED_UNICODE);

    expect($data['settings']['card_installments_max'])->toBe(1)
        ->and($all)->not->toMatch('/\dx\s*(s\/|sem)\s*juros/i')
        ->and($data['settings']['benefits_ticker'])->toContain('Pix, boleto ou cartão à vista')
        ->and($data['settings']['benefits_ticker'])->toContain('Frete grátis a partir de R$ 150,00*')
        ->and($data['settings']['free_shipping_from_cents'])->toBe(15000)
        ->and(collect($data['promo_products'])->every(fn ($p) => $p['installments_count'] === 1))->toBeTrue();
});

test('installments respect the gateway limit and the minimum installment value', function (): void {
    $config = ['payment_provider' => 'plupag', 'max_installments' => 6, 'installment_min_value_cents' => 2000];

    expect(StoreOffers::installmentsFor(1300, $config))->toBe([1, 1300])
        ->and(StoreOffers::installmentsFor(6000, $config))->toBe([3, 2000])
        ->and(StoreOffers::installmentsFor(30000, $config))->toBe([6, 5000])
        ->and(StoreOffers::sanitize(['payment_provider' => 'plupag', 'max_installments' => 3, 'benefits_ticker' => ['Parcelamento em 6x s/juros']], null)['benefits_ticker'])
        ->toBe(['Parcelamento em 3x s/juros']);
});
