import { createFileRoute, Link } from "@tanstack/solid-router";
import Check from "lucide-solid/icons/check";
import CheckCircle2 from "lucide-solid/icons/circle-check";
import Clock from "lucide-solid/icons/clock";
import Copy from "lucide-solid/icons/copy";
import RefreshCw from "lucide-solid/icons/refresh-cw";
import XCircle from "lucide-solid/icons/circle-x";
import {
  For,
  Show,
  createResource,
  createSignal,
  createEffect,
  onCleanup,
  onMount,
} from "solid-js";
import { StoreShell } from "../../../features/storefront/components/StoreShell";
import { PaymentForm } from "../../../features/storefront/PaymentForm";
import {
  invoiceUrl,
  paymentConfig,
} from "../../../features/storefront/payment-config";
import { ApiError, api } from "../../../lib/api";
import {
  formatCents,
  orderStatusLabel,
  paymentStatusLabel,
} from "../../../lib/format";
import { seoHead } from "../../../lib/seo";
import { trackPurchase } from "../../../monitoring/analytics";

export const Route = createFileRoute("/pedido/$token/confirmacao")({
  head: ({ params }) =>
    seoHead({
      title: "Confirmação do Pedido — Mistura Feminina Cosméticos",
      description: "Acompanhe o pagamento e status do seu pedido.",
      path: `/pedido/${params.token}/confirmacao`,
      noindex: true,
    }),
  component: OrderConfirmationPage,
});

interface PublicOrderPayload {
  order: {
    payment_provider: string;
    payment_environment: string;
    payment_method: "pix" | "credit_card" | "boleto";
    order_number: string;
    public_token: string;
    is_test?: boolean;
    status: string;
    customer_first_name: string;
    subtotal_cents: number;
    discount_cents: number;
    shipping_cents: number;
    total_cents: number;
    shipping_city: string | null;
    shipping_state: string | null;
    shipping_service: { service_name?: string; carrier?: string } | null;
    paid_at: string | null;
    created_at: string | null;
    items: {
      id: number;
      product_name: string;
      variant_name: string;
      sku: string;
      quantity: number;
      unit_price_cents: number;
      total_cents: number;
    }[];
  };
  payment: {
    id: number;
    provider: string;
    environment: string;
    method: string;
    installments: number;
    gross_amount_cents: number;
    status: string;
    pix_qr_code_base64: string | null;
    pix_copy_paste: string | null;
    pix_expires_at: string | null;
    card_last_four: string | null;
    card_brand: string | null;
    checkout_url?: string | null;
    boleto_url?: string | null;
    barcode?: string | null;
    failure_reason: string | null;
    paid_at: string | null;
  } | null;
}

function pixQrSrc(raw: string): string {
  return `data:image/png;base64,${raw}`;
}

function OrderConfirmationPage() {
  const params = Route.useParams();
  const [payments] = createResource(paymentConfig);
  const [copied, setCopied] = createSignal(false);
  const [actionBusy, setActionBusy] = createSignal(false);
  const [actionMsg, setActionMsg] = createSignal<string | null>(null);

  const [data, { refetch }] = createResource(
    () => params().token,
    async (token) => {
      const res = await api<{ data: PublicOrderPayload }>(
        `/orders/track/${token}`,
        {
          authenticated: false,
        },
      );
      return res.data;
    },
  );

  createEffect(() => {
    const o = data()?.order;
    if (!o || data()?.payment?.status !== "approved") return;
    // Pedido de teste interno não gera evento de compra em analytics/ads.
    if (o.is_test) return;
    trackPurchase({
      transaction_id: o.order_number,
      value: o.total_cents / 100,
      currency: "BRL",
      shipping: o.shipping_cents / 100,
      items: o.items.map((i) => ({
        item_id: i.sku,
        item_name: i.product_name,
        price: i.unit_price_cents / 100,
        quantity: i.quantity,
      })),
    });
  });

  onMount(() => {
    const id = window.setInterval(() => {
      const current = data();
      if (
        !document.hidden &&
        current &&
        current.payment &&
        ["pending", "processing", "unknown"].includes(current.payment.status)
      ) {
        void refetch();
      }
    }, 10000);
    onCleanup(() => window.clearInterval(id));
  });

  async function copyPix(code: string) {
    try {
      await navigator.clipboard.writeText(code);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  }

  async function reloadOrder() {
    const updated = await refetch();
    return updated?.payment ?? null;
  }
  async function refreshRemote() {
    setActionBusy(true);
    setActionMsg(null);
    try {
      await api(`/orders/${params().token}/refresh-payment`, {
        method: "POST",
        authenticated: false,
        timeoutMs: 60000,
      });
      await refetch();
    } catch (err) {
      setActionMsg(
        err instanceof ApiError
          ? err.message
          : "Não foi possível atualizar o pagamento.",
      );
    } finally {
      setActionBusy(false);
    }
  }
  async function retryAsPix() {
    setActionBusy(true);
    setActionMsg(null);
    try {
      await api(`/orders/${params().token}/retry-payment`, {
        method: "POST",
        authenticated: false,
        headers: { "X-Idempotency-Key": crypto.randomUUID() },
        body: { payment_method: "pix" },
      });
      await refetch();
      setActionMsg("Novo pagamento Pix gerado para o seu pedido.");
    } catch (err) {
      setActionMsg(
        err instanceof ApiError
          ? err.message
          : "Não foi possível gerar nova tentativa.",
      );
    } finally {
      setActionBusy(false);
    }
  }

  async function handleCancelPublicOrder() {
    const o = data()?.order;
    if (!o) return;
    if (
      !window.confirm(
        `Deseja realmente cancelar o pedido ${o.order_number}? Esta ação liberará a reserva dos itens.`,
      )
    ) {
      return;
    }
    setActionBusy(true);
    setActionMsg(null);
    try {
      await api(`/orders/${params().token}/cancel`, {
        method: "POST",
        authenticated: false,
        body: { reason: "Cancelado pelo cliente via página do pedido" },
      });
      setActionMsg("Pedido cancelado com sucesso.");
      await refetch();
    } catch (err) {
      setActionMsg(
        err instanceof ApiError
          ? err.message
          : "Não foi possível cancelar o pedido no momento.",
      );
    } finally {
      setActionBusy(false);
    }
  }

  return (
    <StoreShell promotions={false}>
      <div class="mx-auto max-w-4xl px-4 py-8">
        <Show when={data.loading && !data()}>
          <div class="h-72 animate-pulse rounded-2xl bg-zinc-100" />
        </Show>

        <Show when={data.error}>
          <div class="rounded-xl border border-red-200 bg-red-50 p-8 text-center">
            <h1 class="text-xl font-bold text-red-900">
              Pedido não encontrado
            </h1>
            <p class="mt-2 text-sm text-red-700">
              Verifique o link recebido ou consulte na página de rastreamento.
            </p>
            <Link
              to="/rastrear-pedido"
              class="mt-4 inline-block rounded-lg bg-[#93509e] px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-[#7c3f87]"
            >
              Rastrear Pedido
            </Link>
          </div>
        </Show>

        <Show when={data()}>
          {(payload) => {
            const order = () => payload().order;
            const payment = () => payload().payment;
            const isApproved = () => payment()?.status === "approved";
            const isFailed = () =>
              ["failed", "rejected", "cancelled", "expired"].includes(
                payment()?.status || "",
              );

            return (
              <div class="space-y-6">
                <section class="rounded-2xl border border-zinc-200 bg-white p-6">
                  <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="flex items-start gap-3">
                      <Show
                        when={isApproved()}
                        fallback={
                          isFailed() ? (
                            <XCircle class="h-8 w-8 shrink-0 text-red-600" />
                          ) : (
                            <Clock class="h-8 w-8 shrink-0 text-amber-600" />
                          )
                        }
                      >
                        <CheckCircle2 class="h-8 w-8 shrink-0 text-emerald-600" />
                      </Show>
                      <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-zinc-500">
                          Pedido {order().order_number}
                        </p>
                        <h1 class="text-2xl font-bold text-zinc-900">
                          {isApproved()
                            ? `Pagamento confirmado, ${order().customer_first_name}!`
                            : isFailed()
                              ? "Pagamento não aprovado"
                              : `Pedido registrado, ${order().customer_first_name}!`}
                        </h1>
                        <p class="mt-1 text-sm text-zinc-600">
                          Status do pedido:{" "}
                          <strong>{orderStatusLabel(order().status)}</strong>
                          <Show when={payment()}>
                            {" "}
                            · Pagamento:{" "}
                            <strong>
                              {paymentStatusLabel(payment()!.status)}
                            </strong>
                          </Show>
                        </p>
                      </div>
                    </div>

                    <button
                      type="button"
                      disabled={actionBusy()}
                      onClick={() => void refreshRemote()}
                      class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs font-semibold text-zinc-800 hover:bg-zinc-50"
                    >
                      <RefreshCw class="h-3.5 w-3.5" />
                      Atualizar status
                    </button>
                  </div>

                  {/* Pix QR & Copy/Paste */}
                  <Show
                    when={
                      payment()?.method === "pix" &&
                      !isApproved() &&
                      !isFailed() &&
                      payment()?.pix_copy_paste
                    }
                  >
                    <div class="mt-6 grid gap-6 rounded-xl border border-zinc-200 bg-zinc-50 p-5 md:grid-cols-[200px_1fr]">
                      <div class="flex items-center justify-center rounded-lg border border-zinc-200 bg-white p-3">
                        <Show
                          when={payment()?.pix_qr_code_base64}
                          fallback={
                            <span class="text-xs text-zinc-500">
                              QR Code Pix
                            </span>
                          }
                        >
                          <img
                            src={pixQrSrc(payment()!.pix_qr_code_base64!)}
                            alt="QR Code Pix para pagamento"
                            class="h-44 w-44 object-contain"
                          />
                        </Show>
                      </div>
                      <div class="space-y-3">
                        <h2 class="text-base font-bold text-zinc-900">
                          Pague com Pix usando QR Code ou Copia e Cola
                        </h2>
                        <p class="text-sm text-zinc-600">
                          Valor exato:{" "}
                          <strong>{formatCents(order().total_cents)}</strong>.
                          Esta página atualiza automaticamente após a
                          confirmação.
                        </p>
                        <div class="flex flex-col gap-2 sm:flex-row">
                          <input
                            type="text"
                            readOnly
                            value={payment()!.pix_copy_paste!}
                            aria-label="Código Pix copia e cola"
                            class="h-10 min-w-0 flex-1 rounded-md border border-zinc-300 bg-white px-3 font-mono text-xs text-zinc-800"
                          />
                          <button
                            type="button"
                            onClick={() =>
                              void copyPix(payment()!.pix_copy_paste!)
                            }
                            class="inline-flex h-10 shrink-0 items-center justify-center gap-1.5 rounded-md bg-[var(--mf-primary)] px-4 text-xs font-semibold text-white hover:bg-[var(--mf-primary-hover)]"
                          >
                            <Show
                              when={copied()}
                              fallback={<Copy class="h-3.5 w-3.5" />}
                            >
                              <Check class="h-3.5 w-3.5" />
                            </Show>
                            {copied() ? "Código copiado!" : "Copiar código Pix"}
                          </button>
                        </div>
                      </div>
                    </div>
                  </Show>

                  {/* Retry failed payment */}
                  <Show
                    when={
                      isFailed() && order().payment_provider === "mercadopago"
                    }
                  >
                    <p
                      role="alert"
                      class="mt-5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900"
                    >
                      {payment()?.failure_reason ||
                        "Pagamento não autorizado. Confira os dados ou use outro meio de pagamento."}
                    </p>
                  </Show>
                  <Show
                    when={isFailed() && order().payment_provider === "asaas"}
                  >
                    <div class="mt-5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
                      <p class="font-semibold">
                        Motivo:{" "}
                        {payment()?.failure_reason ||
                          "Pagamento recusado ou expirado."}
                      </p>
                      <button
                        type="button"
                        disabled={actionBusy()}
                        onClick={() => void retryAsPix()}
                        class="mt-3 rounded-lg bg-[var(--mf-primary)] px-4 py-2 text-xs font-semibold text-white hover:bg-[var(--mf-primary-hover)]"
                      >
                        Tentar novamente com Pix
                      </button>
                    </div>
                  </Show>

                  <Show
                    when={
                      payment()?.status === "unknown" ||
                      payment()?.status === "processing" ||
                      (payment()?.status === "pending" &&
                        order().payment_method === "credit_card")
                    }
                  >
                    <p
                      role="status"
                      class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                    >
                      Estamos confirmando o pagamento com o provedor. Atualize o
                      status antes de tentar novamente.
                    </p>
                  </Show>
                  <Show
                    when={
                      order().payment_provider === "mercadopago" &&
                      payments()?.enabled &&
                      payments()?.public_key &&
                      (!payment() ||
                        ["failed", "rejected"].includes(payment()!.status))
                    }
                  >
                    <div class="mt-5 rounded-xl border border-zinc-200 p-4">
                      <h2 class="mb-3 text-base font-bold">
                        Concluir pagamento com segurança
                      </h2>
                      <PaymentForm
                        publicKey={payments()!.public_key!}
                        order={order()}
                        method={order().payment_method}
                        failureReason={payment()?.failure_reason}
                        onUpdated={reloadOrder}
                      />
                    </div>
                  </Show>
                  <Show
                    when={
                      !isApproved() ? invoiceUrl(payment()?.checkout_url) : null
                    }
                  >
                    {(url) => (
                      <a
                        class="mt-5 inline-flex rounded-lg bg-[var(--mf-primary)] px-5 py-3 text-sm font-bold text-white"
                        href={url()}
                      >
                        Continuar pagamento no Asaas
                      </a>
                    )}
                  </Show>
                  <Show when={payment()?.boleto_url && !isApproved()}>
                    <div class="mt-5 rounded-xl border border-zinc-200 p-4">
                      <p class="mb-3 text-sm">
                        O boleto pode levar até três dias úteis para compensar.
                      </p>
                      <a
                        href={payment()!.boleto_url!}
                        target="_blank"
                        rel="noopener noreferrer"
                        class="font-semibold text-[var(--mf-primary)] underline"
                      >
                        Abrir boleto bancário
                      </a>
                      <Show when={payment()?.barcode}>
                        <p class="mt-3 break-all font-mono text-xs">
                          {payment()!.barcode}
                        </p>
                      </Show>
                    </div>
                  </Show>
                  <Show when={actionMsg()}>
                    <p
                      role="status"
                      class="mt-3 text-xs font-semibold text-zinc-800"
                    >
                      {actionMsg()}
                    </p>
                  </Show>
                </section>

                {/* Order Items */}
                <section class="rounded-2xl border border-zinc-200 bg-white p-6">
                  <h2 class="text-base font-bold text-zinc-900">
                    Itens do pedido
                  </h2>
                  <ul class="mt-4 divide-y divide-zinc-200">
                    <For each={order().items}>
                      {(item) => (
                        <li class="flex items-center justify-between py-3 text-sm">
                          <div>
                            <p class="font-semibold text-zinc-900">
                              {item.quantity}x {item.product_name}
                            </p>
                            <p class="text-xs text-zinc-500">
                              {item.variant_name} · SKU {item.sku}
                            </p>
                          </div>
                          <span class="font-bold text-zinc-900">
                            {formatCents(item.total_cents)}
                          </span>
                        </li>
                      )}
                    </For>
                  </ul>

                  <dl class="mt-4 space-y-1.5 border-t border-zinc-200 pt-4 text-sm">
                    <div class="flex justify-between text-zinc-600">
                      <dt>Subtotal</dt>
                      <dd>{formatCents(order().subtotal_cents)}</dd>
                    </div>
                    <Show when={order().discount_cents > 0}>
                      <div class="flex justify-between text-emerald-700">
                        <dt>Desconto</dt>
                        <dd>-{formatCents(order().discount_cents)}</dd>
                      </div>
                    </Show>
                    <div class="flex justify-between text-zinc-600">
                      <dt>Frete</dt>
                      <dd>
                        {order().shipping_cents === 0
                          ? "Grátis"
                          : formatCents(order().shipping_cents)}
                      </dd>
                    </div>
                    <div class="flex justify-between pt-2 text-base font-extrabold text-zinc-900">
                      <dt>Total</dt>
                      <dd>{formatCents(order().total_cents)}</dd>
                    </div>
                  </dl>

                  <div class="mt-6 flex flex-wrap gap-3">
                    <Link
                      to="/rastrear-pedido"
                      class="rounded-lg border border-[#93509e] bg-white px-4 py-2.5 text-xs font-semibold text-[#93509e] transition-colors hover:bg-[#93509e] hover:text-white"
                    >
                      Acompanhar rastreamento completo
                    </Link>
                    <Link
                      to="/"
                      class="rounded-lg bg-[#93509e] px-4 py-2.5 text-xs font-semibold text-white transition-colors hover:bg-[#7c3f87]"
                    >
                      Voltar à loja
                    </Link>
                    <Show
                      when={["pending_payment", "payment_failed"].includes(
                        order().status,
                      )}
                    >
                      <button
                        type="button"
                        disabled={actionBusy()}
                        onClick={() => void handleCancelPublicOrder()}
                        class="rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-xs font-semibold text-red-700 transition-colors hover:bg-red-100 disabled:opacity-50"
                      >
                        {actionBusy()
                          ? "Cancelando..."
                          : "Cancelar este pedido"}
                      </button>
                    </Show>
                  </div>
                </section>
              </div>
            );
          }}
        </Show>
      </div>
    </StoreShell>
  );
}
