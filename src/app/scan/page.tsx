"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { Camera, ScanLine } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { tokenFromScan } from "@/lib/fulfilment";

type Detector = { detect: (source: HTMLVideoElement) => Promise<{ rawValue: string }[]> };
type DetectorCtor = new (options: { formats: string[] }) => Detector;

/**
 * In-app scanner. Most phones can simply point the camera app at the label's QR code;
 * this page uses the browser's BarcodeDetector where available, with a manual fallback.
 */
export default function ScanPage() {
  const router = useRouter();
  const videoRef = useRef<HTMLVideoElement>(null);
  const [supported] = useState(() => typeof window !== "undefined" && "BarcodeDetector" in window);
  const [active, setActive] = useState(false);
  const [manual, setManual] = useState("");
  const [message, setMessage] = useState<string | null>(null);

  useEffect(() => {
    if (!active) return;
    let stream: MediaStream | null = null;
    let stopped = false;
    let timer: ReturnType<typeof setTimeout>;

    (async () => {
      try {
        const Ctor = (window as unknown as { BarcodeDetector: DetectorCtor }).BarcodeDetector;
        const detector = new Ctor({ formats: ["qr_code"] });
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "environment" } });
        if (!videoRef.current || stopped) return;
        videoRef.current.srcObject = stream;
        await videoRef.current.play();
        const tick = async () => {
          if (stopped || !videoRef.current) return;
          try {
            const codes = await detector.detect(videoRef.current);
            const token = codes.map((c) => tokenFromScan(c.rawValue)).find(Boolean);
            if (token) {
              stopped = true;
              router.push(`/scan/${token}`);
              return;
            }
          } catch {
            // keep scanning
          }
          timer = setTimeout(tick, 350);
        };
        void tick();
      } catch {
        setMessage("We couldn't open the camera. Allow camera access, or type the code from the label.");
        setActive(false);
      }
    })();

    return () => {
      stopped = true;
      clearTimeout(timer);
      stream?.getTracks().forEach((t) => t.stop());
    };
  }, [active, router]);

  return (
    <main className="min-h-[70vh] bg-[var(--page-bg)] px-4 py-8">
      <div className="mx-auto max-w-md space-y-3">
        <div className="flex items-center gap-2 text-burgundy">
          <ScanLine size={20} />
          <h1 className="font-display text-xl">Scan a package</h1>
        </div>
        <section className="rounded-md bg-white p-4 text-[13px]">
          <p className="text-muted">Point your phone&apos;s camera at the QR code on an Atelier shipping label. Sellers scan when handing a package over; customers scan when it arrives.</p>
          {supported ? (
            <>
              {active && <video ref={videoRef} className="mt-3 aspect-square w-full rounded-md bg-black object-cover" muted playsInline />}
              <Button className="mt-3 w-full" variant={active ? "outline" : "primary"} onClick={() => setActive((v) => !v)}>
                <Camera size={16} /> {active ? "Stop camera" : "Start camera"}
              </Button>
            </>
          ) : (
            <p className="mt-2 rounded-md bg-surface p-2.5">Tip: open your phone&apos;s camera app and point it at the QR code. It opens this page for you.</p>
          )}
          {message && <p className="mt-2 text-crimson">{message}</p>}
        </section>
        <form
          className="space-y-2 rounded-md bg-white p-4 text-[13px]"
          onSubmit={(e) => {
            e.preventDefault();
            const token = tokenFromScan(manual);
            if (token) router.push(`/scan/${token}`);
            else setMessage("That doesn't look like a label link or code.");
          }}
        >
          <Input label="Or paste the label link" value={manual} onChange={(e) => setManual(e.target.value)} placeholder="https://…/scan/…" />
          <Button type="submit" variant="outline" className="w-full">
            Open package
          </Button>
        </form>
      </div>
    </main>
  );
}
