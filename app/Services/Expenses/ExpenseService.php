<?php

namespace App\Services\Expenses;

use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Expense;
use App\Services\AccountTransactionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Branch expenses (rent, salary, electricity...) paid from a cash/bank
 * account. Shared by the web Expense screen and the mobile API.
 */
class ExpenseService
{
    public function __construct(
        private readonly AccountTransactionService $accountTransactions
    ) {}

    public static function paymentModes(): array
    {
        return [
            'cash' => 'Cash',
            'gpay' => 'GPay / UPI',
            'bank_transfer' => 'Bank Transfer',
            'card' => 'Card',
            'cheque' => 'Cheque',
        ];
    }

    public static function defaultCategories(): array
    {
        return [
            'Electricity',
            'Rent',
            'Salary and Wages',
            'Transport',
            'Repairs and Maintenance',
            'Office Supplies',
            'Telephone and Internet',
            'Fuel',
            'Miscellaneous',
        ];
    }

    public static function rules(): array
    {
        return [
            'account_id' => ['required', 'integer'],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'expense_category' => ['required', 'string', 'max:100'],
            'payee_name' => ['nullable', 'string', 'max:150'],
            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:9999999999999.99',
            ],
            'payment_mode' => [
                'required',
                Rule::in(array_keys(self::paymentModes())),
            ],
            'reference_no' => ['nullable', 'string', 'max:150'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Categories used in this branch merged with the default list.
     */
    public function categories(int $companyId, int $storeId): array
    {
        return Expense::query()
            ->forContext($companyId, $storeId)
            ->whereNotNull('expense_category')
            ->where('expense_category', '!=', '')
            ->distinct()
            ->orderBy('expense_category')
            ->pluck('expense_category')
            ->merge(self::defaultCategories())
            ->filter()
            ->unique(fn(string $value) => mb_strtolower($value))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Record an expense and credit (pay out of) the chosen account.
     *
     * @param array $validated Data validated against self::rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        ?int $userId
    ): Expense {
        $account = Account::query()
            ->forContext($companyId, $storeId)
            ->active()
            ->find($validated['account_id']);

        if (!$account) {
            throw ValidationException::withMessages([
                'account_id' =>
                'Select an active Cash/Bank account from the current branch.',
            ]);
        }

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $account,
            $userId
        ): Expense {
            $amount = round((float) $validated['amount'], 2);

            $this->accountTransactions->ensureSufficientBalance(
                companyId: $companyId,
                storeId: $storeId,
                accountId: (int) $account->id,
                requiredAmount: $amount,
                asOfDate: $validated['expense_date'],
                lock: true
            );

            $expense = Expense::query()->create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'account_id' => $account->id,
                'expense_no' => Expense::generateExpenseNo(
                    $companyId,
                    $storeId
                ),
                'expense_date' => $validated['expense_date'],
                'expense_category' => trim(
                    $validated['expense_category']
                ),
                'payee_name' => $this->nullableString(
                    $validated['payee_name'] ?? null
                ),
                'amount' => $amount,
                'payment_mode' => $validated['payment_mode'],
                'reference_no' => $this->nullableString(
                    $validated['reference_no'] ?? null
                ),
                'remarks' => $this->nullableString(
                    $validated['remarks'] ?? null
                ),
                'status' => Expense::STATUS_COMPLETED,
                'created_by' => $userId,
            ]);

            $this->accountTransactions->credit(
                companyId: $companyId,
                storeId: $storeId,
                accountId: (int) $account->id,
                transactionDate: $expense->expense_date->toDateString(),
                transactionType: AccountTransaction::TYPE_EXPENSE,
                referenceType: $expense->getMorphClass(),
                referenceId: (int) $expense->id,
                amount: $amount,
                referenceNo: $expense->expense_no,
                paymentMode: $expense->payment_mode,
                externalReference: $expense->reference_no,
                remarks: $expense->remarks
                    ?: 'Expense: ' . $expense->expense_category,
                createdBy: $userId
            );

            return $expense;
        });
    }

    /**
     * Cancel an expense and reverse its account entry.
     */
    public function cancel(
        Expense $expense,
        int $companyId,
        int $storeId,
        ?int $userId,
        ?string $remarks = null
    ): Expense {
        return DB::transaction(function () use (
            $expense,
            $companyId,
            $storeId,
            $userId,
            $remarks
        ): Expense {
            $lockedExpense = Expense::query()
                ->forContext($companyId, $storeId)
                ->whereKey($expense->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedExpense->isCancelled()) {
                throw ValidationException::withMessages([
                    'expense' => 'This expense has already been cancelled.',
                ]);
            }

            $cancelRemarks = $this->nullableString($remarks)
                ?: 'Cancellation of expense ' . $lockedExpense->expense_no;

            $this->accountTransactions->reverseReference(
                companyId: $companyId,
                storeId: $storeId,
                referenceType: $lockedExpense->getMorphClass(),
                referenceId: (int) $lockedExpense->id,
                remarks: $cancelRemarks,
                createdBy: $userId,
                transactionDate: Carbon::now('Asia/Kolkata')->toDateString()
            );

            $lockedExpense->forceFill([
                'status' => Expense::STATUS_CANCELLED,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'remarks' => $lockedExpense->remarks
                    ?: $cancelRemarks,
            ])->save();

            return $lockedExpense;
        });
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
