<?php

namespace App\Http\Controllers;

use App\Models\AddExpense;
use App\Models\JournalVoucher;
use App\Models\LocalSale;
use App\Models\Product;
use App\Models\SaleReturn;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProfitReportController extends Controller
{
    /**
     * Display the Sales Profit & Loss Report (Gross Profit on Sales minus Expenses).
     */
    public function index(Request $request)
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $userId = Auth::id();

        $fromDate = $request->input('from_date', now()->startOfMonth()->format('Y-m-d'));
        $toDate = $request->input('to_date', now()->format('Y-m-d'));
        $saleType = $request->input('sale_type', 'sale'); // 'sale' or 'all_confirmed'

        // Preload products for fast lookup by item_name (exact and normalized)
        $userProducts = Product::where('admin_or_user_id', $userId)->get();
        $productsByName = $userProducts->keyBy('item_name');
        $productsByNormName = $userProducts->keyBy(fn ($p) => trim(mb_strtolower($p->item_name ?? '')));

        // Fallback map of all products in case products were created by another admin
        $allProducts = Product::all();
        $allProductsByName = $allProducts->keyBy('item_name');
        $allProductsByNormName = $allProducts->keyBy(fn ($p) => trim(mb_strtolower($p->item_name ?? '')));

        $salesQuery = LocalSale::with(['customer', 'vendor', 'stockOuts.product'])
            ->where('admin_or_user_id', $userId)
            ->whereDate('sale_date', '>=', $fromDate)
            ->whereDate('sale_date', '<=', $toDate);

        if ($saleType === 'all_confirmed') {
            $salesQuery->whereIn('sale_type', ['sale', 'booking']);
        } else {
            $salesQuery->where('sale_type', 'sale');
        }

        $sales = $salesQuery
            ->orderBy('sale_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $totalGrossSale = 0.0;
        $totalDiscount = 0.0;
        $totalNetSale = 0.0;
        $totalCostOfGoods = 0.0;
        $hasAnyUnmatchedCost = false;

        $invoiceRows = [];
        $productSummary = [];

        foreach ($sales as $sale) {
            $items = json_decode($sale->item, true) ?? [];
            $qtys = json_decode($sale->qty, true) ?? [];
            $units = json_decode($sale->unit, true) ?? [];
            $heights = json_decode($sale->height, true) ?? [];
            $widths = json_decode($sale->width, true) ?? [];
            $amounts = json_decode($sale->amount, true) ?? [];
            $costPrices = json_decode($sale->cost_price, true) ?? [];

            $invoiceCost = 0.0;
            $invoiceHasUnmatched = false;
            $itemLabels = [];
            $countedProductIds = [];

            foreach ($items as $idx => $itemName) {
                if (empty($itemName)) {
                    continue;
                }

                $qty = floatval($qtys[$idx] ?? 0);
                $unit = $units[$idx] ?? 'pcs';
                $height = $heights[$idx] ?? null;
                $width = $widths[$idx] ?? null;
                $lineSaleAmount = floatval($amounts[$idx] ?? 0);

                // In manual inches mode, qty is stored x12 while rate/cost applies per foot
                $isManualDimensions = ! empty($height) || ! empty($width);
                $effectiveQty = ($isManualDimensions && $unit === 'in') ? ($qty / 12.0) : $qty;

                $normName = trim(mb_strtolower($itemName));
                $product = $productsByName->get($itemName)
                    ?? $allProductsByName->get($itemName)
                    ?? $productsByNormName->get($normName)
                    ?? $allProductsByNormName->get($normName);

                if ($product) {
                    $countedProductIds[$product->id] = true;
                }

                $hasSnapshottedCost = isset($costPrices[$idx]) && is_numeric($costPrices[$idx]);
                $snapshottedCost = $hasSnapshottedCost ? floatval($costPrices[$idx]) : 0.0;
                $productCost = $product ? floatval($product->wholesale_price ?? 0) : 0.0;
                // Deduct product cost even if bill price/amount was zeroed out or cost_price was 0
                $unitCost = $snapshottedCost > 0 ? $snapshottedCost : $productCost;

                if (! $hasSnapshottedCost && ! $product && ! $isManualDimensions) {
                    $invoiceHasUnmatched = true;
                    $hasAnyUnmatchedCost = true;
                }

                $lineCost = $unitCost * $effectiveQty;
                $invoiceCost += $lineCost;

                $itemLabels[] = $itemName . ' (' . rtrim(rtrim(number_format($qty, 2), '0'), '.') . ' ' . ($unit ?: 'pcs') . ')';

                if (! isset($productSummary[$itemName])) {
                    $productSummary[$itemName] = [
                        'item_name' => $itemName,
                        'qty' => 0.0,
                        'unit' => $unit ?: 'pcs',
                        'sale_amount' => 0.0,
                        'cost_amount' => 0.0,
                        'profit' => 0.0,
                        'has_cost' => (bool) $product,
                    ];
                }

                $productSummary[$itemName]['qty'] += $effectiveQty;
                $productSummary[$itemName]['sale_amount'] += $lineSaleAmount;
                $productSummary[$itemName]['cost_amount'] += $lineCost;
                $productSummary[$itemName]['profit'] += ($lineSaleAmount - $lineCost);
            }

            // Also deduct cost of any StockOut items linked to this sale that were not already listed on the invoice
            $autoStockOutReason = 'Sale - ' . $sale->invoice_number;
            foreach ($sale->stockOuts as $stockOut) {
                if ($stockOut->reason === $autoStockOutReason && isset($countedProductIds[$stockOut->product_id])) {
                    continue;
                }
                if (isset($countedProductIds[$stockOut->product_id]) && $sale->sale_type === 'sale') {
                    continue;
                }

                $soQty = floatval($stockOut->total_stock ?? 0);
                if ($soQty <= 0) {
                    continue;
                }

                $soProduct = $stockOut->product;
                $soName = $soProduct ? $soProduct->item_name : ('Product #' . $stockOut->product_id);
                $soUnit = $soProduct ? ($soProduct->unit ?? 'pcs') : 'pcs';
                $soUnitCost = $soProduct ? floatval($soProduct->wholesale_price ?? 0) : 0.0;
                $soCost = $soUnitCost * $soQty;

                $invoiceCost += $soCost;
                $itemLabels[] = $soName . ' (' . rtrim(rtrim(number_format($soQty, 2), '0'), '.') . ' ' . $soUnit . ' - StockOut)';

                if (! isset($productSummary[$soName])) {
                    $productSummary[$soName] = [
                        'item_name' => $soName,
                        'qty' => 0.0,
                        'unit' => $soUnit ?: 'pcs',
                        'sale_amount' => 0.0,
                        'cost_amount' => 0.0,
                        'profit' => 0.0,
                        'has_cost' => (bool) $soProduct,
                    ];
                }

                $productSummary[$soName]['qty'] += $soQty;
                $productSummary[$soName]['cost_amount'] += $soCost;
                $productSummary[$soName]['profit'] -= $soCost;
            }

            $grossSale = floatval($sale->grand_total ?? array_sum($amounts));
            $discount = floatval($sale->discount_value ?? 0);
            $netSale = floatval($sale->net_amount ?? ($grossSale - $discount));
            $invoiceProfit = $netSale - $invoiceCost;
            $invoiceMargin = $netSale > 0 ? ($invoiceProfit / $netSale) * 100 : 0.0;

            $totalGrossSale += $grossSale;
            $totalDiscount += $discount;
            $totalNetSale += $netSale;
            $totalCostOfGoods += $invoiceCost;

            $invoiceRows[] = [
                'id' => $sale->id,
                'invoice_number' => $sale->invoice_number,
                'sale_date' => $sale->sale_date ? Carbon::parse($sale->sale_date)->format('d M Y') : '-',
                'sale_type' => ucfirst($sale->sale_type),
                'party_name' => $sale->party_name,
                'party_type' => $sale->party_type_display,
                'items_summary' => implode(', ', $itemLabels),
                'items_list' => $itemLabels,
                'gross_sale' => $grossSale,
                'discount' => $discount,
                'net_sale' => $netSale,
                'cost' => $invoiceCost,
                'profit' => $invoiceProfit,
                'margin_pct' => $invoiceMargin,
                'has_unmatched' => $invoiceHasUnmatched,
            ];
        }

        // Sort product summary by profit descending
        uasort($productSummary, function ($a, $b) {
            return $b['profit'] <=> $a['profit'];
        });

        // Sale returns within the period (if any)
        $totalSaleReturns = (float) SaleReturn::where('admin_or_user_id', $userId)
            ->whereDate('return_date', '>=', $fromDate)
            ->whereDate('return_date', '<=', $toDate)
            ->get()
            ->sum(function ($ret) {
                $amt = floatval($ret->total_return_amount ?? 0);
                return $amt > 0 ? $amt : floatval($ret->return_amount ?? 0);
            });

        $effectiveNetSale = $totalNetSale - $totalSaleReturns;
        $grossProfit = $effectiveNetSale - $totalCostOfGoods;
        $grossMarginPct = $effectiveNetSale > 0 ? ($grossProfit / $effectiveNetSale) * 100 : 0.0;

        // ==================== EXPENSES ====================
        // 1. Operating / General Expenses from AddExpense (excluding Job Assignment)
        $operatingExpenseRecords = AddExpense::where('add_expenses.admin_or_user_id', $userId)
            ->join('expenses', 'add_expenses.expense_id', '=', 'expenses.id')
            ->whereNotIn('expenses.expense_name', ['Job Assignment - Contractor', 'Job Assignment - Vendor'])
            ->whereDate('add_expenses.expense_date', '>=', $fromDate)
            ->whereDate('add_expenses.expense_date', '<=', $toDate)
            ->select(
                'add_expenses.id',
                'add_expenses.expense_date',
                'add_expenses.amount',
                'add_expenses.description',
                'expenses.expense_name',
                'expenses.category'
            )
            ->orderBy('add_expenses.expense_date', 'desc')
            ->get();

        $operatingExpenses = (float) $operatingExpenseRecords->sum('amount');
        $homeExpenses = (float) $operatingExpenseRecords->filter(function ($exp) {
            $cat = mb_strtolower(trim($exp->category ?? ''));
            $name = mb_strtolower(trim($exp->expense_name ?? ''));
            return str_contains($cat, 'home') || str_contains($name, 'home');
        })->sum('amount');
        $businessOperatingExpenses = $operatingExpenses - $homeExpenses;

        // 2. Job Assignment Expenses from AddExpense
        $jobAssignmentRecords = AddExpense::where('add_expenses.admin_or_user_id', $userId)
            ->join('expenses', 'add_expenses.expense_id', '=', 'expenses.id')
            ->whereIn('expenses.expense_name', ['Job Assignment - Contractor', 'Job Assignment - Vendor'])
            ->whereDate('add_expenses.expense_date', '>=', $fromDate)
            ->whereDate('add_expenses.expense_date', '<=', $toDate)
            ->select(
                'add_expenses.id',
                'add_expenses.expense_date',
                'add_expenses.amount',
                'add_expenses.description',
                'expenses.expense_name',
                'expenses.category'
            )
            ->orderBy('add_expenses.expense_date', 'desc')
            ->get();

        $jobAssignmentExpenses = (float) $jobAssignmentRecords->sum('amount');

        // 3. Staff Salary / Payments from JournalVoucher
        $staffPaymentRecords = JournalVoucher::where('admin_or_user_id', $userId)
            ->where('voucher_type', 'payment')
            ->where('party_type', 'staff')
            ->whereDate('voucher_date', '>=', $fromDate)
            ->whereDate('voucher_date', '<=', $toDate)
            ->select('id', 'voucher_date', 'voucher_no', 'party_name', 'debit_amount', 'narration')
            ->orderBy('voucher_date', 'desc')
            ->get();

        $staffPayments = (float) $staffPaymentRecords->sum('debit_amount');

        // Combine all expense rows for display
        $expenseRows = [];
        foreach ($operatingExpenseRecords as $exp) {
            $isHome = str_contains(mb_strtolower(trim($exp->category ?? '')), 'home')
                || str_contains(mb_strtolower(trim($exp->expense_name ?? '')), 'home');
            $expenseRows[] = [
                'date' => Carbon::parse($exp->expense_date)->format('d M Y'),
                'sort_date' => $exp->expense_date,
                'type' => $isHome ? 'Home Expense' : 'Operating Expense',
                'is_home' => $isHome,
                'name' => $exp->expense_name,
                'description' => $exp->description ?: '-',
                'amount' => (float) $exp->amount,
            ];
        }
        foreach ($jobAssignmentRecords as $exp) {
            $expenseRows[] = [
                'date' => Carbon::parse($exp->expense_date)->format('d M Y'),
                'sort_date' => $exp->expense_date,
                'type' => 'Job Assignment',
                'name' => $exp->expense_name,
                'description' => $exp->description ?: '-',
                'amount' => (float) $exp->amount,
            ];
        }
        foreach ($staffPaymentRecords as $sp) {
            $expenseRows[] = [
                'date' => Carbon::parse($sp->voucher_date)->format('d M Y'),
                'sort_date' => $sp->voucher_date,
                'type' => 'Staff Payment',
                'name' => $sp->party_name ?: ('Staff Voucher #' . $sp->voucher_no),
                'description' => $sp->narration ?: '-',
                'amount' => (float) $sp->debit_amount,
            ];
        }
        usort($expenseRows, function ($a, $b) {
            return strcmp($b['sort_date'], $a['sort_date']);
        });

        $totalExpenses = $operatingExpenses + $jobAssignmentExpenses + $staffPayments;
        $netProfit = $grossProfit - $totalExpenses;
        $netMarginPct = $effectiveNetSale > 0 ? ($netProfit / $effectiveNetSale) * 100 : 0.0;

        $summary = [
            'invoice_count' => count($invoiceRows),
            'total_gross_sale' => $totalGrossSale,
            'total_discount' => $totalDiscount,
            'total_net_sale' => $totalNetSale,
            'total_sale_returns' => $totalSaleReturns,
            'effective_net_sale' => $effectiveNetSale,
            'total_cost' => $totalCostOfGoods,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'operating_expenses' => $operatingExpenses,
            'business_operating_expenses' => $businessOperatingExpenses,
            'home_expenses' => $homeExpenses,
            'job_assignment_expenses' => $jobAssignmentExpenses,
            'staff_payments' => $staffPayments,
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
            'net_margin_pct' => $netMarginPct,
            'has_unmatched_cost' => $hasAnyUnmatchedCost,
        ];

        return view('admin_panel.reports.profit_loss_report', compact(
            'fromDate',
            'toDate',
            'saleType',
            'summary',
            'invoiceRows',
            'productSummary',
            'expenseRows'
        ));
    }
}
