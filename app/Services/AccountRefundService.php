<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\InvoiceType;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AccountRefundService
{
    /**
     * Money paid for the account, returned on refund. ClientCost is the
     * wholesale price an owner paid for a client-portal sale.
     */
    protected const BUYER_TYPES = [
        TransactionType::Purchase,
        TransactionType::Renewal,
        TransactionType::ClientCost,
    ];

    /**
     * Money earned from the sale, clawed back on refund. ClientRetail is what
     * the owner received from their client in a portal sale.
     */
    protected const EARNER_TYPES = [
        TransactionType::Margin,
        TransactionType::Revenue,
        TransactionType::Commission,
        TransactionType::ClientRetail,
    ];

    protected const DESC_BUYER_RETURNED = 'Account refund — buyer charge returned';

    protected const DESC_COMMISSION_REVERSED = 'Account refund — agent commission reversed';

    protected const DESC_REVENUE_REVERSED = 'Account refund — admin revenue reversed';

    protected const DESC_BUYER_RECHARGED = 'Account reactivation — buyer refund clawed back';

    protected const DESC_COMMISSION_RESTORED = 'Account reactivation — agent commission restored';

    protected const DESC_REVENUE_RESTORED = 'Account reactivation — admin revenue restored';

    public function __construct(
        protected WalletService $walletService,
        protected AccountService $accountService,
        protected ActivityLogService $activityLogService,
        protected AgentFinancialPlanService $financialPlanService,
    ) {}

    /**
     * @return array{
     *     refund_amount: string,
     *     owner_refund_amount: string,
     *     used_amount: string,
     *     days_used: float,
     *     total_days: float,
     *     owner: User
     * }
     */
    public function refund(Account $account, User $performedBy): array
    {
        if ($account->refunded_at !== null) {
            throw new \InvalidArgumentException(__('accounts.already_refunded'));
        }

        $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

        $owner = $account->ownerSeller;

        if ($owner === null) {
            throw new \InvalidArgumentException(__('accounts.refund_owner_missing'));
        }

        $invoice = Invoice::query()
            ->where('account_id', $account->id)
            ->whereIn('type', [InvoiceType::NewAccount, InvoiceType::Renewal])
            ->orderByDesc('issued_at')
            ->first();

        if ($invoice === null) {
            // An account imported from a server (Sanaei, MikroTik, Pasarguard) was
            // never bought through the panel, so it has no invoice and no money to
            // give back. Refusing outright left the admin unable to close it; it is
            // now refunded with nothing returned, and reactivate() undoes it.
            if (! $this->hasPurchaseLedger((int) $account->id)) {
                return $this->refundWithoutPayment($account, $performedBy, $owner);
            }

            throw new \InvalidArgumentException(__('accounts.no_invoice_for_refund'));
        }

        $price = money_string($invoice->total);

        if (bccomp($price, '0', 2) <= 0) {
            // A zero invoice means the current period was given away (an imported
            // account renewed or adjusted for free), so there is no money to
            // return; refusing left the admin unable to close the account at all.
            return $this->refundWithoutPayment($account, $performedBy, $owner);
        }

        $duration = $account->packageDuration;

        if ($duration === null) {
            throw new \InvalidArgumentException(__('packages.duration_not_available'));
        }

        $totalHours = $duration->tier->durationHours();
        $hoursUsed = 0.0;

        if ($totalHours === null) {
            if ($account->isUnlimited() || $account->data_limit_bytes === null || $account->data_limit_bytes <= 0) {
                throw new \InvalidArgumentException(__('accounts.nothing_to_refund'));
            }

            $usedRatio = bcdiv((string) max(0, $account->data_used_bytes), (string) $account->data_limit_bytes, 4);
            $usedAmount = bcmul($price, $usedRatio, 2);
            $refundAmount = bcsub($price, $usedAmount, 2);
            $totalHours = 0;
        } else {
            $totalHours = max(1, $totalHours);
            // Refund the UNUSED portion of the CURRENT paid period. Remaining time is
            // derived from expiry_at (which already reflects renewals), capped at the
            // period length. Measuring elapsed time from created_at is wrong for a
            // renewed account: time since the original purchase can exceed the renewed
            // duration, so the account looks "fully used" even with days remaining.
            if ($account->waitsForFirstUse()) {
                // The period has not started yet: no time is used.
                $hoursRemaining = (float) $totalHours;
            } elseif ($account->expiry_at !== null) {
                $hoursRemaining = (float) min($totalHours, max(0.0, now()->diffInMinutes($account->expiry_at, false) / 60));
            } else {
                $startedAt = $account->created_at ?? now();
                $hoursRemaining = (float) max(0.0, $totalHours - min($totalHours, max(0, $startedAt->diffInMinutes(now()) / 60)));
            }
            $hoursUsed = (float) max(0.0, $totalHours - $hoursRemaining);
            $usedRatio = bcdiv(number_format($hoursUsed, 4, '.', ''), (string) $totalHours, 4);

            // Panels that sell by volume can refund on the remaining volume alone,
            // so the amount matches what the customer sees left on the account.
            if (Setting::getValue('refund_by_volume_only') === '1' && ! $account->isUnlimited() && $account->data_limit_bytes !== null && $account->data_limit_bytes > 0) {
                $usedRatio = '0';
            }

            // The customer bought time AND volume: whichever is used up more is
            // what has been consumed. A 1GB account spent in a day with 29 days
            // left used the whole purchase, not a thirtieth of it.
            if (! $account->isUnlimited() && $account->data_limit_bytes !== null && $account->data_limit_bytes > 0) {
                $volumeRatio = bcdiv((string) min(max(0, (int) $account->data_used_bytes), (int) $account->data_limit_bytes), (string) $account->data_limit_bytes, 4);

                if (bccomp($volumeRatio, $usedRatio, 4) > 0) {
                    $usedRatio = $volumeRatio;
                }
            }

            $usedAmount = bcmul($price, $usedRatio, 2);
            $refundAmount = bcsub($price, $usedAmount, 2);
        }

        if (bccomp($refundAmount, '0', 2) <= 0) {
            throw new \InvalidArgumentException(__('accounts.nothing_to_refund'));
        }

        $refundRatio = bcdiv($refundAmount, $price, 4);
        // Only the invoice being refunded (the current period) is clawed back. Applying
        // the ratio to the whole account history would also refund fully-consumed past
        // periods (e.g. the original purchase of a renewed account) — an over-refund.
        $ledger = $this->purchaseLedgerForAccount((int) $account->id, (int) $invoice->id);
        $ownerRefundAmount = $this->ownerRefundPortion($owner, $ledger, $refundRatio);

        if ($ledger->isEmpty()) {
            $ownerRefundAmount = $refundAmount;
        }

        try {
            DB::transaction(function () use (
                $account,
                $performedBy,
                $owner,
                $invoice,
                $refundAmount,
                $ownerRefundAmount,
                $refundRatio,
                $usedAmount,
                $hoursUsed,
                $totalHours,
                $ledger
            ): void {
                // Re-fetch the account under a row lock INSIDE the transaction. The guard at the
                // top of this method runs before any work begins, so two concurrent refunds can
                // both pass it: each would credit the owner and claw the money back from wallets
                // that include the Admin's infinite one, paying out one purchase twice. Locking
                // here serialises the two callers and the loser sees refunded_at already set.
                $account = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

                if ($account->refunded_at !== null) {
                    throw new \InvalidArgumentException(__('accounts.already_refunded'));
                }

                // The locked row is a fresh model instance, so the relations the rest of this
                // closure relies on (package currency, server for the remote disable) have to be
                // loaded on it and not only on the caller's copy.
                $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

                // Scope the plan-credit restore to the invoice being refunded: an unscoped
                // restore would hand back the plan credit consumed by every other renewal of
                // this account as well.
                $this->financialPlanService->restoreForAccount((int) $account->id, $refundRatio, (int) $invoice->id);

                $this->accountService->deactivateRemoteForRefund($account);

                $context = [
                    'related_account_id' => $account->id,
                    'description' => 'Account refund (pro-rated)',
                    'source_user_id' => $owner->id,
                ];

                if ($ledger->isEmpty()) {
                    // Invoice exists but purchase ledger was never written (e.g. accidental free create).
                    // Still return the unused portion to the owner in the invoice currency.
                    $currency = $this->resolveLedgerCurrency(null, $account, $invoice);
                    $this->walletService->credit($owner, $refundAmount, TransactionType::Refund, array_merge($context, [
                        'currency' => $currency,
                        'description' => self::DESC_BUYER_RETURNED,
                        'related_invoice_id' => $invoice->id,
                    ]));
                } else {
                    foreach ($ledger as $transaction) {
                        $portion = bcmul(money_string($transaction->amount), $refundRatio, 2);

                        if (bccomp($portion, '0', 2) <= 0) {
                            continue;
                        }

                        $user = User::query()->find($transaction->user_id);

                        if ($user === null) {
                            continue;
                        }

                        $type = $this->resolveTransactionType($transaction);

                        if ($type === null) {
                            continue;
                        }

                        $currency = $this->resolveLedgerCurrency($transaction, $account, $invoice);
                        $movementContext = array_merge($context, ['currency' => $currency]);

                        if (in_array($type, self::BUYER_TYPES, true)) {
                            // Money the buyer (seller/agent) paid is returned to their wallet.
                            $this->walletService->credit($user, $portion, TransactionType::Refund, array_merge($movementContext, [
                                'description' => self::DESC_BUYER_RETURNED,
                            ]));
                        } elseif (in_array($type, self::EARNER_TYPES, true)) {
                            // Commission/revenue the upline (agent) and admin earned at purchase
                            // is clawed back so a seller refund cannot leave the system out of pocket.
                            // allowNegative keeps the ledger balanced even if the earner already spent it.
                            $this->walletService->debit($user, $portion, TransactionType::Refund, array_merge($movementContext, [
                                'description' => $type !== TransactionType::Revenue
                                    ? self::DESC_COMMISSION_REVERSED
                                    : self::DESC_REVENUE_REVERSED,
                            ]), allowNegative: true);

                            $balanceAfter = $this->walletService->getOrCreateWallet($user, $currency)->fresh()->balance;

                            if (bccomp((string) $balanceAfter, '0', 2) < 0) {
                                Log::warning('Refund commission clawback drove wallet negative', [
                                    'account_id' => $account->id,
                                    'user_id' => $user->id,
                                    'role' => $user->role->value,
                                    'currency' => $currency,
                                    'clawback' => $portion,
                                    'balance_after' => $balanceAfter,
                                ]);
                            }
                        }
                    }
                }

                $account->update([
                    'status' => AccountStatus::Disabled,
                    'refunded_at' => now(),
                ]);

                $this->activityLogService->log($performedBy, 'account.refunded', $account, [
                    'refund_amount' => $refundAmount,
                    'owner_refund_amount' => $ownerRefundAmount,
                    'refund_ratio' => $refundRatio,
                    // Recorded so reactivate() can re-consume plan credit for exactly the
                    // invoice this refund restored, instead of the whole account history.
                    'invoice_id' => (int) $invoice->id,
                    'owner_id' => (int) $owner->id,
                    'owner_role' => $owner->role->value,
                    'performed_by_id' => (int) $performedBy->id,
                    'used_amount' => $usedAmount,
                    'hours_used' => round($hoursUsed, 4),
                    'total_hours' => (int) $totalHours,
                ]);
            });
        } catch (Throwable $exception) {
            throw $exception;
        }

        return [
            'without_payment' => false,
            'refund_amount' => $refundAmount,
            'owner_refund_amount' => $ownerRefundAmount,
            'used_amount' => $usedAmount,
            'days_used' => round($hoursUsed / 24, 2),
            'total_days' => round($totalHours / 24, 2),
            'owner' => $owner,
        ];
    }

    /**
     * Reverse the latest refund: charge the owner the same returned amount,
     * restore clawed-back commission/revenue, and re-enable the account.
     *
     * @return array{owner_refund_amount: string, owner: User}
     */
    public function reactivate(Account $account, User $performedBy): array
    {
        if ($account->refunded_at === null) {
            throw new \InvalidArgumentException(__('accounts.not_refunded'));
        }

        $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

        $owner = $account->ownerSeller;

        if ($owner === null) {
            throw new \InvalidArgumentException(__('accounts.refund_owner_missing'));
        }

        if ($this->lastRefundWasWithoutPayment($account)) {
            return $this->reactivateWithoutPayment($account, $performedBy, $owner);
        }

        $ledger = $this->lastRefundTransactions($account);

        if ($ledger->isEmpty()) {
            throw new \InvalidArgumentException(__('accounts.no_refund_ledger'));
        }

        $buyerCharges = [];
        $ownerRefundAmount = '0.00';

        foreach ($ledger as $transaction) {
            if ((string) $transaction->description !== self::DESC_BUYER_RETURNED) {
                continue;
            }

            $amount = money_string($transaction->amount);
            $userId = (int) $transaction->user_id;
            $buyerCharges[$userId] = bcadd($buyerCharges[$userId] ?? '0.00', $amount, 2);

            if ($userId === (int) $owner->id) {
                $ownerRefundAmount = bcadd($ownerRefundAmount, $amount, 2);
            }
        }

        foreach ($buyerCharges as $userId => $amount) {
            $user = User::query()->find($userId);

            if ($user === null) {
                continue;
            }

            $sample = $ledger->first(
                static fn (Transaction $tx): bool => (int) $tx->user_id === $userId
                    && (string) $tx->description === self::DESC_BUYER_RETURNED
            );
            $currency = $this->resolveLedgerCurrency($sample, $account);

            $this->walletService->assertSufficientBalance($user, $amount, $currency);
        }

        if (bccomp($ownerRefundAmount, '0', 2) <= 0) {
            $ownerRefundAmount = $this->buyerRefundTotal($ledger);
        }

        $refundRatio = $this->lastRefundRatio($account);
        $refundInvoiceId = $this->lastRefundInvoiceId($account);

        DB::transaction(function () use (
            $account,
            $performedBy,
            $owner,
            $ledger,
            $ownerRefundAmount,
            $refundRatio,
            $refundInvoiceId
        ): void {
            // Same race as refund(): the refunded_at check at the top of this method happens
            // before any wallet movement, so two concurrent reactivations both pass it and the
            // owner is debited twice for a single refund. Re-fetch under a row lock here so the
            // second caller waits and then finds refunded_at already cleared.
            $account = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            if ($account->refunded_at === null) {
                throw new \InvalidArgumentException(__('accounts.not_refunded'));
            }

            // Relations must be re-loaded on the locked instance: the rest of this closure reads
            // the package currency and the server, and mutates this row.
            $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

            // Mirror of the scoped restore in refund(): only the invoice that was refunded gets
            // its plan credit consumed again, otherwise reactivation would silently burn the
            // plan credit of the account's other renewals.
            $this->financialPlanService->reapplyForAccount((int) $account->id, $refundRatio, $refundInvoiceId);

            $context = [
                'related_account_id' => $account->id,
                'description' => 'Account reactivation after refund',
                'source_user_id' => $owner->id,
            ];

            foreach ($ledger as $transaction) {
                $amount = money_string($transaction->amount);

                if (bccomp($amount, '0', 2) <= 0) {
                    continue;
                }

                $user = User::query()->find($transaction->user_id);

                if ($user === null) {
                    continue;
                }

                $description = (string) $transaction->description;
                $currency = $this->resolveLedgerCurrency($transaction, $account);
                $movementContext = array_merge($context, ['currency' => $currency]);

                if ($description === self::DESC_BUYER_RETURNED) {
                    $this->walletService->debit($user, $amount, TransactionType::Reactivation, array_merge($movementContext, [
                        'description' => self::DESC_BUYER_RECHARGED,
                    ]));
                } elseif ($description === self::DESC_COMMISSION_REVERSED) {
                    $this->walletService->credit($user, $amount, TransactionType::Reactivation, array_merge($movementContext, [
                        'description' => self::DESC_COMMISSION_RESTORED,
                    ]));
                } elseif ($description === self::DESC_REVENUE_REVERSED) {
                    $this->walletService->credit($user, $amount, TransactionType::Reactivation, array_merge($movementContext, [
                        'description' => self::DESC_REVENUE_RESTORED,
                    ]));
                }
            }

            if ($account->isExpired()) {
                $status = AccountStatus::Expired;
            } elseif ($account->isQuotaExhausted()) {
                $status = AccountStatus::Exhausted;
            } else {
                $this->accountService->activateRemoteAfterRefund($account);
                $status = AccountStatus::Active;
            }

            $account->update([
                'status' => $status,
                'refunded_at' => null,
            ]);

            $this->activityLogService->log($performedBy, 'account.reactivated', $account, [
                'owner_refund_amount' => $ownerRefundAmount,
                'refund_ratio' => $refundRatio,
                'owner_id' => (int) $owner->id,
                'owner_role' => $owner->role->value,
                'performed_by_id' => (int) $performedBy->id,
                'status' => $status->value,
            ]);
        });

        return [
            'owner_refund_amount' => $ownerRefundAmount,
            'owner' => $owner,
        ];
    }

    /**
     * @return array{
     *     without_payment: bool,
     *     refund_amount: string,
     *     owner_refund_amount: string,
     *     used_amount: string,
     *     days_used: float,
     *     total_days: float,
     *     owner: User
     * }
     */
    protected function refundWithoutPayment(Account $account, User $performedBy, User $owner): array
    {
        DB::transaction(function () use ($account, $performedBy, $owner): void {
            $account = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            if ($account->refunded_at !== null) {
                throw new \InvalidArgumentException(__('accounts.already_refunded'));
            }

            $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

            $this->accountService->deactivateRemoteForRefund($account);

            $account->update([
                'status' => AccountStatus::Disabled,
                'refunded_at' => now(),
            ]);

            $this->activityLogService->log($performedBy, 'account.refunded', $account, [
                'refund_amount' => '0.00',
                'owner_refund_amount' => '0.00',
                'refund_ratio' => '0.0000',
                'invoice_id' => null,
                'without_payment' => true,
                'owner_id' => (int) $owner->id,
                'owner_role' => $owner->role->value,
                'performed_by_id' => (int) $performedBy->id,
            ]);
        });

        return [
            'without_payment' => true,
            'refund_amount' => '0.00',
            'owner_refund_amount' => '0.00',
            'used_amount' => '0.00',
            'days_used' => 0.0,
            'total_days' => 0.0,
            'owner' => $owner,
        ];
    }

    /**
     * @return array{owner_refund_amount: string, owner: User}
     */
    protected function reactivateWithoutPayment(Account $account, User $performedBy, User $owner): array
    {
        DB::transaction(function () use ($account, $performedBy, $owner): void {
            $account = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            if ($account->refunded_at === null) {
                throw new \InvalidArgumentException(__('accounts.not_refunded'));
            }

            $account->loadMissing(['ownerSeller.parent', 'package', 'packageDuration', 'server']);

            if ($account->isExpired()) {
                $status = AccountStatus::Expired;
            } elseif ($account->isQuotaExhausted()) {
                $status = AccountStatus::Exhausted;
            } else {
                $this->accountService->activateRemoteAfterRefund($account);
                $status = AccountStatus::Active;
            }

            $account->update([
                'status' => $status,
                'refunded_at' => null,
            ]);

            $this->activityLogService->log($performedBy, 'account.reactivated', $account, [
                'owner_refund_amount' => '0.00',
                'without_payment' => true,
                'owner_id' => (int) $owner->id,
                'owner_role' => $owner->role->value,
                'performed_by_id' => (int) $performedBy->id,
                'status' => $status->value,
            ]);
        });

        return [
            'owner_refund_amount' => '0.00',
            'owner' => $owner,
        ];
    }

    protected function hasPurchaseLedger(int $accountId): bool
    {
        return $this->purchaseLedgerForAccount($accountId)->isNotEmpty();
    }

    protected function lastRefundWasWithoutPayment(Account $account): bool
    {
        $log = ActivityLog::query()
            ->where('action', 'account.refunded')
            ->where('entity_id', $account->id)
            ->orderByDesc('id')
            ->first();

        $payload = is_array($log?->payload) ? $log->payload : [];

        return ! empty($payload['without_payment']);
    }

    protected function resolveTransactionType(Transaction $transaction): ?TransactionType
    {
        $type = $transaction->type;

        if ($type instanceof TransactionType) {
            return $type;
        }

        return TransactionType::tryFrom((string) $type);
    }

    /**
     * @param  Collection<int, Transaction>  $ledger
     */
    protected function ownerRefundPortion(User $owner, Collection $ledger, string $refundRatio): string
    {
        $total = '0';

        foreach ($ledger as $transaction) {
            if ((int) $transaction->user_id !== (int) $owner->id) {
                continue;
            }

            $type = $this->resolveTransactionType($transaction);

            if ($type === null || ! in_array($type, self::BUYER_TYPES, true)) {
                continue;
            }

            $total = bcadd($total, bcmul(money_string($transaction->amount), $refundRatio, 2), 2);
        }

        return $total;
    }

    /**
     * @return Collection<int, Transaction>
     */
    protected function purchaseLedgerForAccount(int $accountId, ?int $invoiceId = null): Collection
    {
        return Transaction::query()
            ->where('related_account_id', $accountId)
            ->when($invoiceId !== null, fn ($query) => $query->where('related_invoice_id', $invoiceId))
            ->whereIn('type', [...self::BUYER_TYPES, ...self::EARNER_TYPES])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Transaction>
     */
    protected function lastRefundTransactions(Account $account): Collection
    {
        $since = $account->refunded_at?->copy()->subSeconds(15) ?? now()->subDay();

        return Transaction::query()
            ->where('related_account_id', $account->id)
            ->where('type', TransactionType::Refund)
            ->whereIn('description', [
                self::DESC_BUYER_RETURNED,
                self::DESC_COMMISSION_REVERSED,
                self::DESC_REVENUE_REVERSED,
            ])
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Transaction>  $ledger
     */
    protected function buyerRefundTotal(Collection $ledger): string
    {
        $total = '0.00';

        foreach ($ledger as $transaction) {
            if ((string) $transaction->description !== self::DESC_BUYER_RETURNED) {
                continue;
            }

            $total = bcadd($total, money_string($transaction->amount), 2);
        }

        return $total;
    }

    protected function lastRefundRatio(Account $account): string
    {
        $log = ActivityLog::query()
            ->where('action', 'account.refunded')
            ->where('entity_id', $account->id)
            ->orderByDesc('id')
            ->first();

        $payload = is_array($log?->payload) ? $log->payload : [];

        if (isset($payload['refund_ratio']) && bccomp((string) $payload['refund_ratio'], '0', 4) > 0) {
            return number_format((float) $payload['refund_ratio'], 4, '.', '');
        }

        $refundAmount = money_string($payload['refund_amount'] ?? '0');
        $usedAmount = money_string($payload['used_amount'] ?? '0');
        $price = bcadd($refundAmount, $usedAmount, 2);

        if (bccomp($price, '0', 2) <= 0) {
            return '1.0000';
        }

        return bcdiv($refundAmount, $price, 4);
    }

    /**
     * Invoice the latest refund was calculated from, so reactivation re-consumes plan credit for
     * exactly the usages that refund restored. Null for refunds recorded before the invoice id
     * was stamped into the log — those restored every usage of the account, so reversing them
     * unscoped stays symmetric.
     */
    protected function lastRefundInvoiceId(Account $account): ?int
    {
        $log = ActivityLog::query()
            ->where('action', 'account.refunded')
            ->where('entity_id', $account->id)
            ->orderByDesc('id')
            ->first();

        $payload = is_array($log?->payload) ? $log->payload : [];
        $invoiceId = (int) ($payload['invoice_id'] ?? 0);

        return $invoiceId > 0 ? $invoiceId : null;
    }

    protected function resolveLedgerCurrency(?Transaction $transaction = null, ?Account $account = null, ?Invoice $invoice = null): string
    {
        $packageCurrency = $account?->package?->moneyCurrency()->value;

        $candidates = [
            $transaction?->currency,
            $invoice?->currency,
            $packageCurrency,
        ];

        foreach ($candidates as $candidate) {
            $code = strtoupper(trim((string) $candidate));
            if ($code !== '') {
                return \App\Enums\MoneyCurrency::normalize($code)->value;
            }
        }

        return \App\Enums\MoneyCurrency::default()->value;
    }
}
