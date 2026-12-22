<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Optional paid identity lookup (NIN / BVN) through Dojah.
 *
 * Off unless DOJAH_APP_ID and DOJAH_SECRET_KEY are set, so it never costs anything by
 * default. Use DOJAH_BASE_URL=https://sandbox.dojah.io with sandbox keys to try it free
 * (test NIN 70123456789, test BVN 22222222222).
 *
 * NIN uses GET /api/v1/kyc/nin. Dojah no longer sells the full BVN lookup to new direct
 * API customers, so a BVN-only seller may get an error here; the report then says so.
 */
class DojahService
{
    public function isConfigured(): bool
    {
        return (string) config('services.dojah.app_id') !== '' && (string) config('services.dojah.secret') !== '';
    }

    /**
     * @param  'nin'|'bvn'  $type
     * @return array{first_name: ?string, middle_name: ?string, last_name: ?string, date_of_birth: ?string, phone: ?string, photo: ?string}|null
     */
    public function lookup(string $type, string $number): ?array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Dojah is not configured.');
        }

        $path = $type === 'bvn' ? '/api/v1/kyc/bvn/full' : '/api/v1/kyc/nin';
        $response = Http::withHeaders([
            'AppId' => (string) config('services.dojah.app_id'),
            'Authorization' => (string) config('services.dojah.secret'),
        ])->timeout(20)->get(rtrim((string) config('services.dojah.base_url', 'https://api.dojah.io'), '/').$path, [$type => $number]);

        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new RuntimeException('The identity service returned an error ('.$response->status().').');
        }

        $e = (array) $response->json('entity', []);
        if ($e === []) {
            return null;
        }

        $photo = $e['photo'] ?? $e['image'] ?? null;

        return [
            'first_name' => $e['first_name'] ?? $e['firstname'] ?? null,
            'middle_name' => $e['middle_name'] ?? $e['middlename'] ?? null,
            'last_name' => $e['last_name'] ?? $e['surname'] ?? $e['lastname'] ?? null,
            'date_of_birth' => $e['date_of_birth'] ?? $e['birthdate'] ?? null,
            'phone' => $e['phone_number'] ?? $e['phone_number1'] ?? $e['telephoneno'] ?? null,
            // Base64 portrait, rendered as a data URL by the admin page.
            'photo' => is_string($photo) && $photo !== '' ? (str_starts_with($photo, 'data:') ? $photo : 'data:image/jpeg;base64,'.$photo) : null,
        ];
    }
}
