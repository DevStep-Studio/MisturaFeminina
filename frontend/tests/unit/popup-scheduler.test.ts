import { beforeEach, describe, expect, it, vi } from "vitest";

function fakeStorage() {
  const m = new Map<string, string>();
  return { getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v), removeItem: (k: string) => void m.delete(k), clear: () => m.clear() };
}

describe("popupScheduler", () => {
  beforeEach(() => { vi.stubGlobal("localStorage", fakeStorage()); vi.resetModules(); });

  it("popup de ofertas: livre na 1ª visita e bloqueado 24h após fechar", async () => {
    const s = await import("../../src/features/storefront/popupScheduler");
    expect(s.promoReopenDelay(1_000)).toBe(0);
    s.markPromoDismissed(1_000);
    expect(s.promoReopenDelay(1_000 + 60_000)).toBe(s.PROMO_REOPEN_MS - 60_000);
    expect(s.promoReopenDelay(1_000 + s.PROMO_REOPEN_MS)).toBe(0);
  });

  it("modal da newsletter: some após cadastro e volta 7 dias após dispensa", async () => {
    const s = await import("../../src/features/storefront/popupScheduler");
    expect(s.shouldShowNewsletterModal(0 + 1)).toBe(true);
    s.markNewsletterDismissed(1);
    expect(s.shouldShowNewsletterModal(1 + 86_400_000)).toBe(false);
    expect(s.shouldShowNewsletterModal(1 + s.NEWSLETTER_SNOOZE_MS)).toBe(true);
    s.markNewsletterSubscribed();
    expect(s.shouldShowNewsletterModal(1 + s.NEWSLETTER_SNOOZE_MS)).toBe(false);
  });
});
