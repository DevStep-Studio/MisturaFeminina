import { createFileRoute, Link } from "@tanstack/solid-router";
import { For, Show, createResource } from "solid-js";
import { SectionHeading } from "../features/storefront/components/SectionHeading";
import { StoreShell } from "../features/storefront/components/StoreShell";
import type { BrandItem } from "../features/storefront/types";
import { api } from "../lib/api";
import { assetUrl } from "../lib/format";
import { buildBreadcrumbSchema, seoHead } from "../lib/seo";

export const Route = createFileRoute("/marcas")({
  head: () =>
    seoHead({
      title: "Marcas Oficiais | Mistura Feminina",
      description:
        "Conheça todas as marcas de beleza e cosméticos disponíveis na Mistura Feminina Cosméticos.",
      path: "/marcas",
      jsonLd: buildBreadcrumbSchema([
        { name: "Início", path: "/" },
        { name: "Marcas", path: "/marcas" },
      ]),
    }),
  component: BrandsDirectoryPage,
});

function BrandsDirectoryPage() {
  const [brands] = createResource(async () => {
    const res = await api<{ data: BrandItem[] }>("/catalog/brands", {
      authenticated: false,
    });
    const list = res.data ?? [];
    return list.filter(
      (b) => b.products_count === undefined || b.products_count > 0,
    );
  });

  return (
    <StoreShell>
      <div class="mx-auto max-w-7xl px-4 py-8">
        <SectionHeading
          as="h1"
          align="left"
          title="Marcas Parceiras"
          subtitle="Selecione uma marca para visualizar os produtos disponíveis."
        />

        <Show
          when={!brands.loading}
          fallback={
            <div class="mt-6 h-48 animate-pulse rounded-xl bg-zinc-100" />
          }
        >
          <div class="mt-6 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            <For each={brands() ?? []}>
              {(brand) => (
                <Link
                  to="/marca/$slug"
                  params={{ slug: brand.slug }}
                  class="flex flex-col items-center justify-between rounded-xl border border-zinc-200 bg-white p-5 text-center transition hover:border-[var(--mf-primary)]"
                >
                  <img
                    src={assetUrl(brand.logo_path)}
                    alt={brand.name}
                    width="160"
                    height="64"
                    loading="lazy"
                    decoding="async"
                    class="h-16 w-auto max-w-[160px] object-contain"
                  />
                  <div class="mt-4">
                    <h2 class="text-sm font-bold text-zinc-900">
                      {brand.name}
                    </h2>
                    <Show when={brand.products_count !== undefined}>
                      <p class="text-xs text-zinc-500">
                        {brand.products_count} produtos
                      </p>
                    </Show>
                  </div>
                </Link>
              )}
            </For>
          </div>
        </Show>
      </div>
    </StoreShell>
  );
}
