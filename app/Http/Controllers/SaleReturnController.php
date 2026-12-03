<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\CustomerLedger;
use App\Models\JournalVoucher;
use App\Models\LocalSale;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\VendorLedger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SaleReturnController extends Controller
{
    public function add_sale_return()
    {
        if (Auth::id()) {
            $accounts = Account::where('status', true)->orderBy('name')->get();
            if ($accounts->isEmpty()) {
                $accounts = Account::orderBy('name')->get();
            }

            return view('admin_panel.sale_return.add_sale_return', compact('accounts'));
        }

        return redirect()->back();
    }

    public function getSaleInvoices(Request $request)
    {
        $user = Auth::user();
        $saleType = $request->get('sale_type', 'customer');
        $date = $request->get('date'); // optional yyyy-mm-dd
        $search = trim($request->get('search', ''));

        if ($saleType === 'distributor') {
            $query = DB::table('sales')->where('admin_or_user_id', $user->id);
            if ($date) {
                $query->whereDate('sale_date', $date);
            }
            if ($search !== '') {
                $query->where('invoice_number', 'like', '%'.$search.'%');
            }

            $rows = $query->orderBy('id', 'desc')
                ->get(['id', 'invoice_number', 'item', 'distributor_id']);

            $result = collect($rows)->map(function ($row) {
                return [
                    'invoice_number' => $row->invoice_number,
                    'party_id' => $row->distributor_id ?? null,
                    'party_type' => 'distributor',
                    'party_name' => null,
                    'first_item' => null,
                    'label' => $row->invoice_number,
                ];
            })->unique('invoice_number')->values();
        } else {
            $query = LocalSale::with(['customer:id,customer_name', 'vendor:id,Party_name'])
                ->where('admin_or_user_id', $user->id);

            if ($date) {
                $query->whereDate('sale_date', $date);
            }
            if ($search !== '') {
                $query->where('invoice_number', 'like', '%'.$search.'%');
            }

            $rows = $query->orderBy('id', 'desc')
                ->get(['id', 'invoice_number', 'item', 'customer_id', 'vendor_id', 'party_type', 'customer_shopname']);

            $result = $rows->map(function ($row) {
                $partyType = $row->party_type ?: ($row->customer_id ? 'customer' : ($row->vendor_id ? 'vendor' : 'walkin'));
                $partyName = $row->party_name;
                $label = $partyType === 'walkin'
                    ? "{$row->invoice_number} — Walk-in ({$partyName})"
                    : "{$row->invoice_number} — {$partyName}";

                return [
                    'invoice_number' => $row->invoice_number,
                    'party_id' => $row->customer_id ?? $row->vendor_id ?? null,
                    'party_type' => $partyType,
                    'party_name' => $partyName,
                    'first_item' => null,
                    'label' => $label,
                ];
            })->unique('invoice_number')->values();
        }

        return response()->json($result);
    }

    public function fetchSaleDetails(Request $request)
    {
        $type = $request->input('sale_type');
        $invoiceNumber = $request->input('invoice_number');

        if (! $type || ! $invoiceNumber) {
            return response()->json([
                'success' => false,
                'message' => 'Sale type and invoice number are required.',
            ]);
        }

        if ($type === 'distributor') {
            $sale = Sale::with('distributor')->where('invoice_number', $invoiceNumber)->first();
        } elseif ($type === 'customer') {
            $sale = LocalSale::with(['customer', 'vendor'])->where('invoice_number', $invoiceNumber)->first();
        } else {
            return response()->json(['success' => false, 'message' => 'Invalid sale type.']);
        }

        if (! $sale) {
            return response()->json(['success' => false, 'message' => 'Sale details not found.']);
        }

        try {
            $createdAt = Carbon::parse($sale->created_at);
        } catch (\Exception $e) {
            $createdAt = null;
        }

        $items = json_decode($sale->item, true) ?? [];
        $rate = json_decode($sale->rate, true) ?? [];

        $partyType = $type === 'distributor'
            ? 'distributor'
            : ($sale->party_type ?: ($sale->customer_id ? 'customer' : ($sale->vendor_id ? 'vendor' : 'walkin')));

        $partyName = $type === 'distributor'
            ? ($sale->distributor->Customer ?? 'N/A')
            : $sale->party_name;

        $rows = [];
        $grandTotal = 0;
        $count = count($items);

        if ($type === 'customer') {
            $qtys = json_decode($sale->qty, true) ?? [];
            $units = json_decode($sale->unit, true) ?? [];
            $amounts = json_decode($sale->amount, true) ?? [];

            for ($index = 0; $index < $count; $index++) {
                $qtyVal = (float) ($qtys[$index] ?? 0);
                $rateVal = (float) ($rate[$index] ?? 0);
                $unitVal = $units[$index] ?? '';
                $itemTotal = (float) ($amounts[$index] ?? ($qtyVal * $rateVal));

                $grandTotal += $itemTotal;

                $rows[] = [
                    'invoice_number' => $sale->invoice_number,
                    'date' => $createdAt ? $createdAt->format('Y-m-d') : 'N/A',
                    'party_name' => $partyName,
                    'item' => $items[$index] ?? 'N/A',
                    'qty' => $qtyVal,
                    'unit' => $unitVal,
                    'rate' => $rateVal,
                    'item_total' => round($itemTotal, 2),
                ];
            }
        } else {
            $cartonQty = json_decode($sale->carton_qty, true) ?? [];
            $pcsQty = json_decode($sale->pcs, true) ?? [];
            $liter = json_decode($sale->liter, true) ?? [];
            $discount = json_decode($sale->discount, true) ?? [];
            $pcscarton = json_decode($sale->pcs_carton, true) ?? [];

            for ($index = 0; $index < $count; $index++) {
                $cartonQuantity = (float) ($cartonQty[$index] ?? 0);
                $pcsQuantity = (float) ($pcsQty[$index] ?? 0);
                $rateAmount = (float) ($rate[$index] ?? 0);
                $pcsPerCarton = (float) ($pcscarton[$index] ?? 0);
                $discountAmount = (float) ($discount[$index] ?? 0);
                $literQty = (float) ($liter[$index] ?? 0);

                $cartonTotal = $cartonQuantity * $rateAmount;
                $pcsTotal = 0;
                if ($pcsPerCarton > 0 && $pcsQuantity > 0) {
                    $ratePerPcs = $rateAmount / $pcsPerCarton;
                    $pcsTotal = $pcsQuantity * $ratePerPcs;
                }
                $itemTotal = $cartonTotal + $pcsTotal;

                $grandTotal += $itemTotal;

                $rows[] = [
                    'invoice_number' => $sale->invoice_number,
                    'date' => $createdAt ? $createdAt->format('Y-m-d') : 'N/A',
                    'party_name' => $partyName,
                    'item' => $items[$index] ?? 'N/A',
                    'carton_quantity' => $cartonQuantity,
                    'pcs_quantity' => $pcsQuantity,
                    'liter' => $literQty,
                    'rate' => $rateAmount,
                    'discount_amount' => $discountAmount,
                    'packing' => $pcsPerCarton,
                    'item_total' => round($itemTotal, 2),
                ];
            }
        }

        return response()->json([
            'success' => true,
            'sales' => $rows,
            'summary' => [
                'grand_total' => round($grandTotal, 2),
                'discount_value' => $sale->discount_value ?? 0,
                'scheme_value' => $sale->scheme_value ?? 0,
                'net_amount' => $sale->net_amount ?? 0,
            ],
            'party_id' => $type === 'distributor' ? $sale->distributor_id : ($sale->customer_id ?? $sale->vendor_id),
            'party_type' => $partyType,
            'party_name' => $partyName,
            'sale_paid_amount' => (float) ($sale->advance_amount ?? 0),
            'sale_net_amount' => (float) ($sale->net_amount ?? 0),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->all();

        $validator = Validator::make($data, [
            'sale_type' => 'required|string|in:customer,distributor',
            'party_id' => 'nullable',
            'invoice_number' => 'required|string',
            'refund_amount' => 'nullable|numeric|min:0',
            'refund_account_id' => 'nullable|integer|exists:accounts,id',
            'return_date' => 'nullable|date',
            'return_items' => 'required|array|min:1',
            'return_items.*.item_id' => 'nullable',
            'return_items.*.item_name' => 'required|string',
            'return_items.*.pcs_per_carton' => 'nullable|integer',
            'return_items.*.carton_qty' => 'nullable|integer|min:0',
            'return_items.*.pcs_qty' => 'nullable|integer|min:0',
            'return_items.*.rate' => 'required|numeric|min:0',
            'return_items.*.discount' => 'nullable|numeric|min:0',
            'return_items.*.total' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $user = Auth::user();
        $userId = $user->id;

        $items = collect($data['return_items']);
        $totalReturnAmount = round((float) $items->sum('total'), 2);
        $refundAmount = round((float) ($data['refund_amount'] ?? 0), 2);
        $refundAccountId = $data['refund_account_id'] ?? null;
        $returnDate = $data['return_date'] ?? now()->toDateString();

        if ($refundAmount > $totalReturnAmount + 0.01) {
            return response()->json(['success' => false, 'message' => 'Refund amount cannot exceed total return amount.'], 422);
        }

        if ($refundAmount > 0 && empty($refundAccountId)) {
            return response()->json(['success' => false, 'message' => 'Please select a Refund Account for the cash refund.'], 422);
        }

        $sale = null;
        $localSale = null;

        if ($data['sale_type'] === 'distributor') {
            if (empty($data['party_id'])) {
                return response()->json(['success' => false, 'message' => 'The party id field is required.'], 422);
            }
            $sale = Sale::with('distributor')->where('invoice_number', $data['invoice_number'])->first();
            $partyType = 'distributor';
            $partyId = $data['party_id'];
        } else {
            $localSale = LocalSale::with(['customer', 'vendor'])
                ->where('invoice_number', $data['invoice_number'])
                ->first();

            if (! $localSale) {
                return response()->json(['success' => false, 'message' => 'Selected sale invoice not found.'], 422);
            }

            $partyType = $localSale->party_type ?: ($localSale->customer_id ? 'customer' : ($localSale->vendor_id ? 'vendor' : 'walkin'));

            if ($partyType === 'walkin') {
                $partyId = null;
            } else {
                $partyId = ! empty($data['party_id'])
                    ? $data['party_id']
                    : ($partyType === 'vendor' ? $localSale->vendor_id : $localSale->customer_id);

                if (empty($partyId)) {
                    return response()->json(['success' => false, 'message' => 'The party id field is required.'], 422);
                }
            }
        }

        DB::beginTransaction();
        try {
            $saleReturn = SaleReturn::create([
                'admin_or_user_id' => $userId,
                'sale_type' => $data['sale_type'],
                'party_type' => $partyType,
                'party_id' => $partyId,
                'invoice_number' => $data['invoice_number'],
                'return_date' => $returnDate,
                'return_amount' => $totalReturnAmount,
                'item_ids' => $items->pluck('item_id')->filter()->implode(','),
                'item_names' => $items->pluck('item_name')->implode(','),
                'pcs_per_carton' => $items->pluck('pcs_per_carton')->implode(','),
                'carton_qty' => $items->pluck('carton_qty')->implode(','),
                'pcs_qty' => $items->pluck('pcs_qty')->implode(','),
                'rate' => $items->pluck('rate')->implode(','),
                'discount' => $items->pluck('discount')->implode(','),
                'total' => $items->pluck('total')->implode(','),
                'total_return_amount' => $totalReturnAmount,
            ]);

            if ($data['sale_type'] === 'distributor') {
                if ($sale) {
                    $sale->return_status = 1;
                    $sale->save();
                }

                $ledger = DB::table('distributor_ledgers')->where('distributor_id', $partyId)->first();
                if ($ledger) {
                    $newClosingBalance = ($ledger->closing_balance ?? 0) - $totalReturnAmount;
                    DB::table('distributor_ledgers')
                        ->where('distributor_id', $partyId)
                        ->update(['closing_balance' => $newClosingBalance]);
                }
            } else {
                $localSale->return_status = 1;
                $localSale->save();

                if ($partyType === 'vendor') {
                    VendorLedger::where('vendor_id', $partyId)
                        ->increment('closing_balance', $totalReturnAmount);
                } elseif ($partyType === 'customer') {
                    $ledger = CustomerLedger::firstOrCreate(
                        ['customer_id' => $partyId],
                        [
                            'admin_or_user_id' => $userId,
                            'opening_balance' => 0,
                            'previous_balance' => 0,
                            'closing_balance' => 0,
                        ]
                    );
                    $ledger->decrement('closing_balance', $totalReturnAmount);
                }
            }

            $voucher = null;
            if ($refundAmount > 0 && $refundAccountId) {
                $account = Account::find($refundAccountId);
                $paymentMethod = ($account && stripos($account->name, 'bank') !== false) ? 'bank' : 'cash';
                $partyName = $data['sale_type'] === 'distributor'
                    ? ($sale->distributor->Customer ?? 'Distributor')
                    : ($localSale->party_name ?? 'Walk-in');
                $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';

                $voucher = JournalVoucher::create([
                    'admin_or_user_id' => $userId,
                    'account_id' => $refundAccountId,
                    'voucher_no' => JournalVoucher::generateVoucherNo('payment'),
                    'voucher_date' => $returnDate,
                    'voucher_type' => 'payment',
                    'party_type' => $jvPartyType,
                    'party_id' => $partyId,
                    'party_name' => $partyName,
                    'account_head' => 'Sale Return',
                    'debit_amount' => $refundAmount,
                    'credit_amount' => 0,
                    'payment_method' => $paymentMethod,
                    'reference_type' => 'sale_return',
                    'reference_id' => $saleReturn->id,
                    'narration' => 'Sale Return Refund - '.$data['invoice_number'].' ('.$partyName.')',
                    'status' => 'approved',
                ]);

                if ($partyType === 'customer' && $partyId) {
                    CustomerLedger::where('customer_id', $partyId)
                        ->increment('closing_balance', $refundAmount);
                }
            }

            foreach ($items as $item) {
                $cartons = intval($item['carton_qty'] ?? 0);
                $pcs = intval($item['pcs_qty'] ?? 0);
                $itemName = $item['item_name'] ?? null;
                $itemId = $item['item_id'] ?? null;

                if ($user->usertype === 'distributor') {
                    $distId = $userId;
                    $q = DB::table('distributor_products')->where('distributor_id', $distId);
                    if ($itemId) {
                        $q->where('product_id', $itemId);
                    }
                    $returnQty = $pcs;
                    if ($returnQty > 0) {
                        $q->increment('quantity', $returnQty);
                    }
                } else {
                    $q = DB::table('products')->where('admin_or_user_id', $userId);
                    if ($itemId) {
                        $q->where('id', $itemId);
                    } elseif ($itemName) {
                        $q->where('item_name', $itemName);
                    }
                    $returnQty = $pcs;
                    if ($returnQty > 0) {
                        $q->increment('initial_stock', $returnQty);
                    }
                }
            }

            DB::commit();

            $message = 'Sale return recorded and stock updated successfully.';
            if ($voucher) {
                $message .= ' Cash refund voucher ('.$voucher->voucher_no.') created.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $saleReturn,
                'voucher_no' => $voucher?->voucher_no,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('SaleReturn store error: '.$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to save return. '.$e->getMessage()], 500);
        }
    }

    public function all_sale_return()
    {
        if (! Auth::id()) {
            return redirect()->back();
        }

        $userId = Auth::id();
        $salesReturns = SaleReturn::with(['distributor', 'customer', 'localSale.customer', 'localSale.vendor', 'journalVoucher'])
            ->where('admin_or_user_id', $userId)
            ->orderBy('id', 'desc')
            ->get();

        return view('admin_panel.sale_return.all_sale_return', compact('salesReturns'));
    }
}
