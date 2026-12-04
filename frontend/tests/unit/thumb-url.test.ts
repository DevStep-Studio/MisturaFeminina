import { describe, expect, it } from "vitest";
import { thumbUrl } from "../../src/lib/format";

describe("thumbUrl", () => {
  it("gera a miniatura -480.webp para imagens do storage do catálogo", () => {
    expect(thumbUrl("/storage/products/2026/12/abc.jpg")).toMatch(/\/storage\/products\/2026\/12\/abc-480\.webp$/);
    expect(thumbUrl("https://api.x.com/storage/branding/2026/11/logo.PNG")).toBe(
      "https://api.x.com/storage/branding/2026/11/logo-480.webp",
    );
  });
  it("ignora caminhos fora do catálogo, vazios ou já miniatura", () => {
    expect(thumbUrl(null)).toBeNull();
    expect(thumbUrl("/logo-mf.png")).toBeNull();
    expect(thumbUrl("/storage/products/a-480.webp")).toBeNull();
  });
});
