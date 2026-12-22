<?php

namespace App\Services;

use App\Models\SellerVerification;
use App\Models\Store;
use App\Models\User;
use RuntimeException;

/**
 * The admin's one-click "Verify": gathers the records needed to judge a seller's documents.
 *
 * Free checks: Paystack account-name lookup, format checks, duplicate NIN/BVN/bank account.
 * Paid check (optional): Dojah NIN/BVN lookup, only when configured.
 * The ID photo itself is read with OCR in the admin's browser (see the admin vendor page).
 * The result assists the admin; it never approves a store by itself.
 */
class SellerVerificationService
{
    public function __construct(private PaystackService $paystack, private DojahService $dojah) {}

    /**
     * @param  string|null  $ocrText  text read from the ID photo in the admin's browser (Tesseract.js)
     */
    public function run(Store $store, User $admin, ?string $ocrText = null): array
    {
        $store->loadMissing('user', 'verification');
        $store->withPrivateDetails(false);
        $v = $store->verification;
        if (! $v) {
            throw new RuntimeException('This seller has not submitted documents yet.');
        }

        $checks = [
            'bank' => $this->bankCheck($store),
            'formats' => $this->formatCheck($v),
            'duplicates' => $this->duplicateCheck($store, $v),
            'identity' => $this->identityCheck($store, $v),
            'cac' => $this->cacCheck($v),
            'id_document' => $this->idDocumentCheck($store, $v, $ocrText),
        ];

        $statuses = array_column($checks, 'status');
        $verdict = in_array('fail', $statuses, true) ? 'needs_attention'
            : (in_array('warn', $statuses, true) ? 'review' : 'looks_good');

        $report = [
            'checks' => $checks,
            'verdict' => $verdict,
            'compare_names' => array_values(array_filter([$store->user?->name, $store->account_name, $checks['bank']['account_name'] ?? null])),
            'ran_at' => now()->toIso8601String(),
            'ran_by' => $admin->name,
        ];

        $v->forceFill(['verification_report' => $report, 'verified_by' => $admin->id, 'verified_at' => now()])->save();

        return $report;
    }

    /** Free: ask the bank (through Paystack) whose name the payout account is in. */
    private function bankCheck(Store $store): array
    {
        $base = ['key' => 'bank', 'label' => 'Payout bank account'];
        if (! $store->bank_name || ! $store->account_number) {
            return $base + ['status' => 'warn', 'detail' => 'The seller has not added a payout account yet.'];
        }
        if (! $this->paystack->isConfigured()) {
            return $base + ['status' => 'skipped', 'detail' => 'Not available: Paystack secret key is not set (demo mode).'];
        }

        try {
            $code = $this->paystack->bankCode($store->bank_name);
            if (! $code) {
                return $base + ['status' => 'warn', 'detail' => "Couldn't match \"{$store->bank_name}\" to a bank on Paystack. Check the bank name."];
            }
            $resolved = $this->paystack->resolveAccount($store->account_number, $code);
        } catch (RuntimeException $e) {
            return $base + ['status' => 'skipped', 'detail' => $e->getMessage()];
        }

        if (! $resolved) {
            return $base + ['status' => 'fail', 'detail' => 'The bank says this account number does not exist at '.$store->bank_name.'.'];
        }

        $score = max(self::nameScore($resolved['account_name'], $store->account_name), self::nameScore($resolved['account_name'], $store->user?->name));

        return $base + [
            'status' => $score >= 0.67 ? 'pass' : ($score >= 0.34 ? 'warn' : 'fail'),
            'detail' => $score >= 0.67
                ? 'The bank confirms the account is in a matching name.'
                : 'The name on the bank account doesn\'t clearly match the seller\'s name.',
            'account_name' => $resolved['account_name'],
            'score' => round($score, 2),
        ];
    }

    /**
     * Compare what the ID photo says with what the seller typed: the NIN on the slip (or the
     * NIN/BVN digits anywhere on the card) and the seller's name. Numbers are compared here on
     * the server so the admin page never needs the unmasked NIN/BVN.
     */
    private function idDocumentCheck(Store $store, SellerVerification $v, ?string $ocrText): array
    {
        $base = ['key' => 'id_document', 'label' => 'ID photo text ('.($v->id_document_label ?? 'ID').')'];
        $text = trim((string) $ocrText);
        if ($text === '') {
            return $base + ['status' => 'skipped', 'detail' => 'The ID photo could not be read automatically. Compare it by eye.'];
        }

        $digits = preg_replace('/(?<=\d)[\s-](?=\d)/', '', $text);
        preg_match_all('/\d{11}/', (string) $digits, $m);
        $numbers = array_values(array_unique($m[0]));
        $numberMatch = ($v->nin && in_array($v->nin, $numbers, true)) || ($v->bvn && in_array($v->bvn, $numbers, true));

        $names = array_filter([$store->user?->name, $store->account_name]);
        $nameScore = 0.0;
        foreach ($names as $name) {
            $nameScore = max($nameScore, self::coverage($name, $text));
        }

        $problems = [];
        if (! $numberMatch) {
            $problems[] = $numbers ? 'the 11-digit number on the ID doesn\'t match the NIN/BVN entered' : 'no NIN could be read on the ID';
        }
        if ($nameScore < 0.5) {
            $problems[] = 'the seller\'s name wasn\'t found on the ID';
        }

        $status = $numberMatch && $nameScore >= 0.5 ? 'pass'
            : ($v->id_document_type === 'nin_slip' && $numbers && ! $numberMatch ? 'fail' : 'warn');

        return $base + [
            'status' => $status,
            'detail' => $problems ? ucfirst(implode('; ', $problems)).'.' : 'The ID shows the same number and the seller\'s name.',
            'number_match' => $numberMatch,
            'numbers_found' => array_map(fn ($n) => SellerVerification::mask($n), $numbers),
            'name_score' => round($nameScore, 2),
        ];
    }

    /** Share of $name's words found in $text. */
    private static function coverage(string $name, string $text): float
    {
        $words = array_values(array_filter(preg_split('/[^a-z]+/', strtolower($name)) ?: [], fn ($w) => strlen($w) >= 2));
        if (! $words) {
            return 0.0;
        }
        $haystack = ' '.preg_replace('/[^a-z]+/', ' ', strtolower($text)).' ';

        return count(array_filter($words, fn ($w) => str_contains($haystack, ' '.$w.' '))) / count($words);
    }

    private function formatCheck(SellerVerification $v): array
    {
        $problems = [];
        foreach (['nin' => 'NIN', 'bvn' => 'BVN'] as $field => $label) {
            if ($v->{$field} && ! preg_match('/^\d{11}$/', (string) $v->{$field})) {
                $problems[] = "{$label} is not 11 digits";
            }
        }

        return [
            'key' => 'formats',
            'label' => 'Number formats',
            'status' => $problems ? 'fail' : 'pass',
            'detail' => $problems ? implode('; ', $problems).'.' : 'NIN/BVN are well-formed.',
        ];
    }

    /** Free: the same NIN, BVN or bank account must not belong to another store. */
    private function duplicateCheck(Store $store, SellerVerification $v): array
    {
        $found = [];
        foreach (['nin_hash' => 'NIN', 'bvn_hash' => 'BVN'] as $column => $label) {
            if ($v->{$column}) {
                $others = SellerVerification::with('store:id,name')
                    ->where($column, $v->{$column})
                    ->where('store_id', '!=', $store->id)
                    ->get();
                foreach ($others as $o) {
                    $found[] = "{$label} also used by {$o->store?->name}";
                }
            }
        }
        if ($store->account_number) {
            $stores = Store::query()->where('id', '!=', $store->id)->get(['id', 'name', 'account_number'])
                ->filter(fn ($s) => $s->account_number === $store->account_number);
            foreach ($stores as $s) {
                $found[] = "Bank account also used by {$s->name}";
            }
        }

        return [
            'key' => 'duplicates',
            'label' => 'Duplicate identity',
            'status' => $found ? 'fail' : 'pass',
            'detail' => $found ? implode('; ', $found).'.' : 'No other store uses this NIN, BVN or bank account.',
        ];
    }

    /** Paid and optional: the official record behind the NIN/BVN. */
    private function identityCheck(Store $store, SellerVerification $v): array
    {
        $base = ['key' => 'identity', 'label' => 'Official NIN/BVN record'];
        if (! $this->dojah->isConfigured()) {
            return $base + ['status' => 'skipped', 'detail' => 'Paid check not configured (add DOJAH_APP_ID and DOJAH_SECRET_KEY to enable). Compare the ID photo instead.'];
        }

        [$type, $number] = $v->nin ? ['nin', $v->nin] : ['bvn', $v->bvn];
        try {
            $record = $this->dojah->lookup($type, (string) $number);
        } catch (RuntimeException $e) {
            return $base + ['status' => 'skipped', 'detail' => $e->getMessage()];
        }
        if (! $record) {
            return $base + ['status' => 'fail', 'detail' => 'No record was found for this '.strtoupper($type).'.'];
        }

        $official = trim(implode(' ', array_filter([$record['first_name'], $record['middle_name'], $record['last_name']])));
        $score = max(self::nameScore($official, $store->user?->name), self::nameScore($official, $store->account_name));

        return $base + [
            'status' => $score >= 0.67 ? 'pass' : ($score >= 0.34 ? 'warn' : 'fail'),
            'detail' => 'Official '.strtoupper($type).' record found.',
            'record' => $record + ['full_name' => $official],
            'score' => round($score, 2),
        ];
    }

    private function cacCheck(SellerVerification $v): array
    {
        $base = ['key' => 'cac', 'label' => 'CAC registration', 'search_url' => 'https://search.cac.gov.ng/home'];
        if (! $v->cac_number) {
            return $base + ['status' => 'skipped', 'detail' => 'Not provided (optional).'];
        }
        $ok = (bool) preg_match('/^(RC|BN|IT)?\d{4,9}$/', $v->cac_number);

        return $base + [
            'status' => $ok ? ($v->cac_document_path ? 'pass' : 'warn') : 'fail',
            'detail' => ($ok ? "{$v->cac_number} looks valid." : "{$v->cac_number} is not a CAC number format.")
                .($v->cac_document_path ? ' Certificate uploaded.' : ' No certificate uploaded.')
                .' Confirm it on the free CAC public search.',
            'number' => $v->cac_number,
        ];
    }

    /** Share of the shorter name's words that appear in the other name (order-insensitive). */
    public static function nameScore(?string $a, ?string $b): float
    {
        $tokens = fn (?string $s) => array_values(array_unique(array_filter(
            preg_split('/[^a-z]+/', strtolower((string) $s)) ?: [],
            fn ($t) => strlen($t) >= 2 && ! in_array($t, ['and', 'the', 'ltd', 'limited', 'enterprise', 'enterprises', 'ventures', 'nig', 'nigeria', 'global', 'stores', 'store'], true)
        )));
        $x = $tokens($a);
        $y = $tokens($b);
        if (! $x || ! $y) {
            return 0.0;
        }

        return count(array_intersect($x, $y)) / min(count($x), count($y));
    }
}
