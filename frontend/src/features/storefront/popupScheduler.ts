import { createSignal } from "solid-js";

/** Após fechar o popup de ofertas, ele só volta depois deste intervalo (24h). */
export const PROMO_REOPEN_MS = 24 * 60 * 60 * 1000;
/** Quem fecha o modal da newsletter sem se cadastrar só o vê de novo depois disto. */
export const NEWSLETTER_SNOOZE_MS = 7 * 24 * 60 * 60 * 1000;

const PROMO_DISMISSED_AT = "mf:promo-popup-dismissed-at:v3";
const NEWSLETTER_DISMISSED_AT = "mf:newsletter-modal-dismissed-at:v1";
const NEWSLETTER_SUBSCRIBED = "mf:newsletter-subscribed:v1";

/** Só um modal promocional por vez: o popup de ofertas espera o da newsletter fechar. */
export const [newsletterModalOpen, setNewsletterModalOpen] = createSignal(false);

function read(key: string): string | null {
  try {
    return typeof localStorage === "undefined" ? null : localStorage.getItem(key);
  } catch {
    return null;
  }
}

function write(key: string, value: string) {
  try {
    if (typeof localStorage !== "undefined") localStorage.setItem(key, value);
  } catch {
    // armazenamento indisponível (modo privado): segue sem persistir
  }
}

function elapsedSince(key: string, now: number): number | null {
  const raw = Number(read(key));
  return Number.isFinite(raw) && raw > 0 ? now - raw : null;
}

/** Milissegundos até o popup de ofertas poder abrir de novo (0 = já pode). */
export function promoReopenDelay(now = Date.now()): number {
  const elapsed = elapsedSince(PROMO_DISMISSED_AT, now);
  if (elapsed === null || elapsed < 0) return 0;
  return Math.max(0, PROMO_REOPEN_MS - elapsed);
}

export function markPromoDismissed(now = Date.now()) {
  write(PROMO_DISMISSED_AT, String(now));
}

export function isNewsletterSubscribed(): boolean {
  return read(NEWSLETTER_SUBSCRIBED) === "1";
}

export function markNewsletterSubscribed() {
  write(NEWSLETTER_SUBSCRIBED, "1");
}

export function shouldShowNewsletterModal(now = Date.now()): boolean {
  if (isNewsletterSubscribed()) return false;
  const elapsed = elapsedSince(NEWSLETTER_DISMISSED_AT, now);
  return elapsed === null || elapsed < 0 || elapsed >= NEWSLETTER_SNOOZE_MS;
}

export function markNewsletterDismissed(now = Date.now()) {
  write(NEWSLETTER_DISMISSED_AT, String(now));
}
