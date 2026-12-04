import { config } from "../app/config";

const brlFormatter = new Intl.NumberFormat("pt-BR", {
  style: "currency",
  currency: "BRL",
});

export function formatCents(cents: number | null | undefined): string {
  const safe = typeof cents === "number" && Number.isFinite(cents) ? cents : 0;
  return brlFormatter.format(safe / 100);
}

export function formatCep(raw: string): string {
  const digits = raw.replace(/\D/g, "").slice(0, 8);
  if (digits.length > 5) {
    return `${digits.slice(0, 5)}-${digits.slice(5)}`;
  }
  return digits;
}

export function formatPhone(raw: string): string {
  const d = raw.replace(/\D/g, "").slice(0, 11);
  if (d.length <= 2) return d;
  if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`;
  if (d.length <= 10)
    return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
  return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`;
}

export function formatCpfCnpj(raw: string): string {
  const d = raw.replace(/\D/g, "").slice(0, 14);
  if (d.length <= 11) {
    return d
      .replace(/^(\d{3})(\d)/, "$1.$2")
      .replace(/^(\d{3})\.(\d{3})(\d)/, "$1.$2.$3")
      .replace(/\.(\d{3})(\d)/, ".$1-$2");
  }
  return d
    .replace(/^(\d{2})(\d)/, "$1.$2")
    .replace(/^(\d{2})\.(\d{3})(\d)/, "$1.$2.$3")
    .replace(/\.(\d{3})(\d)/, ".$1/$2")
    .replace(/(\d{4})(\d)/, "$1-$2");
}

/**
 * Miniatura WebP de 480px gerada ao lado da imagem original
 * (ex.: /storage/products/2026/12/abc.jpg -> /storage/products/2026/12/abc-480.webp).
 * Retorna null quando a imagem não é do storage do catálogo.
 */
export function thumbUrl(path: string | null | undefined): string | null {
  if (!path) return null;
  const m = path.match(/^(.*\/storage\/(?:products|branding|catalog|uploads|media)\/.+?)\.(?:jpe?g|png|webp)$/i);
  if (!m || m[1].endsWith("-480")) return null;
  return assetUrl(`${m[1]}-480.webp`);
}

export function assetUrl(path: string | null | undefined): string {
  if (!path) return "/placeholder-product.svg";
  if (path.startsWith("http://") || path.startsWith("https://")) return path;
  if (path.startsWith("/storage/")) {
    return `${config.authUrl}${path}`;
  }
  return path;
}

/**
 * Valida se um número de WhatsApp é real e não um placeholder/fictício.
 * Rejeita valores vazios, com menos de 10 dígitos, sequências repetidas e o placeholder 5511900000000.
 */
export function isWhatsAppConfigured(
  whatsappNumber: string | null | undefined,
): boolean {
  if (!whatsappNumber) return false;
  const digits = String(whatsappNumber).replace(/\D/g, "");
  if (digits.length < 10 || digits.length > 15) return false;
  if (digits === "5511900000000" || digits === "11900000000") return false;
  if (/^(\d)\1+$/.test(digits)) return false;
  if (digits.endsWith("00000000")) return false;
  return true;
}

export function cleanWhatsAppDigits(
  whatsappNumber: string | null | undefined,
): string | null {
  const envNumber = (
    typeof import.meta !== "undefined" && import.meta.env?.VITE_WHATSAPP_NUMBER
  ) as string | undefined;
  const candidate =
    envNumber && isWhatsAppConfigured(envNumber) ? envNumber : whatsappNumber;
  if (!isWhatsAppConfigured(candidate)) return null;
  let digits = String(candidate).replace(/\D/g, "");
  if (!digits.startsWith("55") && (digits.length === 10 || digits.length === 11)) {
    digits = `55${digits}`;
  }
  return digits;
}

export function whatsappUrl(
  whatsappNumber: string | undefined,
  message: string,
): string {
  const digits = cleanWhatsAppDigits(whatsappNumber);
  if (!digits) {
    return `/contato?assunto=duvida-produto&mensagem=${encodeURIComponent(message)}`;
  }
  return `https://wa.me/${digits}?text=${encodeURIComponent(message)}`;
}

export function formatDate(isoString: string | null | undefined): string {
  if (!isoString) return "—";
  try {
    const d = new Date(isoString);
    if (isNaN(d.getTime())) return isoString;
    return d.toLocaleDateString("pt-BR", {
      day: "2-digit",
      month: "2-digit",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  } catch {
    return isoString;
  }
}

export function orderStatusLabel(status: string): string {
  const labels: Record<string, string> = {
    pending_payment: "Aguardando pagamento",
    paid: "Pago",
    preparing: "Em separação",
    shipped: "Enviado",
    delivered: "Entregue",
    cancelled: "Cancelado",
    refunded: "Reembolsado",
    partially_refunded: "Parcialmente reembolsado",
    payment_failed: "Pagamento recusado",
    expired: "Expirado",
  };
  return labels[status] || status;
}

export function paymentStatusLabel(status: string): string {
  const labels: Record<string, string> = {
    pending: "Pendente",
    processing: "Em processamento",
    unknown: "Aguardando confirmação",
    failed: "Operação não concluída",
    approved: "Aprovado",
    rejected: "Recusado",
    cancelled: "Cancelado",
    refunded: "Reembolsado",
    partially_refunded: "Parcialmente reembolsado",
    charged_back: "Chargeback",
    expired: "Expirado",
  };
  return labels[status] || status;
}
