import { Show } from "solid-js";
import { isWhatsAppConfigured, whatsappUrl } from "../../../lib/format";
import { trackContactClick } from "../../../monitoring/analytics";

/**
 * Explica quem compra no atacado, como as faixas funcionam e a diferença para o
 * varejo. Textos fiéis às regras do sistema: condições "abertas" valem para
 * qualquer cliente ao atingir a quantidade mínima; "exclusivas" só para
 * revendedoras com cadastro aprovado.
 */
export function WholesaleHowItWorks(props: {
  activeRules: number | null;
  whatsappNumber?: string | null;
  storeName: string;
  onOpenSignup: () => void;
}) {
  const commercialUrl = () =>
    whatsappUrl(
      props.whatsappNumber ?? "",
      `Olá! Quero um orçamento de atacado na ${props.storeName}. Tenho um pedido maior e gostaria de falar com o comercial.`,
    );

  return (
    <section aria-labelledby="como-funciona-atacado" class="mt-8 space-y-5">
      <h2 id="como-funciona-atacado" class="text-xl font-extrabold text-[#2E0C49]">
        Como funciona o atacado
      </h2>

      <Show when={props.activeRules === 0}>
        <p class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          No momento não há faixas de atacado ativas no site. Para pedidos em quantidade, fale com o
          nosso comercial que montamos uma condição para você.
        </p>
      </Show>

      <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-[#E5D4F0] bg-white p-4">
          <h3 class="text-sm font-extrabold text-[#2E0C49]">Quem pode comprar</h3>
          <p class="mt-1.5 text-sm text-zinc-700">
            Manicures, nail designers, lash designers, salões e revendedoras. Algumas condições valem
            para qualquer cliente ao atingir a quantidade mínima; outras são exclusivas para quem tem
            cadastro de revendedora aprovado (CPF ou CNPJ).
          </p>
        </div>
        <div class="rounded-xl border border-[#E5D4F0] bg-white p-4">
          <h3 class="text-sm font-extrabold text-[#2E0C49]">Quantidade mínima e preço</h3>
          <p class="mt-1.5 text-sm text-zinc-700">
            Cada produto mostra a quantidade mínima e o preço por unidade de cada faixa. O desconto é
            calculado na hora, no carrinho, conforme a quantidade da linha.
          </p>
        </div>
        <div class="rounded-xl border border-[#E5D4F0] bg-white p-4">
          <h3 class="text-sm font-extrabold text-[#2E0C49]">Várias cores da mesma linha</h3>
          <p class="mt-1.5 text-sm text-zinc-700">
            Quando o produto permite, cores e tamanhos da mesma linha somam para atingir a faixa. Use
            as quantidades por variação abaixo ou o bloco “Comprar várias opções” na página do produto.
          </p>
        </div>
      </div>

      <div class="overflow-x-auto rounded-xl border border-[#E5D4F0] bg-white">
        <table class="w-full min-w-[520px] text-left text-sm">
          <caption class="sr-only">Diferenças entre varejo e atacado</caption>
          <thead class="bg-[#FAF5FD] text-xs uppercase tracking-wide text-[#5B486B]">
            <tr>
              <th scope="col" class="px-4 py-2.5"></th>
              <th scope="col" class="px-4 py-2.5">Varejo</th>
              <th scope="col" class="px-4 py-2.5">Atacado</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-zinc-100 text-zinc-700">
            <tr>
              <th scope="row" class="px-4 py-2.5 font-semibold text-[#2E0C49]">Quantidade</th>
              <td class="px-4 py-2.5">A partir de 1 unidade</td>
              <td class="px-4 py-2.5">A partir da quantidade mínima do produto</td>
            </tr>
            <tr>
              <th scope="row" class="px-4 py-2.5 font-semibold text-[#2E0C49]">Preço</th>
              <td class="px-4 py-2.5">Preço da vitrine e cupons válidos</td>
              <td class="px-4 py-2.5">Preço por faixa; cupom de primeira compra não vale para itens no preço de atacado</td>
            </tr>
            <tr>
              <th scope="row" class="px-4 py-2.5 font-semibold text-[#2E0C49]">Cadastro</th>
              <td class="px-4 py-2.5">Não precisa</td>
              <td class="px-4 py-2.5">Só para condições exclusivas de revendedora</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="flex flex-col gap-3 rounded-xl border border-[#DFC4E6] bg-[#FAF3FC] p-4 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-sm text-[#2E0C49]">
          <strong>Pedido grande ou recorrente?</strong> Fale com o comercial para condição especial,
          prazo e frete.
        </p>
        <div class="flex flex-wrap gap-2">
          <Show when={isWhatsAppConfigured(props.whatsappNumber)}>
            <a
              href={commercialUrl()}
              target="_blank"
              rel="noopener noreferrer"
              onClick={() => trackContactClick("whatsapp")}
              class="inline-flex h-11 items-center justify-center rounded-lg bg-[#25D366] px-4 text-sm font-bold text-white hover:brightness-95"
            >
              Falar com o comercial
            </a>
          </Show>
          <button
            type="button"
            onClick={() => props.onOpenSignup()}
            class="inline-flex h-11 items-center justify-center rounded-lg border border-[#93509e] bg-white px-4 text-sm font-bold text-[#93509e] hover:bg-[#93509e] hover:text-white"
          >
            Cadastro de revendedora
          </button>
        </div>
      </div>
    </section>
  );
}
