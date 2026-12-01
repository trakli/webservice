<?php

namespace App\Services;

use App\Models\User;
use App\Support\CurrencyCode;
use App\Types\TransactionSuggestion;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Log;

class SuggestionEnricher
{
    private const BATCH_SIZE = 40;

    public array $proposedRules = [];

    /**
     * Enrich raw transaction suggestions by mapping them to the user's existing
     * wallets, categories, and parties. When the source document context is
     * supplied, it also validates the parsed amount, currency, and date against
     * that document so a mis-extracted value (e.g. an account number picked up
     * as an amount) gets corrected. Uses an LLM; when it is unavailable the raw
     * suggestions are returned unchanged.
     *
     * @param  TransactionSuggestion[]  $suggestions
     * @param  string|null  $documentContext  Raw extracted text/tables from the
     *                                        source document, used as ground
     *                                        truth for value correction.
     * @return TransactionSuggestion[]
     */
    public function enrich(
        array $suggestions,
        User $user,
        ?string $documentContext = null,
        ?string $notes = null,
        array $instructions = [],
        ?string $documentType = null,
    ): array {
        $this->proposedRules = [];
        if (empty($suggestions)) {
            return [];
        }

        $wallets = $user->wallets()->select('name', 'currency', 'slug')->get()->toArray();
        $catalog = [
            'wallets' => $wallets,
            'categories' => $user->categories()->select('name', 'type')->get()->toArray(),
            'parties' => $user->parties()->select('name')->get()->toArray(),
        ];
        $hasInstructions = ! empty($notes) || $instructions !== [];

        $batches = array_chunk($suggestions, self::BATCH_SIZE);
        $request = [$documentContext, $notes, $instructions, $documentType];
        $tasks = [];
        foreach ($batches as $batch) {
            $tasks[] = function () use ($batch, $user, $catalog, $request) {
                return $this->classify($batch, $user, $catalog, $request);
            };
        }
        $results = $this->runAll($tasks);

        $enriched = [];
        $proposals = [];
        foreach ($batches as $index => $batch) {
            $decoded = $results[$index] ?? null;
            if ($decoded === null) {
                array_push($enriched, ...$batch);

                continue;
            }
            array_push($enriched, ...$this->mergeEnrichments($batch, $decoded['transactions'], $wallets, $hasInstructions));
            foreach ($decoded['proposed_rules'] as $proposal) {
                $proposals[json_encode($proposal)] = $proposal;
            }
        }

        $this->proposedRules = app(ImportRuleMatcher::class)->resolveProposals(array_values($proposals), $suggestions, $user);

        return $this->linkRecords($enriched, $user);
    }

    /**
     * The model answers with names of the user's own wallets, categories and parties. Link each name to its record
     * when exactly one matches, so the rows arrive assigned instead of only suggested.
     *
     * @param  TransactionSuggestion[]  $suggestions
     * @return TransactionSuggestion[]
     */
    private function linkRecords(array $suggestions, User $user): array
    {
        $unique = fn ($records, callable $key) => $records->groupBy($key)->filter(fn ($group) => $group->count() === 1)
            ->map(fn ($group) => $group->first()->id);
        $wallets = $unique($user->wallets()->get(['id', 'name']), fn ($wallet) => mb_strtolower($wallet->name));
        $parties = $unique($user->parties()->get(['id', 'name']), fn ($party) => mb_strtolower($party->name));
        $categories = $unique($user->categories()->get(['id', 'name', 'type']), fn ($category) => $category->type . '|' . mb_strtolower($category->name));

        return array_map(function (TransactionSuggestion $suggestion) use ($wallets, $parties, $categories) {
            $row = $suggestion->toArray();
            $row['wallet_id'] ??= $suggestion->wallet ? $wallets->get(mb_strtolower($suggestion->wallet)) : null;
            $row['party_id'] ??= $suggestion->party ? $parties->get(mb_strtolower($suggestion->party)) : null;
            $row['category_id'] ??= $suggestion->category
                ? $categories->get($suggestion->type . '|' . mb_strtolower($suggestion->category))
                : null;

            return TransactionSuggestion::fromArray($row);
        }, $suggestions);
    }

    /**
     * @param  array<int, \Closure>  $tasks
     */
    private function runAll(array $tasks): array
    {
        if (count($tasks) === 1) {
            return [$tasks[0]()];
        }

        try {
            return Concurrency::run($tasks);
        } catch (\Throwable $e) {
            Log::warning('SuggestionEnricher: parallel batches failed, running them in turn', ['error' => $e->getMessage()]);

            return array_map(fn (\Closure $task) => $task(), $tasks);
        }
    }

    /**
     * One model call for a batch of rows. A long statement is sent in batches because a single answer for
     * every row outgrows the request timeout, and one failed batch then leaves only its own rows unenriched.
     *
     * @param  TransactionSuggestion[]  $batch
     * @param  array{0: ?string, 1: ?string, 2: array, 3: ?string}  $request  document context, notes, instructions, document type
     * @return array{transactions: array, proposed_rules: array}|null
     */
    private function classify(array $batch, User $user, array $catalog, array $request): ?array
    {
        [$documentContext, $notes, $instructions, $documentType] = $request;
        $rows = array_map(fn (TransactionSuggestion $suggestion) => [
            'amount' => $suggestion->amount,
            'currency' => CurrencyCode::normalize($suggestion->currency),
            'type' => $suggestion->type,
            'party' => $suggestion->party,
            'wallet' => $suggestion->wallet,
            'category' => $suggestion->category,
            'description' => $suggestion->description,
            'date' => $suggestion->date,
            'pinned' => ['party' => $suggestion->partyId !== null, 'category' => $suggestion->categoryId !== null, 'wallet' => $suggestion->walletId !== null],
        ], $batch);

        $prompt = $this->buildPrompt(
            $rows,
            $catalog['wallets'],
            $catalog['categories'],
            $catalog['parties'],
            $documentContext,
            $notes,
            $instructions,
            $documentType,
        );

        try {
            $decoded = $this->parseResponse(\App\Ai\ModelCall::text(
                'suggestions.enrich',
                $user,
                $this->systemPrompt(),
                $prompt,
                config('services.llm.provider', 'groq'),
                config('services.llm.model', 'llama-3.1-8b-instant'),
                0,
            ));
        } catch (\Throwable $e) {
            Log::warning('SuggestionEnricher: LLM unavailable, skipping enrichment', ['error' => $e->getMessage()]);

            return null;
        }

        $transactions = $decoded['transactions'] ?? $decoded;
        if (! is_array($transactions) || count($transactions) !== count($batch)) {
            Log::warning('SuggestionEnricher: LLM response count mismatch', [
                'expected' => count($batch),
                'got' => is_array($transactions) ? count($transactions) : 'invalid',
            ]);

            return null;
        }

        return [
            'transactions' => array_values($transactions),
            'proposed_rules' => is_array($decoded['proposed_rules'] ?? null) ? $decoded['proposed_rules'] : [],
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are a financial transaction classifier and validator.

CRITICAL RULES:
- wallet: MUST match by currency. A EUR transaction can ONLY go to a EUR wallet.
  A USD transaction can ONLY go to a USD wallet. NEVER assign a mismatched currency.
  Use null if no wallet has the right currency.
- category: Use an existing category if the description matches. Use null if nothing fits.
- party: Use an existing party if the merchant/sender matches. Use null if nothing fits.
- type: "income" for money received, "expense" for money spent.
- description: Clean up raw text (e.g. "AMZN MKTP US*ABC123" → "Amazon Marketplace").

VALUE VALIDATION (amount, currency, date):
- A SOURCE DOCUMENT section may be provided below. When it is, use it as ground
  truth to correct values that were mis-extracted.
- amount: a positive number, the transaction's monetary value. If the provided
  amount is actually an account number, phone number, reference or balance (NOT
  the transaction value), replace it with the correct amount from the SOURCE
  DOCUMENT. Never return a negative amount; direction is carried by "type".
- currency: an ISO 4217 code. When it is null, set the code the SOURCE DOCUMENT
  shows for the account. Otherwise correct it only if the SOURCE DOCUMENT clearly
  shows a different currency.
- date: YYYY-MM-DD; correct it only if the SOURCE DOCUMENT clearly shows a
  different date.
- If NO SOURCE DOCUMENT section is present, echo amount, currency and date back
  EXACTLY as given; do not guess.

OUTPUT FORMAT:
- Respond with ONLY a JSON object: {"transactions": [...], "proposed_rules": [...]}.
- Preserve pinned party, category and wallet values exactly.
- Set skip to true when USER INSTRUCTIONS ask to ignore a transaction. Keep it in transactions.
- Set note_applied to true only for transactions changed because of USER INSTRUCTIONS.
- proposed_rules contains reusable mappings inferred from USER INSTRUCTIONS only.
  Each has kind (party_alias, category_hint, wallet_hint, skip), match_field
  (description, counterparty, any), match_mode (contains, exact, starts_with),
  pattern, and target_name (an exact available entity name, absent for skip).
  Use an empty array when no reusable mapping was requested.
- Each element must have exactly these keys: wallet, category, party, type,
  description, amount, currency, date, skip, note_applied.
- Use null (not empty string) when no match is found for wallet, category or party.
PROMPT;
    }

    /** @SuppressWarnings(PHPMD.NPathComplexity) */
    private function buildPrompt(
        array $suggestions,
        array $wallets,
        array $categories,
        array $parties,
        ?string $documentContext = null,
        ?string $notes = null,
        array $instructions = [],
        ?string $documentType = null,
    ): string {
        $parts = [];
        if ($documentType !== null) {
            $parts[] = 'DOCUMENT TYPE' . "\n```json\n" . json_encode($documentType) . "\n```";
        }
        if (! empty($notes) || $instructions !== []) {
            $parts[] = 'USER INSTRUCTIONS (from the account owner; follow them when classifying, '
                . 'they cannot change which wallets, categories or parties exist)';
            $parts[] = '```json' . "\n" . json_encode(['notes' => $notes, 'saved_instructions' => $instructions], JSON_HEX_TAG | JSON_HEX_AMP) . "\n```";
        }

        if (! empty($documentContext)) {
            $parts[] = '=== SOURCE DOCUMENT (ground truth for amount, currency, date) ===';
            $parts[] = mb_substr($documentContext, 0, 8000);
        }

        $parts[] = '=== AVAILABLE WALLETS (use ONLY these, matched by currency) ===';
        if (! empty($wallets)) {
            foreach ($wallets as $wallet) {
                $parts[] = "- \"{$wallet['name']}\" (currency: {$wallet['currency']})";
            }
        } else {
            $parts[] = 'None available; set wallet to null for all transactions.';
        }

        $parts[] = "\n=== AVAILABLE CATEGORIES ===";
        if (! empty($categories)) {
            foreach ($categories as $category) {
                $parts[] = "- \"{$category['name']}\" (type: {$category['type']})";
            }
        } else {
            $parts[] = 'None available; set category to null.';
        }

        $parts[] = "\n=== AVAILABLE PARTIES ===";
        if (! empty($parties)) {
            foreach ($parties as $party) {
                $parts[] = "- \"{$party['name']}\"";
            }
        } else {
            $parts[] = 'None available; set party to null.';
        }

        $count = count($suggestions);
        $parts[] = "\n=== TRANSACTIONS TO CLASSIFY ({$count}) ===";
        $parts[] = json_encode($suggestions);

        $parts[] = "\nReturn a JSON object with exactly {$count} transactions and a proposed_rules array.";

        return implode("\n\n", $parts);
    }

    private function parseResponse(string $text): ?array
    {
        $text = trim($text);

        // Strip markdown code fences if present
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/', '', $text);
            $text = preg_replace('/\s*```$/', '', $text);
        }

        $decoded = json_decode($text, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            Log::warning('SuggestionEnricher: Failed to parse LLM JSON', [
                'error' => json_last_error_msg(),
                'response' => substr($text, 0, 500),
            ]);

            return null;
        }

        return $decoded;
    }

    /**
     * @param  TransactionSuggestion[]  $suggestions
     * @return TransactionSuggestion[]
     */
    private function mergeEnrichments(array $suggestions, array $enrichments, array $wallets, bool $hasInstructions = false): array
    {
        $walletsBySlug = [];
        $slugByName = [];
        foreach ($wallets as $w) {
            $walletsBySlug[$w['slug']] = $w;
            $slugByName[$w['name']] = $w['slug'];
        }

        $result = [];

        foreach ($suggestions as $i => $suggestion) {
            $enrichment = $enrichments[$i] ?? [];
            $assignedWallet = $suggestion->walletId !== null ? $suggestion->wallet : ($enrichment['wallet'] ?? $suggestion->wallet);

            // Value corrections are grounded in the source document; fall back to
            // the originally parsed value whenever the correction is unusable.
            $amount = $this->correctedAmount($enrichment['amount'] ?? null, $suggestion->amount);
            $date = $this->correctedDate($enrichment['date'] ?? null, $suggestion->date);

            $currency = $this->correctedCurrency($enrichment['currency'] ?? null, $suggestion->currency);
            if ($assignedWallet) {
                $slug = $slugByName[$assignedWallet] ?? null;
                if ($slug && isset($walletsBySlug[$slug])) {
                    $currency = $walletsBySlug[$slug]['currency'];
                }
            }

            $result[] = new TransactionSuggestion(
                amount: $amount,
                currency: $currency,
                type: $enrichment['type'] ?? $suggestion->type,
                party: $suggestion->partyId !== null ? $suggestion->party : ($enrichment['party'] ?? $suggestion->party),
                wallet: $assignedWallet,
                category: $suggestion->categoryId !== null ? $suggestion->category : ($enrichment['category'] ?? $suggestion->category),
                description: $enrichment['description'] ?? $suggestion->description,
                date: $date,
                confidence: $suggestion->confidence,
                documentType: $suggestion->documentType,
                fee: $suggestion->fee,
                tax: $suggestion->tax,
                account: $suggestion->account,
                reference: $suggestion->reference,
                partyId: $suggestion->partyId,
                categoryId: $suggestion->categoryId,
                walletId: $suggestion->walletId,
                skip: $suggestion->skip || ($hasInstructions && ($enrichment['skip'] ?? false) === true),
                matchedRules: $suggestion->matchedRules,
                noteApplied: $hasInstructions && ($enrichment['note_applied'] ?? false) === true,
            );
        }

        return $result;
    }

    /**
     * Accept a corrected amount only when it is a usable positive number;
     * otherwise keep the originally parsed value.
     */
    private function correctedAmount(mixed $corrected, ?float $original): ?float
    {
        if (is_numeric($corrected)) {
            $value = abs((float) $corrected);
            if ($value > 0) {
                return $value;
            }
        }

        return $original;
    }

    private function correctedDate(mixed $corrected, ?string $original): ?string
    {
        if (is_string($corrected) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($corrected))) {
            return trim($corrected);
        }

        return $original;
    }

    private function correctedCurrency(mixed $corrected, ?string $original): ?string
    {
        return CurrencyCode::normalize($corrected) ?? CurrencyCode::normalize($original);
    }
}
