import { preload } from "react-dom";
import { cn } from "@/lib/utils";

type PageLoaderProps = {
  label?: string;
  className?: string;
  compact?: boolean;
};

export function PageLoader({
  label = "Loading Atelier",
  className,
  compact = false,
}: PageLoaderProps) {
  // CSS masks are fetched in CORS mode, so the preload has to match to be reused.
  preload("/brand/atelier-feather.png", { as: "image", crossOrigin: "anonymous", fetchPriority: "high" });

  return (
    <div
      role="status"
      aria-live="polite"
      aria-busy="true"
      className={cn(
        "relative flex w-full flex-col items-center justify-center overflow-hidden",
        compact ? "min-h-[36vh] py-12" : "min-h-[60vh] py-16 md:min-h-[70vh] md:py-24",
        className
      )}
    >
      <div
        aria-hidden
        className="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_center,rgb(247,242,240)_0%,transparent_65%)]"
      />

      <div className="relative flex flex-col items-center gap-6 animate-fade-up md:gap-7">
        {/* The feather from the logo: it flaps from its root while light sweeps to the tip. */}
        <div aria-hidden data-testid="loader-feather" className="atelier-feather w-32 md:w-40">
          <span className="atelier-feather-shape" />
        </div>

        <div className="text-center">
          <p className="font-display text-xl tracking-tight text-burgundy md:text-2xl">{label}</p>
          <div className="mt-3 flex items-center justify-center gap-1.5" aria-hidden>
            <span className="atelier-loader-dot h-1.5 w-1.5 rounded-full bg-crimson" />
            <span className="atelier-loader-dot atelier-loader-dot-2 h-1.5 w-1.5 rounded-full bg-crimson" />
            <span className="atelier-loader-dot atelier-loader-dot-3 h-1.5 w-1.5 rounded-full bg-crimson" />
          </div>
        </div>
      </div>
    </div>
  );
}
