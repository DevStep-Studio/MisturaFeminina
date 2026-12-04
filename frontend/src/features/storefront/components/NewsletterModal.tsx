import Mail from "lucide-solid/icons/mail";
import X from "lucide-solid/icons/x";
import { Show, createEffect, createSignal, onCleanup, onMount } from "solid-js";
import {
  markNewsletterDismissed,
  setNewsletterModalOpen,
  shouldShowNewsletterModal,
} from "../popupScheduler";
import { NewsletterForm } from "./NewsletterForm";

const ENTRY_DELAY_MS = 1500;
const CLOSE_AFTER_SUCCESS_MS = 2500;

/**
 * Modal de newsletter na entrada do site. Aparece uma vez para quem ainda não se
 * cadastrou; fechado sem cadastro, volta só depois de 7 dias. Enquanto está aberto,
 * o popup de ofertas espera (ver popupScheduler).
 */
export function NewsletterModal() {
  const [open, setOpen] = createSignal(false);
  const [done, setDone] = createSignal(false);
  let timer: ReturnType<typeof setTimeout> | undefined;

  onMount(() => {
    if (!shouldShowNewsletterModal()) return;
    // Reserva a vez já na entrada, para o popup de ofertas não abrir antes.
    setNewsletterModalOpen(true);
    timer = setTimeout(() => setOpen(true), ENTRY_DELAY_MS);

    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape" && open()) close();
    };
    window.addEventListener("keydown", onKey);
    onCleanup(() => window.removeEventListener("keydown", onKey));
  });
  onCleanup(() => clearTimeout(timer));

  createEffect(() => {
    if (!open() || typeof document === "undefined") return;
    const prev = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    onCleanup(() => {
      document.body.style.overflow = prev;
    });
  });

  function close() {
    clearTimeout(timer);
    if (!done()) markNewsletterDismissed();
    setOpen(false);
    setNewsletterModalOpen(false);
  }

  function handleSuccess() {
    setDone(true);
    timer = setTimeout(close, CLOSE_AFTER_SUCCESS_MS);
  }

  return (
    <Show when={open()}>
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="nl-modal-heading"
        onClick={(e) => {
          if (e.target === e.currentTarget) close();
        }}
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/60 p-3 backdrop-blur-xs sm:p-5"
      >
        <div class="relative my-auto w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl">
          <button
            type="button"
            onClick={close}
            aria-label="Fechar"
            class="absolute right-2.5 top-2.5 z-10 inline-flex size-8 cursor-pointer items-center justify-center rounded-full bg-white/90 text-zinc-800 shadow-md ring-1 ring-black/10 transition hover:bg-zinc-100 active:scale-95"
          >
            <X class="size-4 stroke-[2.4]" />
          </button>

          <div class="bg-[#4a0e78] px-6 pb-5 pt-6 text-white">
            <span class="inline-flex size-10 items-center justify-center rounded-full bg-white/15">
              <Mail class="size-5" aria-hidden="true" />
            </span>
            <h2
              id="nl-modal-heading"
              class="mt-3 whitespace-nowrap text-lg font-bold leading-snug tracking-tight sm:text-xl"
            >
              Receba novidades no seu e-mail
            </h2>
            <p class="mt-1 text-sm text-white/80">
              Lançamentos, reposições e ofertas exclusivas em primeira mão.
            </p>
          </div>

          <div class="px-6 py-5">
            <NewsletterForm
              idPrefix="nl-modal"
              source="modal"
              stacked
              onSuccess={handleSuccess}
            />
            <Show when={!done()}>
              <button
                type="button"
                onClick={close}
                class="mt-3 w-full cursor-pointer text-center text-xs font-medium text-zinc-500 underline-offset-2 hover:text-zinc-700 hover:underline"
              >
                Agora não
              </button>
            </Show>
          </div>
        </div>
      </div>
    </Show>
  );
}
