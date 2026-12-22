<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PaystackService
{
    private string $secret;
    private string $base = 'https://api.paystack.co';

    public function __construct()
    {
        $this->secret = (string) config('services.paystack.secret', env('PAYSTACK_SECRET_KEY', ''));
    }

    public function isConfigured(): bool
    {
        return $this->secret !== '';
    }

    /** Demo payments are only allowed off-production AND when explicitly enabled. */
    public function allowDemo(): bool
    {
        return ! app()->environment('production') && (bool) config('services.paystack.demo', false);
    }

    /** True when payments are being simulated (no secret key, demo enabled). */
    public function isDemo(): bool
    {
        return ! $this->isConfigured() && $this->allowDemo();
    }

    public function initializeTransaction(array $payload): array
    {
        if (! $this->secret) {
            if (! $this->allowDemo()) {
                throw new RuntimeException('Paystack is not configured.');
            }

            return [
                'status' => true,
                'demo' => true,
                'message' => 'Paystack not configured. Demo mode.',
                'data' => [
                    'authorization_url' => ($payload['callback_url'] ?? '/checkout/success').'?reference='.$payload['reference'].'&demo=1',
                    'access_code' => 'demo_access',
                    'reference' => $payload['reference'],
                ],
            ];
        }

        $response = Http::withToken($this->secret)
            ->post($this->base.'/transaction/initialize', array_filter($payload));

        if (! $response->successful()) {
            Log::warning('Paystack init failed', ['body' => $response->json()]);

            if (! $this->allowDemo()) {
                throw new RuntimeException('Paystack initialization failed.');
            }

            return [
                'status' => false,
                'demo' => true,
                'message' => 'Paystack init failed. Falling back to demo.',
                'data' => [
                    'authorization_url' => ($payload['callback_url'] ?? '/checkout/success').'?reference='.$payload['reference'].'&demo=1',
                    'access_code' => 'demo_access',
                    'reference' => $payload['reference'],
                ],
            ];
        }

        return $response->json();
    }

    public function verifyTransaction(string $reference): array
    {
        if (! $this->secret) {
            if (! $this->allowDemo()) {
                throw new RuntimeException('Paystack is not configured.');
            }

            return [
                'status' => true,
                'demo' => true,
                'data' => ['status' => 'success', 'reference' => $reference],
            ];
        }

        $response = Http::withToken($this->secret)
            ->get($this->base.'/transaction/verify/'.rawurlencode($reference));

        if (! $response->successful() && $response->status() >= 500) {
            throw new RuntimeException('Could not reach Paystack. Please try again.');
        }

        return (array) $response->json();
    }

    public function createSubaccount(array $payload): array
    {
        if (! $this->secret) {
            return [
                'status' => true,
                'demo' => true,
                'data' => [
                    'subaccount_code' => 'ACCT_demo_'.substr(md5(json_encode($payload)), 0, 8),
                ],
            ];
        }

        $response = Http::withToken($this->secret)
            ->post($this->base.'/subaccount', $payload);

        return $response->json();
    }

    /**
     * Nigerian banks with their Paystack codes (free endpoint), cached for a day.
     *
     * @return array<int, array{name: string, code: string}>
     */
    public function banks(): array
    {
        if (! $this->secret) {
            return [];
        }

        return Cache::remember('paystack.banks.ng', now()->addDay(), function () {
            $response = Http::withToken($this->secret)->timeout(15)->get($this->base.'/bank', ['country' => 'nigeria', 'perPage' => 300]);
            if (! $response->successful()) {
                throw new RuntimeException('Could not load the bank list from Paystack.');
            }

            return collect($response->json('data', []))
                ->map(fn ($b) => ['name' => (string) ($b['name'] ?? ''), 'code' => (string) ($b['code'] ?? '')])
                ->filter(fn ($b) => $b['name'] !== '' && $b['code'] !== '')
                ->values()
                ->all();
        });
    }

    /** Match a bank name as sellers type/select it to a Paystack bank code. */
    public function bankCode(?string $bank): ?string
    {
        $bank = trim((string) $bank);
        if ($bank === '') {
            return null;
        }
        if (preg_match('/^\d{3,6}$/', $bank)) {
            return $bank; // already a code
        }

        $norm = fn (string $v) => trim(preg_replace('/\b(plc|limited|ltd|of|nigeria|bank|mfb|microfinance)\b/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', strtolower($v))));
        $aliases = [];
        if (preg_match('/\(([^)]+)\)/', $bank, $m)) {
            $aliases[] = $norm($m[1]);
        }
        $target = $norm(preg_replace('/\([^)]*\)/', '', $bank));
        $banks = $this->banks();

        foreach ($banks as $b) {
            if ($norm($b['name']) === $target) {
                return $b['code'];
            }
        }
        foreach ($banks as $b) {
            $name = $norm($b['name']);
            foreach (array_filter([$target, ...$aliases]) as $needle) {
                if ($needle !== '' && (str_contains($name, $needle) || ($name !== '' && str_contains($needle, $name)))) {
                    return $b['code'];
                }
            }
        }

        return null;
    }

    /**
     * Free "Resolve Account Number": the name the bank holds for this account.
     *
     * @return array{account_name: string, account_number: string}|null  null when the account doesn't exist
     */
    public function resolveAccount(string $accountNumber, string $bankCode): ?array
    {
        if (! $this->secret) {
            throw new RuntimeException('Paystack is not configured.');
        }

        $response = Http::withToken($this->secret)->timeout(15)
            ->get($this->base.'/bank/resolve', ['account_number' => $accountNumber, 'bank_code' => $bankCode]);

        if ($response->status() >= 500) {
            throw new RuntimeException('Paystack did not respond. Try again shortly.');
        }
        if (! $response->successful() || ! $response->json('status')) {
            return null;
        }

        return [
            'account_name' => (string) $response->json('data.account_name'),
            'account_number' => (string) $response->json('data.account_number'),
        ];
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        if (! $this->secret) {
            // Never accept unsigned webhooks in production.
            return $this->allowDemo();
        }

        $signature = $request->header('x-paystack-signature');
        $computed = hash_hmac('sha512', $request->getContent(), $this->secret);

        return hash_equals($computed, (string) $signature);
    }
}
