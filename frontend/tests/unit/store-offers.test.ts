import { describe, expect, it } from "vitest";
import {
  cardInstallmentsMax,
  couponConditionsText,
  couponHeadline,
  installmentsFor,
} from "../../src/lib/storeOffers";

describe("storeOffers", () => {
  it("never promises installments when the checkout is cash-only", () => {
    expect(cardInstallmentsMax({})).toBe(1);
    expect(installmentsFor(30000, { card_installments_max: 1 })).toEqual([1, 30000]);
  });

  it("respects the checkout limit and the minimum installment", () => {
    const s = { card_installments_max: 6, installment_min_value_cents: 2000 };
    expect(installmentsFor(1300, s)).toEqual([1, 1300]);
    expect(installmentsFor(6000, s)).toEqual([3, 2000]);
    expect(installmentsFor(30000, s)).toEqual([6, 5000]);
  });

  it("builds coupon copy from the real coupon", () => {
    const coupon = {
      code: "BEMVINDA10",
      name: "10% OFF",
      type: "percent" as const,
      value: 10,
      conditions: ["Compras a partir de R$ 50,00", "Até 3 usos por cliente"],
    };
    expect(couponHeadline(coupon)).toBe("Use o cupom BEMVINDA10 e ganhe 10% OFF");
    expect(couponConditionsText(coupon)).toBe(
      "Compras a partir de R$ 50,00 · Até 3 usos por cliente",
    );
    expect(couponConditionsText(null)).toBe("");
  });
});

describe("couponErrorMessage", () => {
  it("shows the real reason the coupon was refused", async () => {
    const { couponErrorMessage } = await import("../../src/lib/storeOffers");
    expect(
      couponErrorMessage({
        validation: { code: ["Valor mínimo para este cupom: R$ 50,00."] },
      }),
    ).toBe("Valor mínimo para este cupom: R$ 50,00.");
    expect(couponErrorMessage(new Error("x"))).toBe("Cupom inválido ou expirado.");
  });
});
