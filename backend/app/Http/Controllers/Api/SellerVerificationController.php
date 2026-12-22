<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InboxNotification;
use App\Models\SellerVerification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Seller identity documents ("customer documentation"): NIN or BVN, a government ID photo
 * and an optional CAC registration. The admin reviews them before approving the store.
 */
class SellerVerificationController extends Controller
{
    public function show(Request $request)
    {
        $store = $request->user()->store;

        return response()->json([
            'data' => $store->verification,
            'store_status' => $store->status,
            'id_types' => SellerVerification::ID_TYPE_LABELS,
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $store = $user->store;
        $existing = $store->verification;

        if ($existing && $existing->status === 'approved') {
            throw ValidationException::withMessages(['status' => ['Your documents are already verified. Contact support to change them.']]);
        }

        $data = $request->validate([
            'nin' => ['nullable', 'required_without:bvn', 'digits:11'],
            'bvn' => ['nullable', 'required_without:nin', 'digits:11'],
            'id_document_type' => ['required', 'in:'.implode(',', SellerVerification::ID_TYPES)],
            'id_document_path' => ['required', 'string', 'max:500'],
            'cac_number' => ['nullable', 'string', 'max:40', 'regex:/^(RC|BN|IT)?\s*-?\s*\d{4,9}$/i'],
            'cac_document_path' => ['nullable', 'string', 'max:500'],
        ], [
            'nin.required_without' => 'Enter your NIN or your BVN.',
            'bvn.required_without' => 'Enter your NIN or your BVN.',
            'nin.digits' => 'A NIN has 11 digits.',
            'bvn.digits' => 'A BVN has 11 digits.',
            'id_document_path.required' => 'Upload a photo of your ID.',
            'cac_number.regex' => 'Enter the CAC number as shown on your certificate, e.g. RC1234567 or BN1234567.',
        ]);

        foreach (['id_document_path', 'cac_document_path'] as $field) {
            if (! empty($data[$field]) && ! $this->ownsFile($user, $data[$field])) {
                throw ValidationException::withMessages([$field => ['Upload the document again.']]);
            }
        }

        $verification = SellerVerification::updateOrCreate(['store_id' => $store->id], [
            'nin' => $data['nin'] ?? null,
            'bvn' => $data['bvn'] ?? null,
            'nin_hash' => SellerVerification::fingerprint($data['nin'] ?? null),
            'bvn_hash' => SellerVerification::fingerprint($data['bvn'] ?? null),
            'id_document_type' => $data['id_document_type'],
            'id_document_path' => $data['id_document_path'],
            'cac_number' => isset($data['cac_number']) ? strtoupper(preg_replace('/[\s-]/', '', $data['cac_number'])) : null,
            'cac_document_path' => $data['cac_document_path'] ?? null,
            'status' => 'submitted',
            'rejection_reason' => null,
            'submitted_at' => now(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'verification_report' => null,
            'verified_by' => null,
            'verified_at' => null,
        ]);

        // A rejected application goes back into the review queue once documents are resubmitted.
        if ($store->status === 'rejected') {
            $store->update(['status' => 'pending']);
        }

        User::where('role', 'admin')->pluck('id')->each(fn ($id) => InboxNotification::notify(
            $id, 'store', 'Seller documents to review', "{$store->name} submitted verification documents.", '/admin/vendors/'.$store->id
        ));

        return response()->json(['data' => $verification->fresh(), 'message' => 'Documents submitted. We will review them within 2 business days.']);
    }

    /** Let the seller preview what they uploaded. */
    public function file(Request $request, string $kind)
    {
        $verification = $request->user()->store->verification;
        $path = match ($kind) {
            'id' => $verification?->id_document_path,
            'cac' => $verification?->cac_document_path,
            default => null,
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    /** A document path is only accepted if this user uploaded it (see UploadController). */
    private function ownsFile(User $user, string $path): bool
    {
        return str_starts_with($path, 'verifications/'.$user->id.'/')
            && ! str_contains($path, '..')
            && Storage::disk('local')->exists($path);
    }
}
