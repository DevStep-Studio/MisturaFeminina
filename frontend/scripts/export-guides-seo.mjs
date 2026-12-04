// Gera public/seo-guides.json a partir de nailGuidesData.ts para o SSR (index.php)
// mostrar o artigo completo dos guias ao Google. Roda antes do vite build.
import { writeFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
// nailGuidesData.ts só tem tipos e dados: o Node importa direto removendo os tipos.
const mod = await import(resolve(root, "src/features/storefront/data/nailGuidesData.ts"));
const guides = Object.fromEntries(
  mod.NAIL_GUIDES.map((g) => [
    g.slug,
    {
      title: g.title,
      subtitle: g.subtitle,
      summary: g.summary,
      datePublished: g.datePublished,
      dateModified: g.dateModified,
      image: g.image,
      contentHtml: g.contentHtml.replace(/\s+\n/g, "\n").trim(),
      faqs: g.faqs,
      relatedProducts: g.relatedProducts.map(({ name, slug }) => ({ name, slug })),
      relatedCategories: g.relatedCategories,
    },
  ]),
);
writeFileSync(resolve(root, "public/seo-guides.json"), JSON.stringify(guides));
console.log(`seo-guides.json: ${Object.keys(guides).length} guias`);
