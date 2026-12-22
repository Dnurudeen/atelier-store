<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\Store;
use App\Services\SellerVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Admin review of a seller's identity documents. Every access to the raw data is audited. */
class AdminVerificationController extends Controller
{
    /** One-click verification report (free checks, plus the paid lookup when configured). */
    public function verify(Request $request, int $id, SellerVerificationService $service)
    {
        $store = Store::with('verification', 'user')->findOrFail($id);
        $data = $request->validate(['ocr_text' => ['nullable', 'string', 'max:20000']]);

        try {
            $report = $service->run($store, $request->user(), $data['ocr_text'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        AdminAction::record($request->user(), 'vendor.verification_checked', $store, ['verdict' => $report['verdict']]);

        return response()->json(['data' => $report]);
    }

    /** Show the full NIN/BVN (masked everywhere else). */
    public function reveal(Request $request, int $id)
    {
        $store = Store::with('verification')->findOrFail($id);
        abort_unless($store->verification, 404);
        AdminAction::record($request->user(), 'vendor.verification_revealed', $store);

        return response()->json(['data' => ['nin' => $store->verification->nin, 'bvn' => $store->verification->bvn]]);
    }

    /** Stream an uploaded document (ID or CAC certificate) from the private disk. */
    public function file(Request $request, int $id, string $kind)
    {
        $store = Store::with('verification')->findOrFail($id);
        $path = match ($kind) {
            'id' => $store->verification?->id_document_path,
            'cac' => $store->verification?->cac_document_path,
            default => null,
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        AdminAction::record($request->user(), 'vendor.verification_viewed', $store, ['document' => $kind]);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }
}
