import { describe, expect, it } from "vitest";
import { MAX_EDGE, planResize } from "./image-resize";

describe("planResize", () => {
  it("shrinks a 2400×1600 phone photo to 1600 px on the long edge", () => {
    const plan = planResize(2400, 1600, "image/jpeg", 1_900_000);
    expect(plan).toEqual({ resize: true, width: MAX_EDGE, height: 1067, type: "image/jpeg" });
  });

  it("handles portrait photos", () => {
    const plan = planResize(3024, 4032, "image/jpeg", 4_000_000);
    expect(plan.height).toBe(1600);
    expect(plan.width).toBe(1200);
  });

  it("leaves small images untouched", () => {
    expect(planResize(800, 800, "image/png", 200_000).resize).toBe(false);
  });

  it("re-encodes a heavy image even when its dimensions are fine", () => {
    const plan = planResize(1200, 1200, "image/jpeg", 3_000_000);
    expect(plan).toMatchObject({ resize: true, width: 1200, height: 1200 });
  });

  it("keeps PNG and WebP formats, everything else becomes JPEG", () => {
    expect(planResize(3000, 3000, "image/png", 5e6).type).toBe("image/png");
    expect(planResize(3000, 3000, "image/webp", 5e6).type).toBe("image/webp");
    expect(planResize(3000, 3000, "image/jpeg", 5e6).type).toBe("image/jpeg");
  });
});
