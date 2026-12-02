<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Models\AnalyticsEvent;
use App\Models\MarketingIntegration;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Http;

class MetaConversionsApiService
{
    public function __construct(
        private readonly GoogleMerchantFeedService $merchantFeed,
    ) {}

    /**
     * Dispara evento Purchase server-side via Meta Conversions API (CAPI) com deduplicação por order_number.
     * Nunca lança exceção para não bloquear a confirmação financeira do pedido.
     *
     * @return array{sent: bool, reason: string, event_id: string}
     */
    public function sendPurchase(Order $order): array
    {
        $eventId = (string) $order->order_number;
        $dedupSession = "capi:purchase:order:{$order->id}";

        $alreadySent = AnalyticsEvent::query()
            ->where('event_name', 'purchase_capi')
            ->where('session_id', $dedupSession)
            ->exists();

        if ($alreadySent) {
            return ['sent' => false, 'reason' => 'already_dispatched', 'event_id' => $eventId];
        }

        $integration = MarketingIntegration::query()->where('platform', 'meta_capi')->first();
        if (! $integration) {
            return ['sent' => false, 'reason' => 'integration_missing', 'event_id' => $eventId];
        }

        $pixelId = trim((string) ($integration->pixel_id ?? ''));
        $creds = $this->merchantFeed->decryptCredentials($integration->encrypted_credentials);
        $accessToken = trim((string) ($creds['access_token'] ?? ''));
        $testEventCode = trim((string) ($creds['test_event_code'] ?? ($integration->settings['test_event_code'] ?? '')));

        if ($pixelId === '' || $accessToken === '') {
            return ['sent' => false, 'reason' => 'credentials_not_configured', 'event_id' => $eventId];
        }

        $order->loadMissing(['items', 'user']);

        $contents = $order->items->map(fn (OrderItem $it): array => [
            'id' => (string) $it->sku_snapshot,
            'quantity' => (int) $it->quantity,
            'item_price' => round(((int) $it->unit_price_cents) / 100, 2),
        ])->values()->all();

        $email = mb_strtolower(trim((string) ($order->customer_email ?? $order->user?->email ?? '')));
        $phoneDigits = preg_replace('/\D+/', '', (string) ($order->customer_phone ?? $order->user?->phone ?? '')) ?: '';
        if ($phoneDigits !== '' && ! str_starts_with($phoneDigits, '55') && strlen($phoneDigits) <= 11) {
            $phoneDigits = '55' . $phoneDigits;
        }

        $userData = array_filter([
            'em' => $email !== '' ? [hash('sha256', $email)] : null,
            'ph' => $phoneDigits !== '' ? [hash('sha256', $phoneDigits)] : null,
            'country' => [hash('sha256', 'br')],
            'external_id' => $order->user_id ? [hash('sha256', (string) $order->user_id)] : null,
        ]);

        $payload = [
            'data' => [
                [
                    'event_name' => 'Purchase',
                    'event_time' => ($order->paid_at ?? now())->timestamp,
                    'event_id' => $eventId,
                    'action_source' => 'website',
                    'user_data' => $userData,
                    'custom_data' => [
                        'currency' => 'BRL',
                        'value' => round(((int) $order->total_cents) / 100, 2),
                        'order_id' => $eventId,
                        'contents' => $contents,
                        'content_type' => 'product',
                        'num_items' => (int) $order->items->sum('quantity'),
                    ],
                ],
            ],
        ];

        if ($testEventCode !== '') {
            $payload['test_event_code'] = $testEventCode;
        }

        try {
            $res = Http::timeout(8)
                ->acceptJson()
                ->post("https://graph.facebook.com/v21.0/{$pixelId}/events?access_token=" . urlencode($accessToken), $payload);

            if ($res->successful()) {
                AnalyticsEvent::query()->create([
                    'session_id' => $dedupSession,
                    'user_id' => null,
                    'order_id' => $order->id,
                    'event_name' => 'purchase_capi',
                    'path' => '/webhook/payment',
                    'payload' => [
                        'transaction_id' => $eventId,
                        'value' => round(((int) $order->total_cents) / 100, 2),
                        'currency' => 'BRL',
                        'events_received' => $res->json('events_received'),
                        'is_test' => $testEventCode !== '',
                    ],
                ]);

                return ['sent' => true, 'reason' => 'ok', 'event_id' => $eventId];
            }

            return ['sent' => false, 'reason' => 'http_' . $res->status(), 'event_id' => $eventId];
        } catch (\Throwable) {
            return ['sent' => false, 'reason' => 'network_error', 'event_id' => $eventId];
        }
    }
}
