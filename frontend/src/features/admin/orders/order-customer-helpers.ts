/**
 * Helpers puros para dados de cliente no admin de pedidos.
 * WhatsApp: apenas celular BR válido (55 + DDD + 9 dígitos começando com 9).
 * Nunca afirma que o número tem WhatsApp — só que o formato é compatível.
 */

export const NOT_INFORMED = "Não informado";

export const WHATSAPP_INVALID_MESSAGE =
  "Número incompleto ou inválido para WhatsApp";

export function normalizeWhatsappPhone(
  raw: string | null | undefined,
): string | null {
  let digits = String(raw ?? "").replace(/\D+/g, "");
  if (!digits) return null;
  digits = digits.replace(/^0+/, "");
  if (digits.length === 11) digits = `55${digits}`;
  if (digits.length !== 13 || !digits.startsWith("55")) return null;
  const ddd = Number(digits.slice(2, 4));
  if (ddd < 11 || ddd > 99 || ddd % 10 === 0) return null;
  if (digits[4] !== "9") return null;
  return digits;
}

export function whatsappLink(raw: string | null | undefined): string | null {
  const n = normalizeWhatsappPhone(raw);
  return n ? `https://wa.me/${n}` : null;
}

export function orNotInformed(value: unknown): string {
  const s = value === null || value === undefined ? "" : String(value).trim();
  return s === "" ? NOT_INFORMED : s;
}

export interface AddressSnapshot {
  recipient_name?: string | null;
  street?: string | null;
  number?: string | null;
  complement?: string | null;
  neighborhood?: string | null;
  city?: string | null;
  state?: string | null;
  cep?: string | null;
}

export function addressFields(
  a: AddressSnapshot | null | undefined,
): { label: string; value: string }[] {
  const s = a ?? {};
  return [
    { label: "Rua", value: orNotInformed(s.street) },
    { label: "Número", value: orNotInformed(s.number) },
    { label: "Complemento", value: orNotInformed(s.complement) },
    { label: "Bairro", value: orNotInformed(s.neighborhood) },
    { label: "Cidade", value: orNotInformed(s.city) },
    { label: "Estado", value: orNotInformed(s.state) },
    { label: "CEP", value: orNotInformed(s.cep) },
  ];
}

export function addressToText(a: AddressSnapshot | null | undefined): string {
  const s = a ?? {};
  const line1 = [s.street, s.number]
    .filter((v) => v && String(v).trim())
    .join(", ");
  const parts = [
    line1,
    s.complement,
    s.neighborhood,
    [s.city, s.state].filter((v) => v && String(v).trim()).join("/"),
    s.cep ? `CEP ${s.cep}` : "",
  ]
    .map((v) => String(v ?? "").trim())
    .filter(Boolean);
  return parts.join(" - ");
}

export const CANCELLATION_STATE_LABELS: Record<string, string> = {
  order_cancelled: "Pedido cancelado no site",
  payment_cancelled: "Pagamento cancelado",
  refund_requested: "Estorno solicitado",
  refund_confirmed: "Estorno confirmado",
  unknown: "Estado desconhecido",
};
