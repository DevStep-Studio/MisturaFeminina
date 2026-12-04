import { createEffect, createSignal, splitProps, type JSX } from "solid-js";
import { assetUrl, thumbUrl } from "../../../lib/format";

type ProductImageProps = Omit<
  JSX.ImgHTMLAttributes<HTMLImageElement>,
  "src" | "onError"
> & {
  src?: string | null;
  /** Usa a miniatura de 480px. Padrão: quando width <= 300. */
  thumb?: boolean;
};

const FALLBACK = "/placeholder-product.svg";

export function ProductImage(props: ProductImageProps) {
  const [local, rest] = splitProps(props, ["src", "thumb"]);
  // 0 = miniatura, 1 = original, 2 = placeholder
  const [stage, setStage] = createSignal(0);
  createEffect(() => {
    void local.src;
    setStage(0);
  });

  const original = () => assetUrl(local.src?.trim());
  const wantsThumb = () =>
    local.thumb ?? (Number(rest.width) > 0 && Number(rest.width) <= 300);
  const thumb = () => (wantsThumb() ? thumbUrl(local.src?.trim()) : null);

  const current = () => {
    if (stage() === 0 && thumb()) return thumb()!;
    if (stage() <= 1) return original();
    return FALLBACK;
  };

  return (
    <img
      decoding="async"
      {...rest}
      src={current()}
      onError={() => {
        if (current() === FALLBACK) return;
        setStage(stage() === 0 && thumb() ? 1 : 2);
      }}
    />
  );
}
