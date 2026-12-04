import { NewsletterForm } from "./NewsletterForm";

export function NewsletterSection() {
  return (
    <section
      aria-labelledby="newsletter-heading"
      class="mf-scroll-reveal border-t border-[#EBD4EC] bg-[#FAF5FB] py-10 sm:py-12"
    >
      <div class="mx-auto max-w-7xl px-4 sm:px-6">
        <div class="flex flex-col gap-8 lg:flex-row lg:items-center lg:justify-between">
          {/* Header */}
          <div class="max-w-xl">
            <h2
              id="newsletter-heading"
              class="text-xl font-bold tracking-tight text-[#2E1049] sm:text-2xl"
            >
              Cadastre-se em nossa newsletter
            </h2>
            <p class="mt-1 text-xs text-[#523B66] sm:text-sm">
              Receba novidades, reposições e ofertas exclusivas em primeira mão.
            </p>
          </div>

          {/* Form with Icons in Inputs */}
          <NewsletterForm idPrefix="nl" source="section" class="max-w-xl" />
        </div>
      </div>
    </section>
  );
}
