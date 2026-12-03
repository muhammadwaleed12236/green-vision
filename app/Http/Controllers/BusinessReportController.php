<?php

namespace App\Http\Controllers;

use App\Models\LocalSale;
use App\Models\SaleReturn;
use App\Models\Customer;
use App\Models\Vendor;
use App\Models\Contractor;
use App\Models\Salesman;
use App\Models\AddExpense;
use App\Models\JournalVoucher;
use App\Models\CustomerLedger;
use App\Models\VendorLedger;
use App\Models\ContractorLedger;
use App\Models\StaffAdvance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class BusinessReportController extends Controller
{
    public function index(Request $request)
    {
        $userId = Auth::id();

        // Date filters
        $fromDate = $request->from_date ?? now()->startOfMonth()->format('Y-m-d');
        $toDate = $request->to_date ?? now()->format('Y-m-d');

        if (Carbon::parse($fromDate)->gt(Carbon::parse($toDate))) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        // ==================== DAILY AGGREGATES (SINGLE SOURCE OF TRUTH) ====================

        $salesByDate = $this->getDailySales($userId, $fromDate, $toDate);
        $returnsByDate = $this->getDailyReturns($userId, $fromDate, $toDate);
        $expensesByDate = $this->getDailyExpenses($userId, $fromDate, $toDate);
        $vouchersByDate = $this->getDailyVouchers($userId, $fromDate, $toDate);

        // ==================== SUMMARY & DATE-WISE BREAKDOWN ====================

        $summaryStats = [
            'total_jobs' => 0,
            'total_jobs_amount' => 0.0,
            'total_sale_returns' => 0.0,
            'net_jobs_amount' => 0.0,
            'total_jobs_received' => 0.0,
            'total_jobs_pending' => 0.0,
            'job_assignment_expense' => 0.0,
            'other_expenses' => 0.0,
            'staff_payments' => 0.0,
            'vendor_payments' => 0.0,
            'vendor_purchase_payments' => 0.0,
            'contractor_payments' => 0.0,
            'sale_return_refunds' => 0.0,
            'other_misc_payments' => 0.0,
            'total_payments_out' => 0.0,
            'total_receipts_in' => 0.0,
            'net_cash_flow' => 0.0,
            'total_expenses_deducted' => 0.0,
            'net_profit' => 0.0,
        ];

        $dateWiseData = [];
        $currentDate = Carbon::parse($fromDate);
        $endDate = Carbon::parse($toDate);

        while ($currentDate <= $endDate) {
            $date = $currentDate->format('Y-m-d');

            $saleRow = $salesByDate->get($date);
            $returnRow = $returnsByDate->get($date);
            $expenseRow = $expensesByDate->get($date);
            $voucherRow = $vouchersByDate->get($date);

            $dayJobs = (int) ($saleRow->jobs_count ?? 0);
            $dayJobsAmount = (float) ($saleRow->jobs_amount ?? 0);
            $dayJobsReceived = (float) ($saleRow->jobs_received ?? 0);
            $dayJobsPending = (float) ($saleRow->jobs_pending ?? 0);
            $daySaleReturns = (float) ($returnRow->sale_returns ?? 0);
            $dayNetJobsAmount = $dayJobsAmount - $daySaleReturns;

            $dayJobExpense = (float) ($expenseRow->job_expense ?? 0);
            $dayOtherExpense = (float) ($expenseRow->other_expense ?? 0);

            $dayStaffPayment = (float) ($voucherRow->staff_payments ?? 0);
            $dayCustomerReceipt = (float) ($voucherRow->receipts_in ?? 0);
            $dayVendorPayment = (float) ($voucherRow->vendor_payments ?? 0);
            $dayVendorPurchasePayment = (float) ($voucherRow->vendor_purchase_payments ?? 0);
            $dayContractorPayment = (float) ($voucherRow->contractor_payments ?? 0);
            $daySaleReturnRefund = (float) ($voucherRow->sale_return_refunds ?? 0);
            $dayOtherMiscPayment = (float) ($voucherRow->other_misc_payments ?? 0);
            $dayPaymentsOut = (float) ($voucherRow->payments_out ?? 0);

            // Net Profit avoids double-counting:
            // - Sale returns already deduct full returned revenue (both cash refunds and ledger credits),
            //   so sale_return payment vouchers are NOT subtracted a second time.
            // - Job Exp (Accrued) already records full contractor & vendor job assignment costs,
            //   so contractor/vendor ledger settlement vouchers are NOT subtracted a second time;
            //   only direct purchase vendor payments are deducted.
            // - Other Expenses (AddExpense) already includes expense vouchers & vendor builties.
            $dayExpensesDeducted = $dayJobExpense
                + $dayVendorPurchasePayment
                + $dayOtherExpense
                + $dayStaffPayment
                + $dayOtherMiscPayment;
            $dayProfit = $dayNetJobsAmount - $dayExpensesDeducted;

            $summaryStats['total_jobs'] += $dayJobs;
            $summaryStats['total_jobs_amount'] += $dayJobsAmount;
            $summaryStats['total_sale_returns'] += $daySaleReturns;
            $summaryStats['net_jobs_amount'] += $dayNetJobsAmount;
            $summaryStats['total_jobs_received'] += $dayJobsReceived;
            $summaryStats['total_jobs_pending'] += $dayJobsPending;
            $summaryStats['job_assignment_expense'] += $dayJobExpense;
            $summaryStats['other_expenses'] += $dayOtherExpense;
            $summaryStats['staff_payments'] += $dayStaffPayment;
            $summaryStats['vendor_payments'] += $dayVendorPayment;
            $summaryStats['vendor_purchase_payments'] += $dayVendorPurchasePayment;
            $summaryStats['contractor_payments'] += $dayContractorPayment;
            $summaryStats['sale_return_refunds'] += $daySaleReturnRefund;
            $summaryStats['other_misc_payments'] += $dayOtherMiscPayment;
            $summaryStats['total_payments_out'] += $dayPaymentsOut;
            $summaryStats['total_receipts_in'] += $dayCustomerReceipt;
            $summaryStats['total_expenses_deducted'] += $dayExpensesDeducted;
            $summaryStats['net_profit'] += $dayProfit;

            if ($dayJobs > 0 || $dayJobsAmount > 0 || $daySaleReturns > 0 || $dayJobExpense > 0 || $dayOtherExpense > 0 || $dayPaymentsOut > 0 || $dayCustomerReceipt > 0) {
                $dateWiseData[] = [
                    'date' => $date,
                    'formatted_date' => $currentDate->format('d M Y'),
                    'day_name' => $currentDate->format('l'),
                    'jobs_count' => $dayJobs,
                    'jobs_amount' => $dayJobsAmount,
                    'sale_returns' => $daySaleReturns,
                    'job_expense' => $dayJobExpense,
                    'other_expense' => $dayOtherExpense,
                    'staff_payment' => $dayStaffPayment,
                    'customer_receipt' => $dayCustomerReceipt,
                    'vendor_payment' => $dayVendorPayment,
                    'contractor_payment' => $dayContractorPayment,
                    'sale_return_refund' => $daySaleReturnRefund,
                    'other_misc_payment' => $dayOtherMiscPayment,
                    'profit' => $dayProfit,
                ];
            }

            $currentDate->addDay();
        }

        $summaryStats['net_cash_flow'] = $summaryStats['total_receipts_in'] - $summaryStats['total_payments_out'];

        // Reverse to show latest first
        $dateWiseData = array_reverse($dateWiseData);

        // ==================== DUES & BALANCES ====================

        $customerDues = (float) CustomerLedger::where('admin_or_user_id', $userId)
            ->whereIn('id', function ($query) use ($userId) {
                $query->select(DB::raw('MAX(id)'))
                    ->from('customer_ledgers')
                    ->where('admin_or_user_id', $userId)
                    ->whereNull('deleted_at')
                    ->groupBy('customer_id');
            })
            ->sum('closing_balance');

        $vendorDues = (float) VendorLedger::where('admin_or_user_id', $userId)
            ->whereIn('id', function ($query) use ($userId) {
                $query->select(DB::raw('MAX(id)'))
                    ->from('vendor_ledgers')
                    ->where('admin_or_user_id', $userId)
                    ->whereNull('deleted_at')
                    ->groupBy('vendor_id');
            })
            ->sum('closing_balance');

        $contractorDues = (float) ContractorLedger::where('admin_or_user_id', $userId)
            ->whereIn('id', function ($query) use ($userId) {
                $query->select(DB::raw('MAX(id)'))
                    ->from('contractor_ledgers')
                    ->where('admin_or_user_id', $userId)
                    ->whereNull('deleted_at')
                    ->groupBy('contractor_id');
            })
            ->sum('closing_balance');

        $staffAdvances = (float) StaffAdvance::where('admin_or_user_id', $userId)
            ->where('status', '!=', 'recovered')
            ->sum('remaining_amount');

        $duesStats = [
            'customer_dues' => $customerDues,
            'vendor_dues' => $vendorDues,
            'contractor_dues' => $contractorDues,
            'staff_advances' => $staffAdvances,
            'total_customers' => Customer::where('admin_or_user_id', $userId)->count(),
            'total_vendors' => Vendor::where('admin_or_user_id', $userId)->count(),
            'total_staff' => Salesman::where('admin_or_user_id', $userId)->where('status', 1)->count(),
            'total_contractors' => Contractor::where('admin_or_user_id', $userId)->count(),
        ];

        return view('admin_panel.business_report.index', compact(
            'summaryStats', 'duesStats', 'dateWiseData', 'fromDate', 'toDate'
        ));
    }

    /**
     * Confirmed local sales (excluding estimates) aggregated by sale_date.
     */
    private function getDailySales(int $userId, string $fromDate, string $toDate)
    {
        return LocalSale::where('admin_or_user_id', $userId)
            ->where(function ($query) {
                $query->whereNull('sale_type')
                    ->orWhere('sale_type', '!=', 'estimate');
            })
            ->whereDate('sale_date', '>=', $fromDate)
            ->whereDate('sale_date', '<=', $toDate)
            ->select(
                DB::raw('DATE(sale_date) as day_date'),
                DB::raw('COUNT(*) as jobs_count'),
                DB::raw('COALESCE(SUM(net_amount), 0) as jobs_amount'),
                DB::raw('COALESCE(SUM(advance_amount), 0) as jobs_received'),
                DB::raw('COALESCE(SUM(remaining_amount), 0) as jobs_pending')
            )
            ->groupBy(DB::raw('DATE(sale_date)'))
            ->get()
            ->keyBy('day_date');
    }

    /**
     * Local sale returns (excluding distributor returns) aggregated by return_date.
     */
    private function getDailyReturns(int $userId, string $fromDate, string $toDate)
    {
        return SaleReturn::where('admin_or_user_id', $userId)
            ->where(function ($query) {
                $query->whereNull('sale_type')
                    ->orWhere('sale_type', '!=', 'distributor');
            })
            ->whereDate('return_date', '>=', $fromDate)
            ->whereDate('return_date', '<=', $toDate)
            ->select(
                DB::raw('DATE(return_date) as day_date'),
                DB::raw('COALESCE(SUM(CASE WHEN total_return_amount > 0 THEN total_return_amount ELSE COALESCE(return_amount, 0) END), 0) as sale_returns')
            )
            ->groupBy(DB::raw('DATE(return_date)'))
            ->get()
            ->keyBy('day_date');
    }

    /**
     * Accrued job assignment and operating expenses from add_expenses aggregated by expense_date.
     */
    private function getDailyExpenses(int $userId, string $fromDate, string $toDate)
    {
        return AddExpense::where('add_expenses.admin_or_user_id', $userId)
            ->leftJoin('expenses', 'add_expenses.expense_id', '=', 'expenses.id')
            ->whereDate('add_expenses.expense_date', '>=', $fromDate)
            ->whereDate('add_expenses.expense_date', '<=', $toDate)
            ->select(
                DB::raw('DATE(add_expenses.expense_date) as day_date'),
                DB::raw("COALESCE(SUM(CASE WHEN expenses.expense_name IN ('Job Assignment - Contractor', 'Job Assignment - Vendor') THEN add_expenses.amount ELSE 0 END), 0) as job_expense"),
                DB::raw("COALESCE(SUM(CASE WHEN expenses.expense_name IS NULL OR expenses.expense_name NOT IN ('Job Assignment - Contractor', 'Job Assignment - Vendor') THEN add_expenses.amount ELSE 0 END), 0) as other_expense")
            )
            ->groupBy(DB::raw('DATE(add_expenses.expense_date)'))
            ->get()
            ->keyBy('day_date');
    }

    /**
     * Cash/bank receipts and payment vouchers aggregated by voucher_date.
     */
    private function getDailyVouchers(int $userId, string $fromDate, string $toDate)
    {
        return JournalVoucher::where('admin_or_user_id', $userId)
            ->whereDate('voucher_date', '>=', $fromDate)
            ->whereDate('voucher_date', '<=', $toDate)
            ->select(
                DB::raw('DATE(voucher_date) as day_date'),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'receipt' THEN credit_amount ELSE 0 END), 0) as receipts_in"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' THEN debit_amount ELSE 0 END), 0) as payments_out"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND party_type = 'vendor' THEN debit_amount ELSE 0 END), 0) as vendor_payments"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND party_type = 'vendor' AND reference_type = 'purchase' THEN debit_amount ELSE 0 END), 0) as vendor_purchase_payments"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND party_type = 'contractor' THEN debit_amount ELSE 0 END), 0) as contractor_payments"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND party_type = 'staff' THEN debit_amount ELSE 0 END), 0) as staff_payments"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND reference_type = 'sale_return' THEN debit_amount ELSE 0 END), 0) as sale_return_refunds"),
                DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' AND (party_type IS NULL OR party_type NOT IN ('vendor', 'contractor', 'staff', 'expense')) AND (reference_type IS NULL OR reference_type != 'sale_return') THEN debit_amount ELSE 0 END), 0) as other_misc_payments")
            )
            ->groupBy(DB::raw('DATE(voucher_date)'))
            ->get()
            ->keyBy('day_date');
    }
}
