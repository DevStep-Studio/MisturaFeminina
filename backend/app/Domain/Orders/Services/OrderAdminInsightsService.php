<?php

declare(strict_types=1);

namespace App\Domain\Orders\Services;

use App\Models\CustomerProfile;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use BackedEnum;

/**
 * Dados derivados para o admin de pedidos. Tudo vem de registros reais
 * (Order, Payment, Refund, NewsletterSubscription, CustomerProfile); nada é presumido.
 */
class OrderAdminInsightsService
{
    private const REFUND_PENDING = ['pending', 'processing', 'requested', 'in_process'];

    private const REFUND_CONFIRMED = ['completed', 'approved', 'refunded', 'succeeded', 'done'];

    /**
     * Normaliza telefone BR para WhatsApp: exige celular válido 55 + DDD + 9 dígitos (começando com 9).
     * Retorna null se incompleto/inválido. Não confirma que o número tem WhatsApp.
     */
    public static function normalizeWhatsappPhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if ($digits === '') {
            return null;
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) === 11) {
            $digits = '55'.$digits;
        }
        if (strlen($digits) !== 13 || ! str_starts_with($digits, '55')) {
            return null;
        }
        $ddd = (int) substr($digits, 2, 2);
        if ($ddd < 11 || $ddd > 99 || $ddd % 10 === 0) {
            return null;
        }
        if ($digits[4] !== '9') {
            return null;
        }

        return $digits;
    }

    /**
     * @return array{states: list<string>, labels: list<string>}
     */
    public function cancellationStates(Order $order): array
    {
        $order->loadMissing(['payments', 'refunds']);
        $states = [];

        $orderStatus = self::value($order->status);
        if ($orderStatus === 'cancelled' || $order->cancelled_at !== null) {
            $states[] = 'order_cancelled';
        }

        $hasUnknown = false;
        foreach ($order->payments as $payment) {
            $ps = self::value($payment->status);
            if ($ps === 'cancelled') {
                $states[] = 'payment_cancelled';
            } elseif (in_array($ps, ['refunded', 'partially_refunded'], true)) {
                $states[] = 'refund_confirmed';
            } elseif ($ps === 'unknown') {
                $hasUnknown = true;
            }
        }

        foreach ($order->refunds as $refund) {
            $rs = strtolower((string) $refund->status);
            if (in_array($rs, self::REFUND_PENDING, true)) {
                $states[] = 'refund_requested';
            } elseif (in_array($rs, self::REFUND_CONFIRMED, true)) {
                $states[] = 'refund_confirmed';
            } else {
                $hasUnknown = true;
            }
        }

        $states = array_values(array_unique($states));
        if ($hasUnknown && $states === []) {
            $states[] = 'unknown';
        }

        $labels = [
            'order_cancelled' => 'Pedido cancelado no site',
            'payment_cancelled' => 'Pagamento cancelado',
            'refund_requested' => 'Estorno solicitado',
            'refund_confirmed' => 'Estorno confirmado',
            'unknown' => 'Estado desconhecido',
        ];

        return [
            'states' => $states,
            'labels' => array_map(fn (string $s): string => $labels[$s], $states),
        ];
    }

    /**
     * Estado real de consentimento de marketing (somente leitura).
     *
     * @return array<string, mixed>
     */
    public function marketingPreference(Order $order): array
    {
        $sub = NewsletterSubscription::query()->where('email', strtolower((string) $order->customer_email))->first();
        $profile = $order->user_id ? CustomerProfile::query()->where('user_id', $order->user_id)->first() : null;

        return [
            'checkout_opt_in' => (bool) $order->marketing_opt_in,
            'checkout_opt_in_at' => $order->marketing_opt_in_at?->toIso8601String(),
            'newsletter' => $sub === null ? 'not_found' : ($sub->unsubscribed_at !== null ? 'unsubscribed' : 'subscribed'),
            'newsletter_consented_at' => $sub?->consented_at?->toIso8601String(),
            'newsletter_unsubscribed_at' => $sub?->unsubscribed_at?->toIso8601String(),
            'profile_newsletter_opt_in' => $profile ? (bool) $profile->newsletter_opt_in : null,
            'profile_whatsapp_opt_in' => $profile ? (bool) $profile->whatsapp_opt_in : null,
        ];
    }

    private static function value(mixed $v): string
    {
        return $v instanceof BackedEnum ? (string) $v->value : strtolower((string) $v);
    }
}
