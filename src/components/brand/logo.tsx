import Image from "next/image";
import Link from "next/link";
import { cn } from "@/lib/utils";

type BrandLogoProps = {
  variant?: "header" | "footer";
  className?: string;
  href?: string;
  priority?: boolean;
};

/**
 * Uses tightly-cropped, web-sized copies of the masters in /public/new.
 * Header: burgundy mark for light backgrounds.
 * Footer: white mark for burgundy backgrounds.
 */
export function BrandLogo({
  variant = "header",
  className,
  href = "/",
  priority,
}: BrandLogoProps) {
  const src = variant === "footer" ? "/brand/atelier-logo-white.png" : "/brand/atelier-logo.png";

  const image = (
    <span
      className={cn(
        "relative inline-block",
        variant === "footer" ? "h-12 md:h-16" : "h-10 md:h-[54px]",
        className
      )}
    >
      <Image
        src={src}
        alt="Atelier Nigeria"
        width={720}
        height={284}
        sizes="170px"
        priority={priority}
        className="h-full w-auto max-w-none"
        style={{ width: "auto", height: "100%" }}
      />
    </span>
  );

  if (!href) return image;

  return (
    <Link href={href} className="inline-flex items-center" aria-label="Atelier Nigeria home">
      {image}
    </Link>
  );
}
