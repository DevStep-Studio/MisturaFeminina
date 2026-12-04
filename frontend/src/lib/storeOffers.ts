/**
 * Espelha `App\Domain\Settings\Support\StoreOffers` no backend:
 * parcelamento anunciado = o que o checkout cobra; cupom sempre com condições.
 */
import type { CouponSummary } from "../features/storefront/types";

type InstallmentSettings = {
  card_installments_max?: number;
  max_installments?: number;
  installment_min_value_cents?: number;
};

export function cardInstallmentsMax(settings: InstallmentSettings): number {
  const max = settings.card_installments_max ?? 1;
  return Math.max(1, Math.min(12, Math.floor(max)));
}

/** [quantidade, valor da parcela] respeitando o máximo do checkout e a parcela mínima. */
export function installmentsFor(
  priceCents: number,
  settings: InstallmentSettings,
): [number, number] {
  const max = cardInstallmentsMax(settings);
  const minInstallment = Math.max(1, settings.installment_min_value_cents ?? 2000);
  const count = Math.max(1, Math.min(max, Math.floor(Math.max(0, priceCents) / minInstallment)));
  return [count, count > 1 ? Math.ceil(priceCents / count) : priceCents];
}

export function couponBenefit(coupon: CouponSummary): string {
  if (coupon.type === "percent") return `${coupon.value}% OFF`;
  if (coupon.type === "fixed")
    return `${(coupon.value / 100).toLocaleString("pt-BR", { style: "currency", currency: "BRL" })} OFF`;
  return "frete grátis";
}

export function couponHeadline(coupon: CouponSummary): string {
  return (
    coupon.headline ||
    `Use o cupom ${coupon.code} e ganhe ${couponBenefit(coupon)}`
  );
}

/** "Compras a partir de R$ 50,00 · Até 3 usos por cliente · ..." */
export function couponConditionsText(coupon: CouponSummary | null | undefined): string {
  return (coupon?.conditions ?? []).filter(Boolean).join(" · ");
}

/**
 * Motivo real da recusa do cupom (ex.: "Valor mínimo para este cupom: R$ 50,00"),
 * em vez da mensagem genérica de validação 422.
 */
export function couponErrorMessage(err: unknown): string {
  if (err && typeof err === "object") {
    const e = err as {
      validation?: Record<string, string[]>;
      payload?: Record<string, unknown>;
    };
    const fromField = e.validation?.code?.[0];
    if (fromField) return fromField;
    const fromPayload = e.payload?.message;
    if (typeof fromPayload === "string" && fromPayload.trim()) return fromPayload;
  }
  return "Cupom inválido ou expirado.";
}
