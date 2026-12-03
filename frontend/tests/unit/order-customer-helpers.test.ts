import { describe, expect, it } from "vitest";
import {
  CANCELLATION_STATE_LABELS,
  NOT_INFORMED,
  addressFields,
  addressToText,
  normalizeWhatsappPhone,
  orNotInformed,
  whatsappLink,
} from "../../src/features/admin/orders/order-customer-helpers";

describe("admin order customer helpers", () => {
  it("normaliza apenas celulares BR válidos para WhatsApp", () => {
    expect(normalizeWhatsappPhone("(11) 98888-7777")).toBe("5511988887777");
    expect(normalizeWhatsappPhone("+55 21 99999-0000")).toBe("5521999990000");
    expect(normalizeWhatsappPhone("1133334444")).toBeNull();
    expect(normalizeWhatsappPhone("98888-7777")).toBeNull();
    expect(normalizeWhatsappPhone("(10) 98888-7777")).toBeNull();
    expect(normalizeWhatsappPhone("")).toBeNull();
    expect(normalizeWhatsappPhone(null)).toBeNull();
    expect(whatsappLink("11 98888-7777")).toBe("https://wa.me/5511988887777");
    expect(whatsappLink("8888-7777")).toBeNull();
  });

  it("mostra Não informado para campos ausentes", () => {
    expect(orNotInformed("")).toBe(NOT_INFORMED);
    expect(orNotInformed(null)).toBe(NOT_INFORMED);
    const fields = addressFields({ street: "Av Paulista", number: "10" });
    expect(fields.find((f) => f.label === "Complemento")?.value).toBe(
      NOT_INFORMED,
    );
    expect(fields.find((f) => f.label === "Rua")?.value).toBe("Av Paulista");
  });

  it("monta endereço copiável completo", () => {
    expect(
      addressToText({
        street: "Av Paulista",
        number: "1000",
        complement: "Ap 5",
        neighborhood: "Bela Vista",
        city: "São Paulo",
        state: "SP",
        cep: "01310100",
      }),
    ).toBe(
      "Av Paulista, 1000 - Ap 5 - Bela Vista - São Paulo/SP - CEP 01310100",
    );
    expect(addressToText(null)).toBe("");
  });

  it("tem rótulos para todos os estados de cancelamento", () => {
    expect(Object.keys(CANCELLATION_STATE_LABELS).sort()).toEqual(
      [
        "order_cancelled",
        "payment_cancelled",
        "refund_confirmed",
        "refund_requested",
        "unknown",
      ].sort(),
    );
  });
});
