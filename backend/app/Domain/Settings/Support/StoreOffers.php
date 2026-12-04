<?php

declare(strict_types=1);

namespace App\Domain\Settings\Support;

use App\Domain\Settings\Services\StoreSettingsService;
use App\Domain\Shipping\Services\RegionalFreeShippingService;
use App\Models\Coupon;

/**
 * Fonte única das ofertas exibidas ao cliente (cupom principal e parcelamento).
 *
 * Regras:
 * - Só um cupom é divulgado na loja: o configurado em `popup_coupon_code`
 *   (se estiver ativo e dentro da validade); senão, o primeiro cupom ativo.
 *   Ele sempre sai acompanhado das condições reais (mínimo, validade, limites).
 * - Parcelamento só é anunciado até o número de parcelas que o checkout
 *   realmente cobra. Com Mercado Pago o cartão é processado à vista
 *   (PaymentGateway envia installments = 1), então nada de "6x sem juros".
 */
final class StoreOffers
{
    private const INSTALLMENT_CLAIM = '/(\d{1,2})\s*x\s*(?:s\/\s*|sem\s+)juros/iu';

    private const FREE_SHIPPING_CLAIM = '/frete\s+gr[aá]tis[^\n]*R\$\s*[\d.,]+/iu';

    /** Menor valor mínimo entre as regras regionais ativas de frete grátis (centavos). */
    public static function freeShippingFromCents(): ?int
    {
        $mins = collect(app(RegionalFreeShippingService::class)->getRules())
            ->filter(fn ($rule): bool => is_array($rule) && ($rule['is_active'] ?? true) && isset($rule['min_subtotal_cents']))
            ->map(fn (array $rule): int => (int) $rule['min_subtotal_cents'])
            ->filter(fn (int $cents): bool => $cents > 0);

        return $mins->isEmpty() ? null : (int) $mins->min();
    }

    /** @param array<string, mixed> $config */
    public static function cardInstallmentsMax(array $config): int
    {
        $provider = (string) ($config['payment_provider'] ?? 'mercadopago');
        if ($provider === 'mercadopago') {
            return 1;
        }

        return max(1, min(12, (int) ($config['max_installments'] ?? 1)));
    }

    /**
     * Parcelas exibidas para um preço, respeitando o máximo do checkout e a parcela mínima.
     *
     * @param  array<string, mixed>|null  $config
     * @return array{0: int, 1: int} [quantidade, valor da parcela em centavos]
     */
    public static function installmentsFor(int $priceCents, ?array $config = null): array
    {
        $config ??= app(StoreSettingsService::class)->getPublicConfig();
        $max = self::cardInstallmentsMax($config);
        $minInstallment = max(1, (int) ($config['installment_min_value_cents'] ?? 2000));
        $count = max(1, min($max, intdiv(max(0, $priceCents), $minInstallment)));

        return [$count, $count > 1 ? (int) ceil($priceCents / $count) : $priceCents];
    }

    /** @param array<string, mixed> $config */
    public static function mainCoupon(array $config): ?Coupon
    {
        $now = now();
        $query = fn () => Coupon::query()
            ->where('is_active', true)
            ->where('type', '!=', 'free_shipping')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('uses_count', '<', 'max_uses'));

        $preferred = strtoupper(trim((string) ($config['popup_coupon_code'] ?? '')));
        if ($preferred !== '') {
            $coupon = $query()->where('code', $preferred)->first();
            if ($coupon) {
                return $coupon;
            }
        }

        return $query()->orderBy('id')->first();
    }

    /** @return array<string, mixed>|null */
    public static function couponSummary(?Coupon $coupon): ?array
    {
        if (! $coupon) {
            return null;
        }

        return [
            'code' => $coupon->code,
            'name' => $coupon->name,
            'type' => $coupon->type,
            'value' => (int) $coupon->value,
            'headline' => self::couponHeadline($coupon),
            'min_subtotal_cents' => (int) $coupon->min_subtotal_cents,
            'max_discount_cents' => $coupon->max_discount_cents,
            'max_uses_per_user' => (int) $coupon->max_uses_per_user,
            'first_purchase_only' => (bool) $coupon->first_purchase_only,
            'ends_at' => $coupon->ends_at?->toIso8601String(),
            'conditions' => self::couponConditions($coupon),
        ];
    }

    public static function couponHeadline(Coupon $coupon): string
    {
        $benefit = match ($coupon->type) {
            'percent' => ((int) $coupon->value).'% OFF',
            'fixed' => self::money((int) $coupon->value).' OFF',
            default => 'frete grátis',
        };

        return $coupon->first_purchase_only
            ? "Na sua primeira compra, use o cupom {$coupon->code} e ganhe {$benefit}"
            : "Use o cupom {$coupon->code} e ganhe {$benefit}";
    }

    /** @return list<string> */
    public static function couponConditions(Coupon $coupon): array
    {
        $out = [];
        if ($coupon->min_subtotal_cents > 0) {
            $out[] = 'Compras a partir de '.self::money((int) $coupon->min_subtotal_cents);
        }
        if ($coupon->max_discount_cents) {
            $out[] = 'Desconto máximo de '.self::money((int) $coupon->max_discount_cents);
        }
        if ($coupon->first_purchase_only) {
            $out[] = 'Somente na primeira compra';
        } elseif ($coupon->max_uses_per_user === 1) {
            $out[] = '1 uso por cliente';
        } elseif ($coupon->max_uses_per_user > 1) {
            $out[] = "Até {$coupon->max_uses_per_user} usos por cliente";
        }
        if ($coupon->ends_at) {
            $out[] = 'Válido até '.$coupon->ends_at->timezone('America/Sao_Paulo')->format('d/m/Y');
        }
        if (($coupon->scope_type ?? 'all') !== 'all') {
            $out[] = 'Válido para produtos selecionados';
        }
        if (is_array($coupon->allowed_states) && count($coupon->allowed_states) > 0) {
            $out[] = 'Entregas em '.implode(', ', $coupon->allowed_states);
        }
        $out[] = 'Não vale para itens com preço de atacado';

        return $out;
    }

    /**
     * Ajusta os textos configuráveis (faixa superior, benefícios, popup) para
     * não prometer parcelamento ou cupom diferentes do que o checkout aplica.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|null  $coupon  resultado de couponSummary()
     * @return array<string, mixed>
     */
    public static function sanitize(array $config, ?array $coupon, ?int $freeShippingFromCents = null): array
    {
        $max = self::cardInstallmentsMax($config);
        $config['card_installments_max'] = $max;
        $config['max_installments'] = $max;
        // Frete grátis varia por região: anuncia o menor mínimo real e o asterisco leva às regras.
        $config['free_shipping_from_cents'] = $freeShippingFromCents;

        $ticker = [];
        foreach ((array) ($config['benefits_ticker'] ?? []) as $item) {
            $text = self::fixInstallmentClaim((string) $item, $max);
            $text = self::fixFreeShippingClaim($text, $freeShippingFromCents);
            if ($text !== '' && ! in_array($text, $ticker, true)) {
                $ticker[] = $text;
            }
        }
        $config['benefits_ticker'] = $ticker;

        $row = [];
        foreach ((array) ($config['benefits_row'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $joined = ($item['title'] ?? '').' '.($item['subtitle'] ?? '');
            if (preg_match('/cupom/iu', $joined)) {
                if (! $coupon) {
                    continue;
                }
                $item['title'] = $coupon['type'] === 'percent' ? "Desconto de {$coupon['value']}%" : 'Cupom de desconto';
                $item['subtitle'] = "cupom: {$coupon['code']}";
            } elseif (preg_match(self::INSTALLMENT_CLAIM, $joined) || ($item['icon'] ?? '') === 'credit-card') {
                if ($max <= 1) {
                    $item['title'] = 'Pagamento';
                    $item['subtitle'] = 'Pix, boleto ou cartão à vista';
                } else {
                    $item['title'] = 'Parcelamento';
                    $item['subtitle'] = "Em até {$max}x sem juros";
                }
            }
            $row[] = $item;
        }
        $config['benefits_row'] = $row;

        $config['popup_coupon_code'] = $coupon['code'] ?? '';
        if (! $coupon) {
            $config['popup_enabled'] = false;
        }

        return $config;
    }

    private static function fixFreeShippingClaim(string $text, ?int $fromCents): string
    {
        if ($fromCents === null || ! preg_match(self::FREE_SHIPPING_CLAIM, $text)) {
            return $text;
        }

        return 'Frete grátis a partir de '.self::money($fromCents).'*';
    }

    private static function fixInstallmentClaim(string $text, int $max): string
    {
        if (! preg_match(self::INSTALLMENT_CLAIM, $text, $m)) {
            return $text;
        }
        if ($max <= 1) {
            return 'Pix, boleto ou cartão à vista';
        }

        return (int) $m[1] > $max ? (string) preg_replace('/\d{1,2}(?=\s*x)/u', (string) $max, $text, 1) : $text;
    }

    private static function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
