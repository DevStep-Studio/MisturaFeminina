import { For, Show, createResource } from "solid-js";
import { api } from "../../../lib/api";
import type { ProductCardData } from "../types";
import { ProductCard } from "./ProductCard";

/**
 * Sugestões para completar a reposição: produtos das mesmas categorias dos itens
 * da lista, em estoque e que ainda não estão nela. Só sugere — nada entra no
 * carrinho sem o clique da cliente.
 */
export function ReplenishmentSuggestions(props: { productSlugs: string[] }) {
  const key = () => [...new Set(props.productSlugs)].sort().slice(0, 6).join(",");

  const [suggestions] = createResource(key, async (k) => {
    if (!k) return [] as ProductCardData[];
    const slugs = k.split(",");
    const inList = new Set(props.productSlugs);
    const categories = new Set<string>();
    await Promise.all(
      slugs.map(async (slug) => {
        try {
          const res = await api<{ data: { categories?: { slug: string }[] } }>(
            `/catalog/products/${slug}`,
            { authenticated: false },
          );
          for (const c of res.data.categories ?? []) categories.add(c.slug);
        } catch {
          // produto removido: segue com os demais
        }
      }),
    );
    const seen = new Set<string>();
    const out: ProductCardData[] = [];
    for (const cat of [...categories].slice(0, 4)) {
      try {
        const res = await api<{ data: { products: ProductCardData[] } }>(
          `/catalog/categories/${cat}?per_page=12`,
          { authenticated: false },
        );
        for (const p of res.data.products ?? []) {
          if (inList.has(p.slug) || seen.has(p.slug) || !p.in_stock) continue;
          seen.add(p.slug);
          out.push(p);
        }
      } catch {
        // categoria indisponível
      }
      if (out.length >= 8) break;
    }
    return out.slice(0, 4);
  });

  return (
    <Show when={(suggestions() ?? []).length > 0}>
      <section aria-labelledby="sugestoes-reposicao" class="mt-10">
        <h2 id="sugestoes-reposicao" class="text-lg font-extrabold text-[#2E0C49]">
          Combina com a sua reposição
        </h2>
        <p class="mt-1 text-sm text-zinc-600">
          Produtos das mesmas linhas que você já usa. Adicione só o que fizer sentido.
        </p>
        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
          <For each={suggestions()}>{(p) => <ProductCard product={p} />}</For>
        </div>
      </section>
    </Show>
  );
}
