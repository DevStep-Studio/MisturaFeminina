import { For, Show, createSignal } from "solid-js";
import { formatDate } from "../../../lib/format";
import {
  CANCELLATION_STATE_LABELS,
  WHATSAPP_INVALID_MESSAGE,
  addressFields,
  addressToText,
  orNotInformed,
  whatsappLink,
  type AddressSnapshot,
} from "./order-customer-helpers";

export interface MarketingPreference {
  checkout_opt_in: boolean;
  checkout_opt_in_at: string | null;
  newsletter: "subscribed" | "unsubscribed" | "not_found";
  newsletter_consented_at: string | null;
  newsletter_unsubscribed_at: string | null;
  profile_newsletter_opt_in: boolean | null;
  profile_whatsapp_opt_in: boolean | null;
}

interface Props {
  name: string | null | undefined;
  phone: string | null | undefined;
  email: string | null | undefined;
  createdAt: string | null | undefined;
  address: AddressSnapshot | null | undefined;
  isTest?: boolean;
  cancellationStates?: string[];
  marketing?: MarketingPreference | null;
}

async function copy(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    return false;
  }
}

const btn =
  "inline-flex items-center rounded-lg border border-zinc-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-zinc-700 hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-50";

export function OrderCustomerPanel(props: Props) {
  const [msg, setMsg] = createSignal<string | null>(null);
  const wa = () => whatsappLink(props.phone);
  const doCopy = async (label: string, value: string) => {
    const ok = value.trim() !== "" && (await copy(value));
    setMsg(
      ok
        ? `${label} copiado.`
        : `Não foi possível copiar ${label.toLowerCase()}.`,
    );
  };
  const newsletterLabel = () => {
    const m = props.marketing;
    if (!m) return "Sem registro";
    if (m.newsletter === "subscribed") return "Inscrito na newsletter";
    if (m.newsletter === "unsubscribed") return "Descadastrado da newsletter";
    return "Sem inscrição na newsletter";
  };

  return (
    <div class="space-y-3 text-xs">
      <Show when={props.isTest}>
        <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 font-bold text-amber-900">
          Pedido de teste — contém produto interno de teste. Não é cancelado
          automaticamente.
        </p>
      </Show>

      <Show when={(props.cancellationStates ?? []).length > 0}>
        <div
          class="flex flex-wrap gap-1.5"
          aria-label="Situação de cancelamento e estorno"
        >
          <For each={props.cancellationStates}>
            {(s) => (
              <span class="rounded bg-zinc-800 px-2 py-0.5 text-[11px] font-semibold text-white">
                {CANCELLATION_STATE_LABELS[s] ??
                  CANCELLATION_STATE_LABELS.unknown}
              </span>
            )}
          </For>
        </div>
      </Show>

      <div class="rounded-lg bg-zinc-50 p-3">
        <p class="font-bold text-zinc-800">Cliente</p>
        <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-zinc-700">
          <dt class="text-zinc-500">Nome</dt>
          <dd>{orNotInformed(props.name)}</dd>
          <dt class="text-zinc-500">Telefone</dt>
          <dd>{orNotInformed(props.phone)}</dd>
          <dt class="text-zinc-500">E-mail</dt>
          <dd class="break-all">{orNotInformed(props.email)}</dd>
          <dt class="text-zinc-500">Data</dt>
          <dd>
            {props.createdAt ? formatDate(props.createdAt) : "Não informado"}
          </dd>
        </dl>
        <div class="mt-2 flex flex-wrap gap-1.5">
          <button
            type="button"
            class={btn}
            disabled={!props.phone}
            onClick={() => void doCopy("Telefone", props.phone ?? "")}
          >
            Copiar telefone
          </button>
          <button
            type="button"
            class={btn}
            disabled={!props.email}
            onClick={() => void doCopy("E-mail", props.email ?? "")}
          >
            Copiar e-mail
          </button>
          <Show
            when={wa()}
            fallback={
              <span class="self-center text-[11px] font-medium text-red-700">
                {WHATSAPP_INVALID_MESSAGE}
              </span>
            }
          >
            {(href) => (
              <a
                href={href()}
                target="_blank"
                rel="noopener noreferrer"
                class={btn}
              >
                Abrir no WhatsApp
              </a>
            )}
          </Show>
        </div>
      </div>

      <div class="rounded-lg bg-zinc-50 p-3">
        <p class="font-bold text-zinc-800">Endereço de entrega</p>
        <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-zinc-700">
          <For each={addressFields(props.address)}>
            {(f) => (
              <>
                <dt class="text-zinc-500">{f.label}</dt>
                <dd>{f.value}</dd>
              </>
            )}
          </For>
        </dl>
        <button
          type="button"
          class={`${btn} mt-2`}
          disabled={addressToText(props.address) === ""}
          onClick={() => void doCopy("Endereço", addressToText(props.address))}
        >
          Copiar endereço
        </button>
      </div>

      <Show when={props.marketing}>
        {(m) => (
          <div class="rounded-lg bg-zinc-50 p-3 text-zinc-700">
            <p class="font-bold text-zinc-800">
              Preferência de comunicação (somente leitura)
            </p>
            <p class="mt-1">
              Checkout:{" "}
              {m().checkout_opt_in
                ? `aceitou novidades em ${formatDate(m().checkout_opt_in_at ?? "")}`
                : "não aceitou receber novidades"}
            </p>
            <p>{newsletterLabel()}</p>
            <Show when={m().profile_newsletter_opt_in !== null}>
              <p>
                Perfil da conta:{" "}
                {m().profile_newsletter_opt_in
                  ? "aceita e-mails"
                  : "não aceita e-mails"}
              </p>
            </Show>
          </div>
        )}
      </Show>

      <Show when={msg()}>
        <p role="status" class="text-[11px] text-zinc-600">
          {msg()}
        </p>
      </Show>
    </div>
  );
}
