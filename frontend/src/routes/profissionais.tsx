import { createFileRoute, Link } from "@tanstack/solid-router";
import { For, Show } from "solid-js";
import { StoreShell } from "../features/storefront/components/StoreShell";
import { storefrontStore } from "../features/storefront/store";
import { isWhatsAppConfigured, whatsappUrl } from "../lib/format";
import { buildBreadcrumbSchema, seoHead } from "../lib/seo";
import { trackContactClick } from "../monitoring/analytics";

export const Route = createFileRoute("/profissionais")({
  head: () =>
    seoHead({
      title: "Para Salões, Manicures e Revendedoras | Mistura Feminina Cosméticos",
      description:
        "Compre como profissional na Mistura Feminina: lista de reposição, recompra em um clique, atacado por quantidade e atendimento comercial para salões, manicures, nail e lash designers e revendedoras.",
      path: "/profissionais",
      jsonLd: buildBreadcrumbSchema([
        { name: "Início", path: "/" },
        { name: "Para profissionais", path: "/profissionais" },
      ]),
    }),
  component: ProfessionalsPage,
});

const AUDIENCES = [
  {
    title: "Salões de beleza",
    text: "Reposição de descartáveis, lixas, acetona e materiais de uso diário, com lista salva e compra recorrente sem precisar procurar tudo de novo.",
    links: [
      { label: "Descartáveis", to: "/categoria/descartaveis" },
      { label: "Cuidados com as unhas", to: "/categoria/cuidados-unhas" },
    ],
  },
  {
    title: "Manicures e nail designers",
    text: "Gel, prep, primer, top coat, moldes F1 e ferramentas das marcas que você já usa, com várias cores da mesma linha no mesmo pedido.",
    links: [
      { label: "Alongamento de unhas", to: "/categoria/alongamento-unhas" },
      { label: "Acessórios", to: "/categoria/acessorios" },
    ],
  },
  {
    title: "Lash e brow designers",
    text: "Cílios, colas, pinças e henna para sobrancelhas em várias cores, para manter o estoque do estúdio sempre completo.",
    links: [{ label: "Cílios e sobrancelhas", to: "/categoria/cilios-e-sobrancelhas" }],
  },
  {
    title: "Revendedoras",
    text: "Cadastro de revendedora com CPF ou CNPJ para acessar condições exclusivas de atacado quando estiverem disponíveis para o seu grupo.",
    links: [{ label: "Ver atacado", to: "/atacado" }],
  },
];

const TOOLS = [
  {
    title: "Minha lista de reposição",
    text: "Salve produtos e cores que você usa sempre, veja o que está em falta e coloque tudo o que está disponível no carrinho de uma vez.",
    to: "/minha-reposicao",
    cta: "Abrir minha lista",
  },
  {
    title: "Comprar novamente",
    text: "Em Minha Conta › Meus Pedidos, repita um pedido anterior: os itens disponíveis vão para o carrinho e avisamos o que está esgotado.",
    to: "/minha-conta",
    cta: "Ver meus pedidos",
  },
  {
    title: "Atacado por quantidade",
    text: "Veja a quantidade mínima e o preço de cada faixa direto no produto ou no catálogo de atacado.",
    to: "/atacado",
    cta: "Ir para o atacado",
  },
];

function ProfessionalsPage() {
  const settings = () => storefrontStore.settings();
  const commercialUrl = () =>
    whatsappUrl(
      settings().whatsapp_number,
      `Olá! Sou profissional e quero falar com o comercial da ${settings().store_name || "Mistura Feminina"} sobre pedidos para o meu salão/estúdio.`,
    );

  return (
    <StoreShell>
      <div class="mx-auto max-w-6xl px-4 py-8 sm:py-10">
        <nav aria-label="Navegação estrutural" class="text-xs text-zinc-500">
          <Link to="/" class="hover:text-[#93509e]">Início</Link> / <span>Para profissionais</span>
        </nav>

        <header class="mt-4 rounded-2xl border border-[#DFC4E6] bg-gradient-to-r from-[#FAF3FC] to-[#F5EAF8] p-6 sm:p-8">
          <h1 class="text-2xl font-extrabold text-[#2E0C49] sm:text-3xl">
            Para salões, manicures e revendedoras
          </h1>
          <p class="mt-2 max-w-3xl text-sm text-zinc-700 sm:text-base">
            Quem trabalha com beleza compra sempre os mesmos itens. Aqui você repõe rápido, compra
            várias cores da mesma linha e fala com o comercial quando o pedido é maior.
          </p>
          <div class="mt-5 flex flex-wrap gap-2">
            <Show when={isWhatsAppConfigured(settings().whatsapp_number)}>
              <a
                href={commercialUrl()}
                target="_blank"
                rel="noopener noreferrer"
                onClick={() => trackContactClick("whatsapp")}
                class="inline-flex h-11 items-center rounded-lg bg-[#25D366] px-5 text-sm font-bold text-white hover:brightness-95"
              >
                Falar com o comercial
              </a>
            </Show>
            <Link
              to="/atacado"
              class="inline-flex h-11 items-center rounded-lg border border-[#93509e] bg-white px-5 text-sm font-bold text-[#93509e] hover:bg-[#93509e] hover:text-white"
            >
              Cadastro de revendedora
            </Link>
          </div>
        </header>

        <section aria-labelledby="para-quem" class="mt-10">
          <h2 id="para-quem" class="text-xl font-extrabold text-[#2E0C49]">Para quem é</h2>
          <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <For each={AUDIENCES}>
              {(a) => (
                <article class="rounded-xl border border-[#E5D4F0] bg-white p-5">
                  <h3 class="text-base font-extrabold text-[#2E0C49]">{a.title}</h3>
                  <p class="mt-1.5 text-sm text-zinc-700">{a.text}</p>
                  <div class="mt-3 flex flex-wrap gap-2">
                    <For each={a.links}>
                      {(l) => (
                        <a
                          href={l.to}
                          class="rounded-full border border-[#E5D4F0] bg-[#FAF5FD] px-3 py-1.5 text-xs font-semibold text-[#66166E] hover:border-[#93509e]"
                        >
                          {l.label}
                        </a>
                      )}
                    </For>
                  </div>
                </article>
              )}
            </For>
          </div>
        </section>

        <section aria-labelledby="ferramentas" class="mt-10">
          <h2 id="ferramentas" class="text-xl font-extrabold text-[#2E0C49]">
            Ferramentas para comprar sem perder tempo
          </h2>
          <div class="mt-4 grid gap-3 sm:grid-cols-3">
            <For each={TOOLS}>
              {(t) => (
                <div class="flex flex-col rounded-xl border border-[#E5D4F0] bg-white p-5">
                  <h3 class="text-base font-extrabold text-[#2E0C49]">{t.title}</h3>
                  <p class="mt-1.5 flex-1 text-sm text-zinc-700">{t.text}</p>
                  <a
                    href={t.to}
                    class="mt-4 inline-flex h-11 items-center justify-center rounded-lg bg-[#93509e] px-4 text-sm font-bold text-white hover:bg-[#7c3f87]"
                  >
                    {t.cta}
                  </a>
                </div>
              )}
            </For>
          </div>
        </section>
      </div>
    </StoreShell>
  );
}
