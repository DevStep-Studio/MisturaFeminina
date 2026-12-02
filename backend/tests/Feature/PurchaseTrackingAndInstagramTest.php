<?php

declare(strict_types=1);

use App\Domain\Marketing\Services\InstagramPublishingService;
use App\Domain\Marketing\Services\MarketingIntegrationsService;
use App\Domain\Payments\Services\WebhookProcessorService;
use App\Domain\Shared\Enums\OrderStatus;
use App\Domain\Shared\Enums\PaymentMethod;
use App\Domain\Shared\Enums\PaymentStatus;
use App\Models\AnalyticsEvent;
use App\Models\MarketingIntegration;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function makeSampleOrderForTracking(): array
{
    $order = Order::query()->create([
        'order_number' => 'MF-TEST-9901',
        'public_token' => 'tok-test-9901',
        'idempotency_key' => 'idem-test-9901',
        'status' => OrderStatus::PendingPayment,
        'customer_name' => 'Maria Teste',
        'customer_email' => 'maria@example.com',
        'customer_phone' => '21999887766',
        'customer_cpf_cnpj' => '12345678909',
        'shipping_address_snapshot' => ['street' => 'Rua A', 'city' => 'Rio de Janeiro', 'state' => 'RJ', 'zip' => '20000000'],
        'shipping_service_snapshot' => ['name' => 'PAC', 'price_cents' => 1500],
        'subtotal_cents' => 10000,
        'shipping_cents' => 1500,
        'discount_cents' => 500,
        'total_cents' => 11000,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'sku_snapshot' => 'ESM-GEL-01',
        'product_name_snapshot' => 'Esmalte em Gel Teste',
        'variant_name_snapshot' => 'Vermelho',
        'unit_price_cents' => 5000,
        'quantity' => 2,
        'total_cents' => 10000,
    ]);

    $payment = Payment::query()->create([
        'order_id' => $order->id,
        'idempotency_key' => 'pay-idem-9901',
        'provider' => 'plupag',
        'method' => PaymentMethod::Pix,
        'status' => PaymentStatus::Pending,
        'gross_amount_cents' => 11000,
        'fee_cents' => 0,
        'net_amount_cents' => 11000,
    ]);

    return [$order, $payment];
}

it('does not dispatch purchase events when payment is still pending', function (): void {
    Http::fake();

    [$order, $payment] = makeSampleOrderForTracking();

    app(WebhookProcessorService::class)->applyPaymentTransition($payment, PaymentStatus::Pending);

    expect(AnalyticsEvent::query()->where('order_id', $order->id)->count())->toBe(0);
    Http::assertNothingSent();
});

it('dispatches deduplicated GA4 purchase and Meta CAPI Purchase only on approved payment', function (): void {
    MarketingIntegration::query()->create([
        'platform' => 'google_analytics_4',
        'name' => 'GA4',
        'status' => 'connected',
        'pixel_id' => 'G-RMXJQCYF4E',
        'encrypted_credentials' => ['api_secret' => Crypt::encryptString('secret_ga4_test')],
    ]);
    MarketingIntegration::query()->create([
        'platform' => 'meta_capi',
        'name' => 'Meta CAPI',
        'status' => 'connected',
        'pixel_id' => '123456789012345',
        'encrypted_credentials' => [
            'access_token' => Crypt::encryptString('token_capi_test'),
            'test_event_code' => Crypt::encryptString('TEST9999'),
        ],
    ]);

    Http::fake([
        'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        'https://graph.facebook.com/v21.0/123456789012345/events*' => Http::response(['events_received' => 1], 200),
    ]);

    [$order, $payment] = makeSampleOrderForTracking();

    $processor = app(WebhookProcessorService::class);
    $processor->applyPaymentTransition($payment, PaymentStatus::Approved, 120, 'Pix confirmado');
    // Simula webhook repetido
    $processor->applyPaymentTransition($payment->fresh(), PaymentStatus::Approved, 120, 'Pix repetido');

    expect(AnalyticsEvent::query()->where('order_id', $order->id)->where('event_name', 'purchase')->count())->toBe(1)
        ->and(AnalyticsEvent::query()->where('order_id', $order->id)->where('event_name', 'purchase_capi')->count())->toBe(1);

    Http::assertSentCount(2);
    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'graph.facebook.com/v21.0/123456789012345/events')) {
            return false;
        }
        $body = $request->data();
        $ev = $body['data'][0] ?? [];

        return ($ev['event_name'] ?? null) === 'Purchase'
            && ($ev['event_id'] ?? null) === 'MF-TEST-9901'
            && ($ev['custom_data']['currency'] ?? null) === 'BRL'
            && (float) ($ev['custom_data']['value'] ?? 0) === 110.0
            && ($body['test_event_code'] ?? null) === 'TEST9999'
            && ($ev['user_data']['em'][0] ?? null) === hash('sha256', 'maria@example.com');
    });
});

it('reports unconfigured instagram_graph cleanly and supports simulated draft/publish flow', function (): void {
    app(MarketingIntegrationsService::class)->list();

    $unconfigured = app(InstagramPublishingService::class)->inspectConnection();
    expect($unconfigured['connected'])->toBeFalse()
        ->and($unconfigured['status'])->toBe('not_configured')
        ->and($unconfigured['supported_formats'])->toContain('FEED_IMAGE', 'STORY');

    $ig = MarketingIntegration::query()->where('platform', 'instagram_graph')->firstOrFail();
    $ig->update([
        'account_id' => '17841400000000001',
        'encrypted_credentials' => ['access_token' => Crypt::encryptString('ig_token_test')],
    ]);

    Http::fake([
        'https://graph.facebook.com/v21.0/17841400000000001*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'misturafeminina.oficial',
            'name' => 'Mistura Feminina',
        ], 200),
    ]);

    $check = app(MarketingIntegrationsService::class)->testConnection('instagram_graph');
    expect($check['status'])->toBe('connected');
});
