import { describe, expect, it } from "vitest";
import {
  isValidCnpj,
  publicCnpj,
  publicEmail,
  publicPhone,
  publicText,
  publicWhatsapp,
  sanitizePublicContact,
  telHref,
} from "../../src/lib/storeContact";

describe("storeContact", () => {
  it("hides placeholder institutional data", () => {
    const s = sanitizePublicContact({
      cnpj: "00.000.000/0001-00 (A definir antes da publicação)",
      company_legal_name: "",
      address: "Endereço comercial a definir no backoffice",
      email: "atendimento@misturafeminina.local",
      phone: "(11) 0000-0000",
      whatsapp_number: "5511900000000",
    });
    expect(s).toEqual({
      cnpj: "",
      company_legal_name: "",
      address: "",
      email: "",
      phone: "",
      whatsapp_number: "",
    });
  });

  it("validates and formats real data", () => {
    expect(isValidCnpj("11.222.333/0001-81")).toBe(true);
    expect(isValidCnpj("11.222.333/0001-82")).toBe(false);
    expect(publicCnpj("11222333000181")).toBe("11.222.333/0001-81");
    expect(publicEmail("Suporte@MisturaFemina.com.br")).toBe(
      "suporte@misturafeminina.com.br",
    );
    expect(publicPhone("1133334444")).toBe("(11) 3333-4444");
    expect(publicPhone("+55 (11) 98123-4567")).toBe("(11) 98123-4567");
    expect(publicWhatsapp("(11) 98123-4567")).toBe("5511981234567");
    expect(telHref("(11) 3333-4444")).toBe("tel:+551133334444");
    expect(publicText("Rua das Flores, 100")).toBe("Rua das Flores, 100");
  });

  it("falls back to the env WhatsApp when the configured one is fake", () => {
    const s = sanitizePublicContact(
      {
        cnpj: "",
        company_legal_name: "",
        address: "",
        email: "",
        phone: "",
        whatsapp_number: "5511900000000",
      },
      "11981234567",
    );
    expect(s.whatsapp_number).toBe("5511981234567");
  });
});
