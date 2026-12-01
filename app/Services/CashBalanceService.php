<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\Document;
use App\Models\Expense;
use App\Models\OpeningDuePayment;
use App\Models\PurchasePayment;
use App\Models\SalePayment;
use App\Models\User;
use App\UserRole;

class CashBalanceService
{
    /** @return array<string, mixed> */
    public function overview(int $organizationId, int $branchId, User $viewer): array
    {
        $owner = $viewer->hasRole(UserRole::Admin);
        $userId = $viewer->id;
        $receipts = $this->totals(SalePayment::query(), $organizationId, $branchId, $owner ? null : $userId);
        foreach ($this->totals(OpeningDuePayment::query(), $organizationId, $branchId, $owner ? null : $userId) as $id => $amount) {
            $receipts[$id] = ($receipts[$id] ?? 0) + $amount;
        }
        $supplierRefunds = $this->totals(Document::query()->where('type', 'purchase_return'), $organizationId, $branchId, $owner ? null : $userId, 'total');
        $supplierPayments = $this->totals(PurchasePayment::query(), $organizationId, $branchId, $owner ? null : $userId);
        $expenses = $this->totals(Expense::query(), $organizationId, $branchId, $owner ? null : $userId);
        $staffExpenses = Expense::query()->where('organization_id', $organizationId)->where('branch_id', $branchId)
            ->when(! $owner, fn ($query) => $query->where('created_by', $userId))
            ->selectRaw('created_by, SUM(amount) as total')->groupBy('created_by')->get()
            ->mapWithKeys(fn ($item) => [(int) $item->created_by => self::cents($item->total)])->all();
        $customerRefunds = $this->totals(Document::query()->where('type', 'sale_return'), $organizationId, $branchId, $owner ? null : $userId, 'total');
        $customerPayments = $this->customerPayments($organizationId, $branchId, $owner ? null : $userId);
        $paidReturns = $this->documentTotals($organizationId, $branchId, $owner ? null : $userId);
        $movements = CashMovement::query()->where('organization_id', $organizationId)->where('branch_id', $branchId);
        $outgoing = (clone $movements)->when(! $owner, fn ($query) => $query->where('from_user_id', $userId))
            ->selectRaw('from_user_id, type, SUM(amount) as total')->groupBy('from_user_id', 'type')->get();
        $incoming = (clone $movements)->whereNotNull('to_user_id')
            ->when(! $owner, fn ($query) => $query->where('to_user_id', $userId))
            ->selectRaw('to_user_id, SUM(amount) as total')->groupBy('to_user_id')->get();

        // Each actual customer payment contributes once, whatever its monetary method.
        // Unpaid invoice amounts and old-gold exchanges never become withdrawable money.
        $balances = $customerPayments;
        foreach ($paidReturns as $id => $amount) {
            $balances[$id] = ($balances[$id] ?? 0) - $amount;
        }
        $staffExpenseUserIds = $owner
            ? User::query()->where('organization_id', $organizationId)
                ->whereIn('role', [UserRole::Manager->value, UserRole::Staff->value])
                ->whereIn('id', array_keys($staffExpenses))->pluck('id')->map(fn ($id) => (int) $id)->all()
            : ($viewer->hasRole(UserRole::Manager, UserRole::Staff) ? [$userId] : []);
        foreach ($staffExpenses as $id => $amount) {
            if (in_array($id, $staffExpenseUserIds, true)) {
                $balances[$id] = ($balances[$id] ?? 0) - $amount;
            }
        }
        $physicalBalances = [];
        foreach ([$receipts, $supplierRefunds] as $payments) {
            foreach ($payments as $id => $amount) {
                $physicalBalances[$id] = ($physicalBalances[$id] ?? 0) + $amount;
            }
        }
        foreach ([$supplierPayments, $expenses, $customerRefunds] as $payments) {
            foreach ($payments as $id => $amount) {
                $physicalBalances[$id] = ($physicalBalances[$id] ?? 0) - $amount;
            }
        }
        $transferred = 0;
        $withdrawn = 0;
        foreach ($outgoing as $movement) {
            $id = (int) $movement->from_user_id;
            $amount = self::cents($movement->total);
            $balances[$id] = ($balances[$id] ?? 0) - $amount;
            $physicalBalances[$id] = ($physicalBalances[$id] ?? 0) - $amount;
            if ($id === $userId) {
                $movement->type === 'transfer' ? $transferred += $amount : $withdrawn += $amount;
            }
        }
        $received = 0;
        foreach ($incoming as $movement) {
            $id = (int) $movement->to_user_id;
            $amount = self::cents($movement->total);
            $balances[$id] = ($balances[$id] ?? 0) + $amount;
            $physicalBalances[$id] = ($physicalBalances[$id] ?? 0) + $amount;
            if ($id === $userId) {
                $received += $amount;
            }
        }

        return [
            'on_hand' => self::money($balances[$userId] ?? 0),
            'paid_balance' => self::money($balances[$userId] ?? 0),
            'customer_payments' => self::money(($customerPayments[$userId] ?? 0) - ($paidReturns[$userId] ?? 0)),
            'physical_cash' => self::money($physicalBalances[$userId] ?? 0),
            'cash_received' => self::money(($receipts[$userId] ?? 0) + ($supplierRefunds[$userId] ?? 0)),
            'cash_paid' => self::money(($supplierPayments[$userId] ?? 0) + ($expenses[$userId] ?? 0) + ($customerRefunds[$userId] ?? 0)),
            'transferred' => self::money($transferred),
            'received_transfers' => self::money($received),
            'withdrawn' => self::money($withdrawn),
            'staff_balances' => $owner ? User::query()->where('organization_id', $organizationId)
                ->whereIn('role', [UserRole::Manager->value, UserRole::Staff->value])
                ->orderBy('name')->get(['id', 'name'])->map(fn (User $user) => [
                    'id' => $user->id, 'name' => $user->name, 'on_hand' => self::money($balances[$user->id] ?? 0),
                ])->all() : [],
            'recent_movements' => (clone $movements)->when(! $owner, fn ($query) => $query->where('from_user_id', $userId))
                ->with('sender:id,name', 'recipient:id,name')->latest()->limit(10)->get(),
        ];
    }

    /** @return array<int, int> */
    private function customerPayments(int $organizationId, int $branchId, ?int $userId): array
    {
        $totals = SalePayment::query()->where('organization_id', $organizationId)->where('branch_id', $branchId)
            ->whereIn('payment_method', ['cash', 'card', 'mobile_banking', 'bank_transfer'])
            ->when($userId, fn ($query) => $query->where('created_by', $userId))
            ->selectRaw('created_by, SUM(amount) as total')->groupBy('created_by')->get()
            ->mapWithKeys(fn ($item) => [(int) $item->created_by => self::cents($item->total)])->all();

        OpeningDuePayment::query()->where('organization_id', $organizationId)->where('branch_id', $branchId)
            ->when($userId, fn ($query) => $query->where('created_by', $userId))
            ->selectRaw('created_by, SUM(amount) as total')->groupBy('created_by')->get()
            ->each(function (OpeningDuePayment $payment) use (&$totals): void {
                $id = (int) $payment->created_by;
                $totals[$id] = ($totals[$id] ?? 0) + self::cents($payment->total);
            });

        // Imported invoices can carry amount_paid without a payment row. Count those
        // only when no detailed payments exist, so current invoices are never counted twice.
        Document::query()->where('organization_id', $organizationId)->where('branch_id', $branchId)
            ->whereIn('type', ['sale', 'resale'])->where('amount_paid', '>', 0)
            ->whereDoesntHave('payments')
            ->when($userId, fn ($query) => $query->where('created_by', $userId))
            ->selectRaw('created_by, SUM(CASE WHEN amount_paid > COALESCE(gold_exchange_value, 0) THEN amount_paid - COALESCE(gold_exchange_value, 0) ELSE 0 END) AS total')
            ->groupBy('created_by')->toBase()->get()
            ->each(function (object $row) use (&$totals): void {
                $id = (int) $row->created_by;
                $totals[$id] = ($totals[$id] ?? 0) + self::cents($row->total);
            });

        return $totals;
    }

    /** @return array<int, int> */
    private function documentTotals(int $organizationId, int $branchId, ?int $userId): array
    {
        $query = Document::query()->from('documents')
            ->where('documents.organization_id', $organizationId)->where('documents.branch_id', $branchId)
            ->where('documents.type', 'sale_return')
            ->whereIn('documents.payment_method', ['cash', 'card', 'mobile_banking', 'bank_transfer'])
            ->leftJoin('documents as original_sales', 'original_sales.id', '=', 'documents.sale_id');
        $creator = 'COALESCE(original_sales.created_by, documents.created_by)';

        return $query->when($userId, fn ($query) => $query->whereRaw("{$creator} = ?", [$userId]))
            ->selectRaw("{$creator} as handler_id, SUM(documents.total) as total")
            ->groupByRaw($creator)->get()
            ->mapWithKeys(fn ($item) => [(int) $item->handler_id => self::cents($item->total)])->all();
    }

    /** @return array<int, int> */
    private function totals($query, int $organizationId, int $branchId, ?int $userId, string $amountColumn = 'amount'): array
    {
        return $query->where('organization_id', $organizationId)->where('branch_id', $branchId)
            ->where('payment_method', 'cash')
            ->when($userId, fn ($query) => $query->where('created_by', $userId))
            ->selectRaw("created_by, SUM({$amountColumn}) as total")->groupBy('created_by')->get()
            ->mapWithKeys(fn ($item) => [(int) $item->created_by => self::cents($item->total)])->all();
    }

    public static function cents(string|int|float $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
