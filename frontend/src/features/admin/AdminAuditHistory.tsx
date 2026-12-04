import { For, Show, createResource, createSignal } from "solid-js";
import { api } from "../../lib/api";

interface AuditRow {
  id: number;
  action: string;
  old_values?: Record<string, unknown> | null;
  new_values?: Record<string, unknown> | null;
  created_at: string;
  user?: { name?: string | null; email?: string | null } | null;
}

const ACTION_LABELS: Record<string, string> = {
  "order.status_updated": "Status alterado",
  "order.shipment_updated": "Envio atualizado",
  "order.refunded": "Reembolso",
  "catalog.product_created": "Produto criado",
  "catalog.product_updated": "Produto editado",
  "catalog.product_archived": "Produto arquivado",
  "catalog.product_restored": "Produto restaurado",
};

function fmtValue(v: unknown): string {
  if (v === null || v === undefined || v === "") return "—";
  if (typeof v === "object") return JSON.stringify(v).slice(0, 80);
  return String(v);
}

/**
 * Histórico de alterações importantes (tabela audit_logs) de um pedido ou produto.
 * Só leitura. Se o usuário não tiver permissão "audit.view", avisa sem quebrar a tela.
 */
export function AdminAuditHistory(props: { entityType: "order" | "product"; entityId: number }) {
  const [open, setOpen] = createSignal(false);
  const [rows] = createResource(
    () => (open() ? `${props.entityType}:${props.entityId}` : null),
    async () => {
      try {
        const res = await api<{ data: AuditRow[] }>(
          `/admin/audit-logs?entity_type=${props.entityType}&entity_id=${props.entityId}`,
        );
        return res.data ?? [];
      } catch {
        return null;
      }
    },
  );

  return (
    <div class="rounded-lg border border-zinc-200 bg-white">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        class="flex w-full items-center justify-between px-3 py-2 text-left text-xs font-bold text-zinc-700"
        aria-expanded={open()}
      >
        Histórico de alterações
        <span aria-hidden="true">{open() ? "▲" : "▼"}</span>
      </button>
      <Show when={open()}>
        <div class="border-t border-zinc-100 px-3 py-2 text-xs">
          <Show when={!rows.loading} fallback={<p class="text-zinc-500">Carregando…</p>}>
            <Show
              when={rows() !== null}
              fallback={<p class="text-zinc-500">Sem permissão para ver o histórico.</p>}
            >
              <Show
                when={(rows() ?? []).length > 0}
                fallback={<p class="text-zinc-500">Nenhuma alteração registrada.</p>}
              >
                <ul class="space-y-2">
                  <For each={rows() ?? []}>
                    {(r) => (
                      <li class="border-b border-zinc-50 pb-2 last:border-0">
                        <p class="font-semibold text-zinc-800">
                          {ACTION_LABELS[r.action] ?? r.action}
                          <span class="ml-1 font-normal text-zinc-500">
                            · {new Date(r.created_at).toLocaleString("pt-BR")} ·{" "}
                            {r.user?.name ?? r.user?.email ?? "sistema"}
                          </span>
                        </p>
                        <For
                          each={Object.keys({ ...(r.old_values ?? {}), ...(r.new_values ?? {}) }).slice(0, 6)}
                        >
                          {(k) => (
                            <p class="text-zinc-600">
                              {k}: {fmtValue(r.old_values?.[k])} → {fmtValue(r.new_values?.[k])}
                            </p>
                          )}
                        </For>
                      </li>
                    )}
                  </For>
                </ul>
              </Show>
            </Show>
          </Show>
        </div>
      </Show>
    </div>
  );
}
