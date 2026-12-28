"use client";

import { MoreHorizontal } from "lucide-react";
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { createPortal } from "react-dom";

const WIDTH = 176;
const GAP = 4;

/**
 * "⋯" row menu. It renders into <body> so scrolling tables and cards with hidden
 * overflow can't cut it off, and opens upwards when there's no room below.
 */
export function ActionMenu({ label, children }: { label: string; children: (close: () => void) => ReactNode }) {
  const [style, setStyle] = useState<CSSProperties | null>(null);
  const button = useRef<HTMLButtonElement>(null);
  const menu = useRef<HTMLDivElement>(null);
  const open = style !== null;
  const close = () => setStyle(null);

  function toggle() {
    if (open || !button.current) return close();
    const r = button.current.getBoundingClientRect();
    const left = Math.max(8, Math.min(r.right - WIDTH, window.innerWidth - WIDTH - 8));
    const openUp = window.innerHeight - r.bottom < 190 && r.top > window.innerHeight - r.bottom;
    setStyle(openUp ? { left, bottom: window.innerHeight - r.top + GAP, width: WIDTH } : { left, top: r.bottom + GAP, width: WIDTH });
  }

  useEffect(() => {
    if (!open) return;
    const dismiss = () => setStyle(null);
    const onDown = (e: PointerEvent) => {
      const target = e.target as Node;
      if (!menu.current?.contains(target) && !button.current?.contains(target)) dismiss();
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return;
      dismiss();
      button.current?.focus();
    };
    document.addEventListener("pointerdown", onDown);
    document.addEventListener("keydown", onKey);
    // Capture phase also catches scrolling inside tables and dashboard panels.
    window.addEventListener("scroll", dismiss, true);
    window.addEventListener("resize", dismiss);
    return () => {
      document.removeEventListener("pointerdown", onDown);
      document.removeEventListener("keydown", onKey);
      window.removeEventListener("scroll", dismiss, true);
      window.removeEventListener("resize", dismiss);
    };
  }, [open]);

  return (
    <>
      <button ref={button} type="button" onClick={toggle} className="rounded-md p-1.5 hover:bg-surface" aria-label={label} aria-haspopup="true" aria-expanded={open}>
        <MoreHorizontal size={18} />
      </button>
      {style &&
        createPortal(
          <div ref={menu} role="group" aria-label={label} style={style} className="fixed z-[60] rounded-md border border-border bg-white py-1 text-left text-[13px] shadow-xl">
            {children(close)}
          </div>,
          document.body
        )}
    </>
  );
}
