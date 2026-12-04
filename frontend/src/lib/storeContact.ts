/**
 * Dados institucionais exibidos ao cliente (rodapé, Contato, atendimento).
 * Espelha `App\Domain\Settings\Support\PublicStoreContact` no backend:
 * valores de exemplo viram string vazia para que a interface oculte o campo.
 */

const EMAIL_DOMAIN_FIXES: Record<string, string> = {
  "misturafemina.com.br": "misturafeminina.com.br",
};

const PLACEHOLDER_MARKERS = [
  "a definir",
  "definir no backoffice",
  "exemplo",
  "placeholder",
  "lorem ipsum",
];

export function isValidCnpj(raw: string | null | undefined): boolean {
  const d = String(raw ?? "").replace(/\D/g, "");
  if (d.length !== 14 || /^(\d)\1{13}$/.test(d)) return false;
  for (const length of [12, 13]) {
    let sum = 0;
    let weight = length - 7;
    for (let i = 0; i < length; i++) {
      sum += Number(d[i]) * weight;
      weight = weight === 2 ? 9 : weight - 1;
    }
    const check = sum % 11 < 2 ? 0 : 11 - (sum % 11);
    if (Number(d[length]) !== check) return false;
  }
  return true;
}

export function publicCnpj(raw: string | null | undefined): string {
  const d = String(raw ?? "").replace(/\D/g, "");
  if (!isValidCnpj(d)) return "";
  return `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5, 8)}/${d.slice(8, 12)}-${d.slice(12)}`;
}

export function publicText(raw: string | null | undefined): string {
  const text = String(raw ?? "").trim();
  const lower = text.toLowerCase();
  return PLACEHOLDER_MARKERS.some((m) => lower.includes(m)) ? "" : text;
}

export function publicEmail(raw: string | null | undefined): string {
  const email = String(raw ?? "").trim().toLowerCase();
  const match = /^([^\s@]+)@([^\s@]+\.[^\s@]+)$/.exec(email);
  if (!match) return "";
  const domain = EMAIL_DOMAIN_FIXES[match[2]] ?? match[2];
  if (
    /\.(local|localhost|test|example|invalid)$/.test(domain) ||
    ["example.com", "example.org", "example.net"].includes(domain)
  ) {
    return "";
  }
  return `${match[1]}@${domain}`;
}

/** DDD + número (10/11 dígitos) ou null quando inválido/fictício. */
function nationalDigits(raw: string | null | undefined): string | null {
  let d = String(raw ?? "").replace(/\D/g, "");
  if (d.length >= 12 && d.startsWith("55")) d = d.slice(2);
  if (d.length === 11 && d.startsWith("0")) d = d.slice(1);
  if (d.length !== 10 && d.length !== 11) return null;
  const ddd = Number(d.slice(0, 2));
  const number = d.slice(2);
  const validPrefix =
    number.length === 9 ? number[0] === "9" : /^[2-5]/.test(number);
  if (
    ddd < 11 ||
    !validPrefix ||
    /^9?(\d)\1+$/.test(number) ||
    ["912345678", "23456789", "987654321"].includes(number)
  ) {
    return null;
  }
  return d;
}

export function publicPhone(raw: string | null | undefined): string {
  const d = nationalDigits(raw);
  if (!d) return "";
  const n = d.slice(2);
  return n.length === 9
    ? `(${d.slice(0, 2)}) ${n.slice(0, 5)}-${n.slice(5)}`
    : `(${d.slice(0, 2)}) ${n.slice(0, 4)}-${n.slice(4)}`;
}

export function publicWhatsapp(raw: string | null | undefined): string {
  const d = nationalDigits(raw);
  return d ? `55${d}` : "";
}

/** Link `tel:` no formato internacional (+55...). */
export function telHref(raw: string | null | undefined): string {
  const d = nationalDigits(raw);
  return d ? `tel:+55${d}` : "";
}

type ContactFields = {
  cnpj: string;
  company_legal_name: string;
  address: string;
  email: string;
  phone: string;
  whatsapp_number: string;
};

export function sanitizePublicContact<T extends ContactFields>(
  settings: T,
  fallbackWhatsapp = "",
): T {
  return {
    ...settings,
    cnpj: publicCnpj(settings.cnpj),
    company_legal_name: publicText(settings.company_legal_name),
    address: publicText(settings.address),
    email: publicEmail(settings.email),
    phone: publicPhone(settings.phone),
    whatsapp_number:
      publicWhatsapp(settings.whatsapp_number) ||
      publicWhatsapp(fallbackWhatsapp),
  };
}
