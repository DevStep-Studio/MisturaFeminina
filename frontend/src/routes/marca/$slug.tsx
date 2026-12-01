import { createFileRoute, redirect } from "@tanstack/solid-router";
import { CatalogListingView } from "../../features/storefront/components/CatalogListingView";
import type { BrandItem } from "../../features/storefront/types";
import { ApiError, api } from "../../lib/api";
import {
  buildBreadcrumbSchema,
  hasCatalogFilterParams,
  seoHead,
} from "../../lib/seo";

interface BrandLoaderResult {
  brand: BrandItem;
  total: number | null;
}

export const Route = createFileRoute("/marca/$slug")({
  loader: async ({ params }): Promise<BrandLoaderResult | null | undefined> => {
    try {
      const res = await api<{
        data: { brand?: BrandItem; meta?: { total?: number } };
      }>(
        `/catalog/brands/${params.slug}?per_page=1`,
        { authenticated: false },
      );
      if (!res.data?.brand) return null;
      return {
        brand: res.data.brand,
        total: typeof res.data.meta?.total === "number" ? res.data.meta.total : null,
      };
    } catch (err) {
      if (err instanceof ApiError && err.status === 301 && err.redirectTo) {
        throw redirect({ to: err.redirectTo, replace: true });
      }
      if (err instanceof ApiError && err.status === 404) {
        return null;
      }
      return undefined;
    }
  },
  head: ({ loaderData, params }) => {
    const brand = loaderData?.brand;
    const isEmptyBrand = loaderData !== null && loaderData !== undefined && loaderData.total === 0;
    const isFiltered = hasCatalogFilterParams();
    const name = brand?.name || params.slug;
    return seoHead({
      title: brand?.seo_title || `${name} | Mistura Feminina`,
      description:
        brand?.seo_description ||
        brand?.description ||
        `Confira a linha completa de produtos ${name} na Mistura Feminina. Conheça as opções e compre com envio para todo o Brasil.`,
      path: `/marca/${params.slug}`,
      noindex: loaderData === null,
      robots:
        loaderData === null
          ? "noindex, nofollow"
          : isEmptyBrand || isFiltered
            ? "noindex, follow"
            : undefined,
      jsonLd: buildBreadcrumbSchema([
        { name: "Início", path: "/" },
        { name: "Marcas", path: "/marcas" },
        { name, path: `/marca/${params.slug}` },
      ]),
    });
  },
  component: BrandPage,
});

function BrandPage() {
  const params = Route.useParams();
  const loaderData = Route.useLoaderData();
  const brandMeta = () => loaderData()?.brand ?? null;

  return (
    <CatalogListingView
      title={brandMeta()?.name || `Marca: ${params().slug}`}
      subtitle={brandMeta()?.description}
      breadcrumbs={[
        { label: "Marcas", to: "/marcas" },
        { label: brandMeta()?.name || params().slug },
      ]}
      endpoint={`/catalog/brands/${params().slug}`}
    />
  );
}
