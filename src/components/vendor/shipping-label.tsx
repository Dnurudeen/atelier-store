"use client";

import { useEffect, useRef, useState } from "react";
import JsBarcode from "jsbarcode";
import QRCode from "qrcode";
import type { ShippingLabelData } from "@/lib/vendor";
import { formatNaira } from "@/lib/utils";

/** QR code (as an inline SVG string) that opens the package's scan page on any phone. */
function QrCode({ value, size = 112 }: { value: string; size?: number }) {
  const [svg, setSvg] = useState<string>("");
  useEffect(() => {
    let alive = true;
    QRCode.toString(value, { type: "svg", margin: 0, errorCorrectionLevel: "M", color: { dark: "#111111", light: "#ffffff" } })
      .then((out) => alive && setSvg(out))
      .catch(() => alive && setSvg(""));
    return () => {
      alive = false;
    };
  }, [value]);
  return (
    <div
      role="img"
      aria-label="Scan to update this package"
      data-testid="label-qr"
      style={{ width: size, height: size }}
      className="[&>svg]:h-full [&>svg]:w-full"
      dangerouslySetInnerHTML={{ __html: svg }}
    />
  );
}

/** Code 128 barcode of the package code, for courier hand scanners. */
function Barcode({ value }: { value: string }) {
  const ref = useRef<SVGSVGElement>(null);
  useEffect(() => {
    if (!ref.current) return;
    try {
      JsBarcode(ref.current, value, { format: "CODE128", displayValue: false, height: 56, margin: 0, width: 1.6 });
    } catch {
      // An invalid value simply renders no bars; the code is printed below anyway.
    }
  }, [value]);
  return <svg ref={ref} data-testid="label-barcode" className="h-14 w-full" preserveAspectRatio="none" />;
}

export function ShippingLabel({ label }: { label: ShippingLabelData }) {
  const cod = label.payment_type === "pay_on_delivery";
  const ship = label.ship_to;

  return (
    <article className="mx-auto w-full max-w-[420px] break-inside-avoid border-2 border-black bg-white p-3 font-sans text-[11px] leading-snug text-black print:my-0 print:break-after-page" aria-label={`Shipping label ${label.package_code}`}>
      <header className="flex items-center justify-between border-b-2 border-black pb-1.5">
        <span className="text-[10px] font-semibold tracking-wide uppercase">Payment type</span>
        <span className="text-[13px] font-extrabold uppercase">{cod ? `Pay on delivery · ${formatNaira(label.amount_to_collect)}` : "Prepaid"}</span>
      </header>

      <div className="flex items-center justify-between border-b border-black py-1.5">
        <span className="font-display text-[17px] font-bold tracking-tight text-[#4a0c14]">ATELIER</span>
        <span className="border border-black px-1.5 py-0.5 text-[10px] font-bold uppercase">{label.shipping_method === "drop_off" ? "Drop-off" : "Seller courier"}</span>
      </div>

      <div className="flex items-stretch gap-3 border-b-2 border-black py-2">
        <div className="flex-1">
          <p className="text-[9px] font-semibold tracking-wide uppercase">Sorting code</p>
          <p className="text-[44px] leading-none font-black tracking-tight">{label.sorting_code}</p>
          <p className="mt-1 text-[10px]">Order {label.order_number}</p>
        </div>
        <div className="border-l border-black pl-3 text-center">
          <QrCode value={label.scan_url} />
          <p className="mt-0.5 text-[8px] font-semibold uppercase">Customer: scan on delivery</p>
        </div>
      </div>

      <div className="border-b border-black py-2 text-center">
        <Barcode value={label.package_code} />
        <p className="mt-1 font-mono text-[13px] font-bold tracking-wider">{label.package_code}</p>
        <p className="text-[8px] font-semibold uppercase">Barcode: seller scans at hand-over</p>
        <p className="text-[9px]">Order date: {label.order_date}</p>
      </div>

      <div className="grid grid-cols-2 border-b border-black">
        <div className="border-r border-black py-1.5 pr-2">
          <p className="text-[9px] font-semibold tracking-wide uppercase">Origin</p>
          <p className="font-bold">{label.origin.name}</p>
          {label.origin.address && <p>{[label.origin.address, label.origin.state].filter(Boolean).join(", ")}</p>}
        </div>
        <div className="py-1.5 pl-2">
          <p className="text-[9px] font-semibold tracking-wide uppercase">Destination</p>
          <p className="font-bold">{[label.destination.city, label.destination.state].filter(Boolean).join(", ")}</p>
        </div>
      </div>

      <div className="border-b border-black py-1.5">
        <p className="text-[9px] font-semibold tracking-wide uppercase">Ship to</p>
        <p className="text-[16px] font-extrabold">{ship.name}</p>
        <p>{[ship.address, ship.city, ship.state, ship.postal_code].filter(Boolean).join(", ")}</p>
        <p className="font-semibold">{ship.phone}</p>
      </div>

      <div className="border-b border-black py-1.5">
        <p className="text-[9px] font-semibold tracking-wide uppercase">Sold by</p>
        <p className="font-bold">{label.sold_by}</p>
      </div>

      <table className="w-full border-b-2 border-[#a81f2a] text-left">
        <thead>
          <tr className="text-[9px] uppercase">
            <th className="w-10 py-1 font-semibold">Qty</th>
            <th className="py-1 font-semibold">Product</th>
          </tr>
        </thead>
        <tbody>
          {label.items.map((item, i) => (
            <tr key={i}>
              <td className="py-0.5 font-bold">{item.quantity}</td>
              <td className="py-0.5">
                {item.name}
                {item.variant ? ` · ${item.variant}` : ""}
              </td>
            </tr>
          ))}
        </tbody>
      </table>

      <p className="pt-1.5 text-[9px] font-semibold">
        Verify the contents of the package in the presence of the delivery agent{cod ? " before paying" : ""}. Scan the QR code to confirm you received it.
      </p>
    </article>
  );
}
