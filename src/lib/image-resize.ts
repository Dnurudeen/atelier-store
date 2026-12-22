/**
 * Shrink phone photos in the browser before uploading.
 *
 * Production PHP servers often reject uploads over 2 MB ("The file failed to upload"),
 * and a 12-megapixel phone photo is 3–6 MB. Resizing to the size the site actually
 * displays (1600 px on the longest edge) makes uploads small and fast everywhere.
 */

export const MAX_EDGE = 1600;
/** Files at or under this size, and already small enough, are sent untouched. */
export const SMALL_FILE_BYTES = 900 * 1024;

export type ResizePlan = { resize: boolean; width: number; height: number; type: "image/jpeg" | "image/png" | "image/webp" };

/** Decide whether and how to resize an image. Pure, so it can be unit tested. */
export function planResize(width: number, height: number, type: string, bytes: number, maxEdge = MAX_EDGE): ResizePlan {
  const scale = Math.min(1, maxEdge / Math.max(width, height, 1));
  const outType = type === "image/png" ? "image/png" : type === "image/webp" ? "image/webp" : "image/jpeg";
  const resize = scale < 1 || bytes > SMALL_FILE_BYTES;
  return { resize, width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)), type: outType };
}

function renameFor(name: string, type: string) {
  const ext = type === "image/png" ? "png" : type === "image/webp" ? "webp" : "jpg";
  return name.replace(/\.[^.]+$/, "") + "." + ext;
}

/**
 * Returns a resized copy of the image, or the original file when it is already small,
 * not an image we can decode, or when anything goes wrong (the server still validates).
 */
export async function downscaleImage(file: File): Promise<File> {
  if (typeof window === "undefined" || typeof createImageBitmap !== "function") return file;
  try {
    const bitmap = await createImageBitmap(file, { imageOrientation: "from-image" });
    const plan = planResize(bitmap.width, bitmap.height, file.type, file.size);
    if (!plan.resize) {
      bitmap.close();
      return file;
    }
    const canvas = document.createElement("canvas");
    canvas.width = plan.width;
    canvas.height = plan.height;
    const ctx = canvas.getContext("2d");
    if (!ctx) return file;
    if (plan.type === "image/jpeg") {
      // JPEG has no transparency: paint white behind any transparent pixels.
      ctx.fillStyle = "#ffffff";
      ctx.fillRect(0, 0, plan.width, plan.height);
    }
    ctx.imageSmoothingQuality = "high";
    ctx.drawImage(bitmap, 0, 0, plan.width, plan.height);
    bitmap.close();
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, plan.type, 0.85));
    if (!blob || blob.size >= file.size) return file;
    return new File([blob], renameFor(file.name, plan.type), { type: plan.type, lastModified: Date.now() });
  } catch {
    return file;
  }
}
