<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\LocalSale;
use App\Models\Product;
use App\Models\Vendor;
use App\Models\VendorLedger;
use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LocalSaleController extends Controller
{
    public function local_sale(Request $request)
    {
        $userId = Auth::id();
        $cloneEstimate = null;

        if ($request->filled('clone_from_estimate')) {
            $cloneEstimate = LocalSale::where('admin_or_user_id', $userId)
                ->where('id', $request->clone_from_estimate)
                ->first();
        }

        $customerBalances = CustomerLedger::where('admin_or_user_id', $userId)
            ->orderBy('id', 'asc')
            ->pluck('closing_balance', 'customer_id');

        return view('admin_panel.local_sale.add_sale', [
            'Customers' => Customer::where('admin_or_user_id', $userId)->get(),
            'customerBalances' => $customerBalances,
            'Vendors' => Vendor::where('admin_or_user_id', $userId)->get(),
            'Accounts' => Account::all(),
            'cloneEstimate' => $cloneEstimate,
        ]);
    }

    public function store_local_sale(Request $request)
    {
        $userId = Auth::id();

        $rules = [
            'item_name' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
            'net_amount' => 'required|numeric|min:0.01',
        ];

        if ($request->sale_type !== 'estimate') {
            $rules['party_type'] = 'required|in:customer,vendor,walkin';
            $rules['customer_id'] = 'required_if:party_type,customer|nullable';
            $rules['vendor_id'] = 'required_if:party_type,vendor|nullable';
            $rules['walkin_name'] = 'required_if:party_type,walkin|nullable|string';
            $rules['walkin_phone'] = 'required_if:party_type,walkin|nullable|string';
            $rules['walkin_address'] = 'required_if:party_type,walkin|nullable|string';
        }

        $request->validate($rules);

        DB::beginTransaction();

        try {
            $rawItemIds = $request->item_id;
            $rawItems = $request->item_name;
            $rawHeights = $request->height;
            $rawWidths = $request->width;
            $rawUnits = $request->unit;
            $rawQtys = $request->qty;
            $rawManualSqft = $request->manual_sqft;
            $rawRates = $request->rate;
            $rawAmounts = $request->amount;

            // Filter out indices where item_name is empty
            $filteredIndices = [];
            foreach ($rawItems as $index => $item) {
                if (!empty($item)) {
                    $filteredIndices[] = $index;
                }
            }

            // Reconstruct arrays based on filtered indices
            $itemIds = [];
            $items = [];
            $heights = [];
            $widths = [];
            $units = [];
            $qtys = [];
            $manualSqfts = [];
            $rates = [];
            $amounts = [];
            $manualFlags = [];

            foreach ($filteredIndices as $i) {
                $itemIds[] = $rawItemIds[$i] ?? null;
                $items[] = $rawItems[$i];
                $heights[] = $rawHeights[$i] ?? null;
                $widths[] = $rawWidths[$i] ?? null;
                $units[] = $rawUnits[$i] ?? null;
                $qtys[] = $rawQtys[$i] ?? null;
                $manualSqfts[] = $rawManualSqft[$i] ?? null;
                $rates[] = $rawRates[$i] ?? null;
                $amounts[] = floatval($rawAmounts[$i] ?? 0);
                $manualFlags[] = !empty($rawHeights[$i] ?? null) || !empty($rawWidths[$i] ?? null);
            }

            // Recalculate totals based on filtered items
            $grossTotal = array_sum($amounts);
            $grossDiscount = floatval($request->gross_discount ?? 0);
            $netAmount = $grossTotal - $grossDiscount;

            $partyType = $request->party_type;
            $saleType = $request->sale_type ?? 'sale';
            $advance = floatval($request->advance_amount ?? 0);
            $remaining = $netAmount - $advance;

            if ($partyType === 'walkin' && $saleType === 'sale') {
                $advance = $netAmount;
                $remaining = 0;
            }

            $saleData = [
                'admin_or_user_id' => $userId,
                'estimate_id' => $request->estimate_id,
                'sale_type' => $request->sale_type ?? 'estimate',
                'invoice_number' => LocalSale::generateSaleInvoiceNo(),
                'sale_date' => $request->sale_date ?? now(),

                'party_type' => $partyType,
                'customer_id' => $partyType === 'customer' ? $request->customer_id : null,
                'vendor_id' => $partyType === 'vendor' ? $request->vendor_id : null,

                'customer_shopname' => $partyType === 'walkin' ? $request->walkin_name : null,
                'customer_phone' => $partyType === 'walkin' ? $request->walkin_phone : null,
                'customer_address' => $partyType === 'walkin' ? $request->walkin_address : null,

                'item' => json_encode($items),
                'height' => json_encode($heights),
                'width' => json_encode($widths),
                'unit' => json_encode($units),
                'qty' => json_encode($qtys),
                'manual_sqft' => json_encode($manualSqfts),
                'rate' => json_encode($rates), // Added rate also
                'amount' => json_encode($amounts),

                'grand_total' => $grossTotal,
                'discount_value' => $grossDiscount,
                'net_amount' => $netAmount,
                'advance_amount' => $advance,
                'remaining_amount' => $remaining,
                'account_id' => $request->account_id,
                'split_payments' => $this->parseSplitPayments($request),
                'job_status' => ($request->sale_type === 'sale') ? 'completed' : 'pending',
                'delivery_date' => ($request->sale_type === 'sale') ? null : $request->delivery_date,
                'notify_days_before' => ($request->sale_type === 'sale') ? 0 : ($request->notify_days_before ?? 2),
            ];

            if ($this->hasCostPriceColumn()) {
                $saleData['cost_price'] = json_encode($this->snapshotItemCosts($items, $itemIds));
            }

            $sale = LocalSale::create($saleData);

            // Automatically record stock-out entries & create accounting entries if it's a direct Sale
            if ($request->sale_type === 'sale') {
                // Pre-validate stock
                foreach ($items as $index => $itemName) {
                    if (!empty($itemName)) {
                        if (!empty($manualFlags[$index])) {
                            continue; // manual rows are exempt from stock validation
                        }
                        $productModel = Product::where('item_name', $itemName)->first();
                        if (!$productModel) {
                            continue;
                        }
                        $avail = floatval($productModel->initial_stock ?? 0);
                        $qty = floatval($qtys[$index] ?? 0);
                        
                        if ($qty > $avail) {
                            throw new \Exception("Quantity ({$qty}) for product \"{$itemName}\" exceeds Available Stock ({$avail}).");
                        }
                    }
                }

                foreach ($items as $index => $itemName) {
                    if (empty($itemName)) {
                        continue;
                    }
                    if (!empty($manualFlags[$index])) {
                        continue; // no stock-out for manual rows
                    }
                    $productId = isset($itemIds[$index]) ? intval($itemIds[$index]) : null;
                    $productModel = null;
                    if ($productId) {
                        $productModel = Product::find($productId);
                    }
                    if (!$productModel) {
                        $productModel = Product::where('item_name', $itemName)->first();
                    }

                    if ($productModel) {
                        $openingStock = floatval($productModel->initial_stock ?? 0);
                        $usedStock = floatval($qtys[$index] ?? 0);
                        $closingStock = max($openingStock - $usedStock, 0);

                        // Create StockOut record (new entry)
                        \App\Models\StockOut::create([
                            'admin_or_user_id' => $userId,
                            'product_id' => $productModel->id,
                            'local_sales_id' => $sale->id,
                            'current_stock' => $openingStock,      // Opening Stock
                            'close_stock' => $closingStock,         // Closing Stock (Remaining)
                            'total_stock' => $usedStock,           // Used Stock
                            'reason' => 'Sale - ' . $sale->invoice_number,
                            'stock_out_date' => $sale->sale_date,
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'created_at' => \Carbon\Carbon::now(),
                            'updated_at' => \Carbon\Carbon::now(),
                        ]);

                        // Update product's initial_stock
                        $productModel->initial_stock = $closingStock;
                        $productModel->save();
                    }
                }

            }

            // Create Journal Voucher (receipt) + account ledger entry for the sale/booking
            if (($request->sale_type === 'sale' || $request->sale_type === 'booking') && $advance > 0) {
                $partyName = $sale->party_name ?? 'Walk-in';
                $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');

                $voucherDate = $request->sale_date ?? now();
                $partyId = $partyType === 'customer' ? $request->customer_id : ($partyType === 'vendor' ? $request->vendor_id : null);
                $referenceType = 'local_sale';
                $referenceId = $sale->id;
                $narration = 'Sale - ' . $sale->invoice_number . ' (' . $partyName . ')';

                $splitPayments = $this->parseSplitPayments($request);

                if (!empty($splitPayments)) {
                    // One Journal Voucher (receipt) per payment account
                    foreach ($splitPayments as $sp) {
                        $accountId = $sp['account_id'] ?? null;
                        $amount = floatval($sp['amount'] ?? 0);
                        if (!$accountId || $amount <= 0) {
                            continue;
                        }
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $accountId,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $voucherDate,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyId,
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => $amount,
                            'payment_method' => 'cash',
                            'reference_type' => $referenceType,
                            'reference_id' => $referenceId,
                            'narration' => $narration . ' - ' . ($sp['account_name'] ?? ''),
                            'status' => 'approved',
                        ]);
                    }
                } elseif ($request->account_id) {
                    // Fallback: single account
                    \App\Models\JournalVoucher::create([
                        'admin_or_user_id' => $userId,
                        'account_id' => $request->account_id,
                        'voucher_no' => $voucherNo,
                        'voucher_date' => $voucherDate,
                        'voucher_type' => 'receipt',
                        'party_type' => $jvPartyType,
                        'party_id' => $partyId,
                        'party_name' => $partyName,
                        'account_head' => 'Sale',
                        'debit_amount' => 0,
                        'credit_amount' => $advance,
                        'payment_method' => 'cash',
                        'reference_type' => $referenceType,
                        'reference_id' => $referenceId,
                        'narration' => $narration,
                        'status' => 'approved',
                    ]);
                }
            }

            // Update Customer Ledger: Previous + Remaining = New Closing
            if ($partyType === 'customer' && $remaining > 0 && ($request->sale_type !== 'estimate')) {
                // Fetch or Create Ledger
                $ledger = CustomerLedger::where('customer_id', $request->customer_id)
                    ->where('admin_or_user_id', $userId)
                    ->first();

                if (!$ledger) {
                   $ledger = new CustomerLedger();
                   $ledger->customer_id = $request->customer_id;
                   $ledger->admin_or_user_id = $userId;
                   $ledger->opening_balance = 0;
                   $ledger->previous_balance = 0;
                }
                
                $ledger->closing_balance += $remaining;
                $ledger->save();
            }

            if ($partyType === 'vendor' && $remaining > 0 && ($request->sale_type !== 'estimate')) {
                $ledger = VendorLedger::where('vendor_id', $request->vendor_id)
                    ->where('admin_or_user_id', $userId)
                    ->first();

                 if (!$ledger) {
                   $ledger = new VendorLedger();
                   $ledger->vendor_id = $request->vendor_id;
                   $ledger->admin_or_user_id = $userId;
                   $ledger->opening_balance = 0;
                   $ledger->previous_balance = 0;
                }

                $ledger->closing_balance -= $remaining; // Vendors usually imply payable, logic might differ but keeping existing
                $ledger->save();
            }

            DB::commit();

            // Open thermal receipt (auto-print) right after saving
            return redirect()->route('local.sale.receipt', $sale->id)->with('autoprint', 1);

        } catch (\Throwable $e) {
            DB::rollBack();

            return back()->with('error', $e->getMessage());
        }
    }

    public function all_local_sale(Request $request)
    {
        if (! Auth::check()) {
            return redirect()->back();
        }

        $authUser = Auth::user();
        $userType = $authUser->usertype;
        $userIdentify = $authUser->identify;
        $userName = $authUser->name;

        $query = $request->q ?? null;

        $baseQuery = LocalSale::with(['customer', 'vendor']);

        if ($userType === 'salesman') {
            $baseQuery->where('Saleman', $userName)
                      ->where('identify', $userIdentify);
        } else {
            $baseQuery->where('admin_or_user_id', $authUser->id);
        }

        if ($query) {
            $baseQuery->where(function($q) use ($query) {
                $q->where('invoice_number', 'like', "%{$query}%")
                  ->orWhere('customer_shopname', 'like', "%{$query}%")
                  ->orWhere('customer_phone', 'like', "%{$query}%")
                  ->orWhere('item', 'like', "%{$query}%");

                // Search related customer
                $q->orWhereHas('customer', function($qc) use ($query) {
                    $qc->where('customer_name', 'like', "%{$query}%")
                       ->orWhere('shop_name', 'like', "%{$query}%");
                });

                // Search related vendor
                $q->orWhereHas('vendor', function($qv) use ($query) {
                    $qv->where('Party_name', 'like', "%{$query}%");
                });
            });
        }

        $Sales = $baseQuery->orderBy('id', 'desc')->paginate(30)->withQueryString();

        $Customers = Customer::where('admin_or_user_id', $authUser->id)->orderBy('customer_name')->get();
        $Vendors   = Vendor::where('admin_or_user_id', $authUser->id)->orderBy('Party_name')->get();
        $Products  = Product::where('admin_or_user_id', $authUser->id)->orderBy('item_name')->get();

        return view('admin_panel.local_sale.all_sale', compact('Sales', 'query', 'Customers', 'Vendors', 'Products'));
    }

    public function deliveryNotifications()
    {
        if (! Auth::check()) {
            return redirect()->back();
        }

        $userId = Auth::id();

        // Get all orders with delivery dates that are pending or in-progress
        $orders = LocalSale::whereNotNull('delivery_date')
            ->whereNotIn('job_status', ['completed', 'ready'])
            ->where('admin_or_user_id', $userId)
            ->with('customer')
            ->get()
            ->filter(function($sale) {
                $deliveryDate = \Carbon\Carbon::parse($sale->delivery_date);
                $notifyDate = $deliveryDate->subDays($sale->notify_days_before ?? 2);
                // Show orders from notification date onwards
                return \Carbon\Carbon::now()->greaterThanOrEqualTo($notifyDate);
            });

        return view('admin_panel.notifications.delivery_notifications', compact('orders'));
    }

    public function show_local_sale($id)
    {
        if (Auth::check()) {
            $sale = LocalSale::with(['customer', 'vendor'])->findOrFail($id);

            $party = new \stdClass();
            $ledger_info = new \stdClass();
            
            // Defaut Values
            $current_ledger_balance = 0;
            $invoice_effect_amount = ($sale->sale_type === 'estimate') ? 0 : $sale->remaining_amount; // The amount that hits the ledger

            // 1. Customer
            if ($sale->party_type == 'customer' && $sale->customer) {
                $party->name = $sale->customer->customer_name;
                $party->address = $sale->customer->address;
                $party->phone = $sale->customer->phone_number;
                $party->label = "Customer";
                
                $ledger = \DB::table('customer_ledgers')->where('customer_id', $sale->customer_id)->first();
                $actual_ledger_balance = $ledger->closing_balance ?? 0;
                
                if ($sale->sale_type === 'estimate') {
                    $previous_balance = $actual_ledger_balance;
                    $current_ledger_balance = $actual_ledger_balance + $sale->remaining_amount;
                } else {
                    $current_ledger_balance = $actual_ledger_balance;
                    $previous_balance = $current_ledger_balance - $sale->remaining_amount;
                }

                $ledger_info->type = 'receivable'; // We are to receive
                $ledger_info->previous_balance = $previous_balance;
                $ledger_info->current_balance = $current_ledger_balance;
                $ledger_info->label_prev = "Previous Receivable";
                $ledger_info->label_curr = "Total Receivable";
                $ledger_info->operator = '+';
            } 
            // 2. Vendor
            elseif ($sale->party_type == 'vendor' && $sale->vendor) {
                $party->name = $sale->vendor->Party_name;
                $party->address = $sale->vendor->Party_address;
                $party->phone = $sale->vendor->Party_phone;
                $party->label = "Vendor / Dealer";
                
                $ledger = \DB::table('vendor_ledgers')->where('vendor_id', $sale->vendor_id)->first();
                $actual_ledger_balance = $ledger->closing_balance ?? 0;

                // For Vendor: We Pay. Logic: Previous - Bill = Closing (Since we sold to them, we owe less)
                if ($sale->sale_type === 'estimate') {
                    $previous_balance = $actual_ledger_balance;
                    $current_ledger_balance = $actual_ledger_balance - $sale->remaining_amount;
                } else {
                    $current_ledger_balance = $actual_ledger_balance;
                    $previous_balance = $current_ledger_balance + $sale->remaining_amount;
                }

                $ledger_info->type = 'payable'; // We are to pay
                $ledger_info->previous_balance = $previous_balance;
                $ledger_info->current_balance = $current_ledger_balance;
                $ledger_info->label_prev = "Previous Payable";
                $ledger_info->label_curr = "Net Payable";
                $ledger_info->operator = '-';
            } 
            // 3. Walk-in / Others (Treat like Customer)
            else {
                $party->name = $sale->customer_shopname ?? 'Walk-in Customer';
                $party->address = $sale->customer_address ?? 'N/A';
                $party->phone = $sale->customer_phone ?? 'N/A';
                $party->label = "Walk-in Party";
                
                // Walkin doesn't have a stored ledger usually, assumes just this bill
                $previous_balance = 0;
                $current_ledger_balance = $sale->remaining_amount;

                $ledger_info->type = 'receivable';
                $ledger_info->previous_balance = 0;
                $ledger_info->current_balance = $current_ledger_balance;
                $ledger_info->label_prev = "Previous Balance";
                $ledger_info->label_curr = "Balance Due";
                $ledger_info->operator = '+';
            }

            $jobOrders = \App\Models\JobOrder::where('sale_id', $id)->with(['salesman', 'contractor'])->get();

            return view('admin_panel.local_sale.show_sale', compact('sale', 'party', 'ledger_info', 'jobOrders'));
        }
        return redirect()->back();
    }

    /**
     * Build standardised $party and $ledger_info for a local sale.
     * Shared by A4 invoice, thermal receipt and sale details.
     */
    private function resolvePartyAndLedger(LocalSale $sale): array
    {
        $party = new \stdClass();
        $ledger_info = new \stdClass();

        // Default Values
        $current_ledger_balance = 0;
        $invoice_effect_amount = ($sale->sale_type === 'estimate') ? 0 : $sale->remaining_amount;

        // 1. Customer
        if ($sale->party_type == 'customer' && $sale->customer) {
            $party->name = $sale->customer->customer_name;
            $party->business_name = $sale->customer->business_name ?? $sale->customer->customer_name;
            $party->address = $sale->customer->address;
            $party->phone = $sale->customer->phone_number;
            $party->label = "Customer";

            $ledger = \DB::table('customer_ledgers')->where('customer_id', $sale->customer_id)->first();
            $current_ledger_balance = $ledger->closing_balance ?? 0;

            $previous_balance = $current_ledger_balance - $invoice_effect_amount;

            $ledger_info->type = 'receivable';
            $ledger_info->previous_balance = $previous_balance;
            $ledger_info->current_balance = $current_ledger_balance;
            $ledger_info->label_prev = "Previous Receivable";
            $ledger_info->label_curr = "Total Receivable";
            $ledger_info->operator = '+';
        }
        // 2. Vendor/Contractor
        elseif ($sale->party_type == 'vendor' && $sale->vendor) {
            $party->name = $sale->vendor->business_name ?? $sale->vendor->name;
            $party->business_name = $sale->vendor->business_name;
            $party->address = $sale->vendor->address;
            $party->phone = $sale->vendor->phone_number;
            $party->label = "Vendor";

            $ledger = \DB::table('vendor_ledgers')->where('vendor_id', $sale->vendor_id)->first();
            $current_ledger_balance = $ledger->closing_balance ?? 0;

            $previous_balance = $current_ledger_balance + $invoice_effect_amount;

            $ledger_info->type = 'payable';
            $ledger_info->previous_balance = $previous_balance;
            $ledger_info->current_balance = $current_ledger_balance;
            $ledger_info->label_prev = "Previous Payable";
            $ledger_info->label_curr = "Total Payable";
            $ledger_info->operator = '-';
        }
        // Default fallback
        else {
            $party->name = $sale->customer_shopname ?? "Walk-in Customer";
            $party->business_name = $sale->customer_shopname ?? "Walk-in Customer";
            $party->address = $sale->customer_address ?? "N/A";
            $party->phone = $sale->customer_phone ?? "N/A";
            $party->label = "Customer";

            $ledger_info->previous_balance = 0;
            $ledger_info->current_balance = $sale->remaining_amount;
            $ledger_info->label_prev = "Previous Balance";
            $ledger_info->label_curr = "Total Balance";
            $ledger_info->operator = '+';
        }

        return [$party, $ledger_info];
    }

    public function localsaleInvoice($id)
    {
        $sale = LocalSale::with(['customer', 'vendor'])->findOrFail($id);

        [$party, $ledger_info] = $this->resolvePartyAndLedger($sale);

        return view('admin_panel.local_sale.invoice', compact('sale', 'party', 'ledger_info'));
    }

    public function localsaleReceipt($id)
    {
        $sale = LocalSale::with(['customer', 'vendor'])->findOrFail($id);

        [$party, $ledger_info] = $this->resolvePartyAndLedger($sale);

        return view('admin_panel.local_sale.thermal_receipt', compact('sale', 'party', 'ledger_info'));
    }

    public function localsaleGatePass($id)
    {
        $sale = LocalSale::with(['customer', 'vendor'])->findOrFail($id);

        [$party, $ledger_info] = $this->resolvePartyAndLedger($sale);

        return view('admin_panel.local_sale.gate_pass', compact('sale', 'party', 'ledger_info'));
    }

    public function delete_localsale($id)
    {
        $sale = LocalSale::findOrFail($id);
        $customerId = $sale->customer_id;
        $netAmount = $sale->net_amount;

        $categories = json_decode($sale->category) ?? [];
        $subcategories = json_decode($sale->subcategory) ?? [];
        $codes = json_decode($sale->code) ?? [];
        $items = json_decode($sale->item) ?? [];
        $sizes = json_decode($sale->size) ?? [];
        $cartonQtys = json_decode($sale->carton_qty) ?? [];
        $pcs = json_decode($sale->pcs) ?? [];

        if ($sale->sale_type === 'sale') {
            $stockOuts = \App\Models\StockOut::where('local_sales_id', $sale->id)->get();
            foreach ($stockOuts as $so) {
                $productModel = Product::find($so->product_id);
                if ($productModel) {
                    $productModel->initial_stock += floatval($so->total_stock);
                    $productModel->save();
                }
                $so->delete();
            }

            // Delete the journal voucher linked to this sale
            \App\Models\JournalVoucher::where('admin_or_user_id', Auth::id())
                ->where('reference_type', 'local_sale')
                ->where('reference_id', $sale->id)
                ->delete();
        }

        $sale->forceDelete();

        if ($sale->sale_type !== 'estimate') {
            $remaining = floatval($sale->remaining_amount);
            if ($sale->party_type === 'customer' && $customerId) {
                $ledger = CustomerLedger::where('customer_id', $customerId)->latest()->first();
                if ($ledger) {
                    $ledger->closing_balance -= $remaining;
                    $ledger->save();
                }
            } elseif ($sale->party_type === 'vendor' && $sale->vendor_id) {
                $ledger = VendorLedger::where('vendor_id', $sale->vendor_id)->latest()->first();
                if ($ledger) {
                    $ledger->closing_balance += $remaining;
                    $ledger->save();
                }
            }
        }

        return redirect()->back()->with('success', 'Local Sale deleted successfully.');
    }

    public function localsaleEdit($id)
    {
        if (! Auth::id()) {
            return redirect()->back();
        }

        $userId = Auth::id();

        return view('admin_panel.local_sale.edit_sale', [
            'original' => LocalSale::findOrFail($id),
            'Customers' => Customer::where('admin_or_user_id', $userId)->get(),
            'Vendors' => Vendor::where('admin_or_user_id', $userId)->get(),
            'Accounts' => \App\Models\Account::where('status', true)->get(),
        ]);
    }

    public function localsaleupdate(Request $request, $id)
    {
        if (! Auth::id()) {
            return redirect()->back();
        }

        $sale = LocalSale::findOrFail($id);
        $oldRemaining = floatval($sale->remaining_amount);
        $oldType = $sale->sale_type;
        $newType = $request->sale_type ?? $oldType;
        $userId = Auth::id();

        DB::beginTransaction();

        try {
            $netAmount = floatval($request->net_amount ?? 0);
            $advance = floatval($request->advance_amount ?? 0);
            $remaining = $netAmount - $advance;
            $partyType = $request->party_type;

            if ($partyType === 'walkin' && $newType === 'sale') {
                $advance = $netAmount;
                $remaining = 0;
            }

            // Walk-in: store directly on the sale row
            if ($partyType === 'walkin') {
                $sale->customer_shopname = $request->walkin_name;
                $sale->customer_phone    = $request->walkin_phone;
                $sale->customer_address  = $request->walkin_address;
            } else {
                $sale->customer_shopname = null;
                $sale->customer_phone    = null;
                $sale->customer_address  = null;
            }

            // 1. Stock / StockOut adjustments
            // Revert old stock if the previous state was a completed Sale
            if ($oldType === 'sale') {
                $stockOuts = \App\Models\StockOut::where('local_sales_id', $sale->id)->get();
                foreach ($stockOuts as $so) {
                    $productModel = Product::find($so->product_id);
                    if ($productModel) {
                        $productModel->initial_stock += floatval($so->total_stock);
                        $productModel->save();
                    }
                    $so->delete();
                }
            }

            // Now, if the new type is a Sale, record new StockOut entries
            $items = $request->item_name ?? [];
            $qtys = $request->qty ?? [];
            $updHeights = $request->height ?? [];
            $updWidths = $request->width ?? [];
            if ($newType === 'sale') {
                foreach ($items as $index => $itemName) {
                    if (!empty($itemName)) {
                        if (!empty($updHeights[$index] ?? null) || !empty($updWidths[$index] ?? null)) {
                            continue; // no stock-out for manual rows
                        }
                        $productModel = Product::where('item_name', $itemName)->first();
                        if ($productModel) {
                            $openingStock = floatval($productModel->initial_stock ?? 0);
                            $usedStock = floatval($qtys[$index] ?? 0);
                            $closingStock = max($openingStock - $usedStock, 0);

                            // Create StockOut record (new entry with description)
                            \App\Models\StockOut::create([
                                'admin_or_user_id' => $userId,
                                'product_id' => $productModel->id,
                                'local_sales_id' => $sale->id,
                                'current_stock' => $openingStock,
                                'close_stock' => $closingStock,
                                'total_stock' => $usedStock,
                                'reason' => 'Sale - ' . ($sale->invoice_number ?? $sale->id),
                                'stock_out_date' => $sale->sale_date,
                                'reference_type' => 'local_sale',
                                'reference_id' => $sale->id,
                                'created_at' => \Carbon\Carbon::now(),
                                'updated_at' => \Carbon\Carbon::now(),
                            ]);

                            // Deduct stock from product model
                            $productModel->initial_stock = $closingStock;
                            $productModel->save();
                        }
                    }
                }
            }

            // 2. Ledger Adjustments
            // Calculate unified change diff
            $ledgerDiff = 0;
            if ($oldType !== 'estimate') {
                $ledgerDiff -= $oldRemaining;
            }
            if ($newType !== 'estimate') {
                $ledgerDiff += $remaining;
            }

            if ($ledgerDiff != 0) {
                if ($partyType === 'customer' && $request->customer_id) {
                    $ledger = CustomerLedger::where('customer_id', $request->customer_id)
                        ->where('admin_or_user_id', $userId)
                        ->first();
                    if ($ledger) {
                        $ledger->increment('closing_balance', $ledgerDiff);
                    } else {
                        CustomerLedger::create([
                            'customer_id' => $request->customer_id,
                            'admin_or_user_id' => $userId,
                            'closing_balance' => $ledgerDiff,
                        ]);
                    }
                } elseif ($partyType === 'vendor' && $request->vendor_id) {
                    $ledger = VendorLedger::where('vendor_id', $request->vendor_id)
                        ->where('admin_or_user_id', $userId)
                        ->first();
                    if ($ledger) {
                        $ledger->decrement('closing_balance', $ledgerDiff); // Vendor is payable (opposite)
                    } else {
                        VendorLedger::create([
                            'vendor_id' => $request->vendor_id,
                            'admin_or_user_id' => $userId,
                            'closing_balance' => -$ledgerDiff,
                        ]);
                    }
                }
            }

            // 2b. Sync Journal Voucher for this sale
            $existingVouchers = \App\Models\JournalVoucher::where('admin_or_user_id', $userId)
                ->where('reference_type', 'local_sale')
                ->where('reference_id', $sale->id)
                ->get();

            $splitPayments = $this->parseSplitPayments($request);

            if (($newType === 'sale' || $newType === 'booking') && $advance > 0) {
                $partyName = $request->party_type === 'walkin'
                    ? ($request->walkin_name ?? 'Walk-in')
                    : ($sale->party_name ?? 'Walk-in');
                $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                $narration = 'Sale - ' . ($sale->invoice_number ?? $sale->id) . ' (' . $partyName . ')';

                if (!empty($splitPayments)) {
                    // Delete old vouchers (they will be recreated per current split rows)
                    foreach ($existingVouchers as $v) {
                        $v->delete();
                    }
                    foreach ($splitPayments as $sp) {
                        $accountId = $sp['account_id'] ?? null;
                        $amount = floatval($sp['amount'] ?? 0);
                        if (!$accountId || $amount <= 0) {
                            continue;
                        }
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $accountId,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $request->sale_date ?? $sale->sale_date,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyType === 'customer' ? $request->customer_id : ($partyType === 'vendor' ? $request->vendor_id : null),
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => $amount,
                            'payment_method' => 'cash',
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'narration' => $narration . ' - ' . ($sp['account_name'] ?? ''),
                            'status' => 'approved',
                        ]);
                    }
                } elseif ($request->account_id) {
                    if ($existingVouchers->isNotEmpty()) {
                        foreach ($existingVouchers as $v) {
                            $v->delete();
                        }
                    }
                    $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                    \App\Models\JournalVoucher::create([
                        'admin_or_user_id' => $userId,
                        'account_id' => $request->account_id ?? null,
                        'voucher_no' => $voucherNo,
                        'voucher_date' => $request->sale_date ?? $sale->sale_date,
                        'voucher_type' => 'receipt',
                        'party_type' => $jvPartyType,
                        'party_id' => $partyType === 'customer' ? $request->customer_id : ($partyType === 'vendor' ? $request->vendor_id : null),
                        'party_name' => $partyName,
                        'account_head' => 'Sale',
                        'debit_amount' => 0,
                        'credit_amount' => $advance,
                        'payment_method' => 'cash',
                        'reference_type' => 'local_sale',
                        'reference_id' => $sale->id,
                        'narration' => $narration,
                        'status' => 'approved',
                    ]);
                }
            } elseif ($existingVouchers->isNotEmpty()) {
                foreach ($existingVouchers as $v) {
                    $v->delete();
                }
            }

            // Filter out empty items from request arrays
            $rawItems = $request->item_name ?? [];
            $rawHeights = $request->height ?? [];
            $rawWidths = $request->width ?? [];
            $rawUnits = $request->unit ?? [];
            $rawQtys = $request->qty ?? [];
            $rawRates = $request->rate ?? [];
            $rawAmounts = $request->amount ?? [];

            $finalItems = [];
            $finalHeights = [];
            $finalWidths = [];
            $finalUnits = [];
            $finalQtys = [];
            $finalRates = [];
            $finalAmounts = [];

            foreach ($rawItems as $index => $itemName) {
                if (!empty($itemName)) {
                    $finalItems[] = $itemName;
                    $finalHeights[] = $rawHeights[$index] ?? 0;
                    $finalWidths[] = $rawWidths[$index] ?? 0;
                    $finalUnits[] = $rawUnits[$index] ?? '';
                    $finalQtys[] = $rawQtys[$index] ?? 1;
                    $finalRates[] = $rawRates[$index] ?? 0;
                    $finalAmounts[] = $rawAmounts[$index] ?? 0;
                }
            }

            // 3. Update the LocalSale model
            $updateData = [
                'party_type' => $request->party_type,
                'customer_id' => $request->customer_id,
                'vendor_id' => $request->vendor_id,
                'item' => json_encode($finalItems),
                'height' => json_encode($finalHeights),
                'width' => json_encode($finalWidths),
                'unit' => json_encode($finalUnits),
                'qty' => json_encode($finalQtys),
                'rate' => json_encode($finalRates),
                'amount' => json_encode($finalAmounts),
                'grand_total' => array_sum($finalAmounts),
                'discount_value' => $request->gross_discount ?? 0,
                'advance_amount' => $advance,
                'net_amount' => $netAmount,
                'remaining_amount' => $remaining,
                'sale_type' => $newType,
                'sale_date' => $request->sale_date ?? $sale->sale_date,
                'job_status' => ($newType === 'sale') ? 'completed' : (($oldType === 'sale') ? 'pending' : $sale->job_status),
                'delivery_date' => ($newType === 'sale') ? null : ($request->delivery_date ?? $sale->delivery_date),
                'notify_days_before' => ($newType === 'sale') ? 0 : ($request->notify_days_before ?? $sale->notify_days_before ?? 2),
                'account_id' => $request->account_id,
                'split_payments' => $this->parseSplitPayments($request),
            ];

            if ($this->hasCostPriceColumn()) {
                $existingCosts = ($oldType === 'sale' && !empty($sale->cost_price))
                    ? (json_decode($sale->cost_price, true) ?? [])
                    : [];
                $existingItems = json_decode($sale->item, true) ?? [];
                $newCosts = $this->snapshotItemCosts($finalItems);
                foreach ($finalItems as $idx => $itName) {
                    if (isset($existingItems[$idx]) && $existingItems[$idx] === $itName && isset($existingCosts[$idx])) {
                        $newCosts[$idx] = $existingCosts[$idx];
                    }
                }
                $updateData['cost_price'] = json_encode($newCosts);
            }

            $sale->update($updateData);

            DB::commit();

            // Open thermal receipt (auto-print) right after updating
            return redirect()->route('local.sale.receipt', $sale->id)->with('autoprint', 1);

        } catch (\Throwable $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }

    public function convert_localsale($id, $targetType)
    {
        if (!Auth::check()) {
            return redirect()->back()->with('error', 'Unauthorized');
        }

        if (!in_array($targetType, ['booking', 'sale'])) {
            return redirect()->back()->with('error', 'Invalid target type');
        }

        $sale = LocalSale::findOrFail($id);
        $userId = Auth::id();

        if ($sale->sale_type === 'sale') {
            return redirect()->back()->with('error', 'Cannot convert a completed sale');
        }
        if ($sale->sale_type === $targetType) {
            return redirect()->back()->with('error', 'Already in target state');
        }

        DB::beginTransaction();
        try {
            $oldType = $sale->sale_type;
            $remaining = floatval($sale->remaining_amount);
            $partyType = $sale->party_type;

            // 1. If target is booking (conversion: estimate -> booking)
            if ($targetType === 'booking') {
                if ($remaining > 0) {
                    if ($partyType === 'customer' && $sale->customer_id) {
                        $ledger = CustomerLedger::where('customer_id', $sale->customer_id)
                            ->where('admin_or_user_id', $userId)
                            ->first();

                        if (!$ledger) {
                            $ledger = new CustomerLedger();
                            $ledger->customer_id = $sale->customer_id;
                            $ledger->admin_or_user_id = $userId;
                            $ledger->opening_balance = 0;
                            $ledger->previous_balance = 0;
                        }
                        $ledger->closing_balance += $remaining;
                        $ledger->save();
                    } elseif ($partyType === 'vendor' && $sale->vendor_id) {
                        $ledger = VendorLedger::where('vendor_id', $sale->vendor_id)
                            ->where('admin_or_user_id', $userId)
                            ->first();

                        if (!$ledger) {
                            $ledger = new VendorLedger();
                            $ledger->vendor_id = $sale->vendor_id;
                            $ledger->admin_or_user_id = $userId;
                            $ledger->opening_balance = 0;
                            $ledger->previous_balance = 0;
                        }
                        $ledger->closing_balance -= $remaining;
                        $ledger->save();
                    }
                }

                // If they paid an advance, create receipt Journal Voucher if not exists
                if (floatval($sale->advance_amount) > 0) {
                    $existingJv = \App\Models\JournalVoucher::where('reference_type', 'local_sale')
                        ->where('reference_id', $sale->id)
                        ->first();
                    
                    if (!$existingJv) {
                        $partyName = $sale->party_name ?? 'Walk-in';
                        $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $sale->account_id ?? null,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $sale->sale_date,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyType === 'customer' ? $sale->customer_id : ($partyType === 'vendor' ? $sale->vendor_id : null),
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => floatval($sale->advance_amount),
                            'payment_method' => 'cash',
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'narration' => 'Sale - ' . ($sale->invoice_number ?? $sale->id) . ' (' . $partyName . ')',
                            'status' => 'approved',
                        ]);
                    }
                }

                $sale->update([
                    'sale_type' => 'booking'
                ]);
            }

            // 2. If target is sale (conversion: estimate -> sale, or booking -> sale)
            if ($targetType === 'sale') {
                // Pre-validate stock
                $convItems = json_decode($sale->item, true) ?? [];
                $convQtys = json_decode($sale->qty, true) ?? [];
                $convHeights = json_decode($sale->height, true) ?? [];
                $convWidths = json_decode($sale->width, true) ?? [];
                
                foreach ($convItems as $index => $itemName) {
                    if (!empty($itemName)) {
                        if (!empty($convHeights[$index] ?? null) || !empty($convWidths[$index] ?? null)) {
                            continue; // manual rows are exempt from stock validation
                        }
                        $productModel = Product::where('item_name', $itemName)->first();
                        if (!$productModel) {
                            continue;
                        }
                        $avail = floatval($productModel->initial_stock ?? 0);
                        $qty = floatval($convQtys[$index] ?? 0);
                        
                        if ($qty > $avail) {
                            throw new \Exception("Quantity ({$qty}) for product \"{$itemName}\" exceeds Available Stock ({$avail}). Cannot convert to Sale.");
                        }
                    }
                }

                // If it was an Estimate, the ledger was not updated. Update it now!
                if ($oldType === 'estimate') {
                    if ($remaining > 0) {
                        if ($partyType === 'customer' && $sale->customer_id) {
                            $ledger = CustomerLedger::where('customer_id', $sale->customer_id)
                                ->where('admin_or_user_id', $userId)
                                ->first();

                            if (!$ledger) {
                                $ledger = new CustomerLedger();
                                $ledger->customer_id = $sale->customer_id;
                                $ledger->admin_or_user_id = $userId;
                                $ledger->opening_balance = 0;
                                $ledger->previous_balance = 0;
                            }
                            $ledger->closing_balance += $remaining;
                            $ledger->save();
                        } elseif ($partyType === 'vendor' && $sale->vendor_id) {
                            $ledger = VendorLedger::where('vendor_id', $sale->vendor_id)
                                ->where('admin_or_user_id', $userId)
                                ->first();

                            if (!$ledger) {
                                $ledger = new VendorLedger();
                                $ledger->vendor_id = $sale->vendor_id;
                                $ledger->admin_or_user_id = $userId;
                                $ledger->opening_balance = 0;
                                $ledger->previous_balance = 0;
                            }
                            $ledger->closing_balance -= $remaining;
                            $ledger->save();
                        }
                    }
                }

                // Automatically record StockOut entries and update stock
                $items = json_decode($sale->item, true) ?? [];
                $qtys = json_decode($sale->qty, true) ?? [];
                $heightsOut = json_decode($sale->height, true) ?? [];
                $widthsOut = json_decode($sale->width, true) ?? [];

                foreach ($items as $index => $itemName) {
                    if (!empty($itemName)) {
                        if (!empty($heightsOut[$index] ?? null) || !empty($widthsOut[$index] ?? null)) {
                            continue; // no stock-out for manual rows
                        }
                        $productModel = Product::where('item_name', $itemName)->first();
                        if ($productModel) {
                            $openingStock = floatval($productModel->initial_stock ?? 0);
                            $usedStock = floatval($qtys[$index] ?? 0);
                            $closingStock = max($openingStock - $usedStock, 0);

                            // Create StockOut record (new entry with description)
                            \App\Models\StockOut::create([
                                'admin_or_user_id' => $userId,
                                'product_id' => $productModel->id,
                                'local_sales_id' => $sale->id,
                                'current_stock' => $openingStock,
                                'close_stock' => $closingStock,
                                'total_stock' => $usedStock,
                                'reason' => 'Sale - ' . ($sale->invoice_number ?? $sale->id),
                                'stock_out_date' => $sale->sale_date,
                                'reference_type' => 'local_sale',
                                'reference_id' => $sale->id,
                                'created_at' => \Carbon\Carbon::now(),
                                'updated_at' => \Carbon\Carbon::now(),
                            ]);

                            // Deduct stock from product model
                            $productModel->initial_stock = $closingStock;
                            $productModel->save();
                        }
                    }
                }

                // Create Journal Voucher (receipt) + account ledger entry for the converted sale if it doesn't exist
                if (floatval($sale->advance_amount) > 0) {
                    $existingJv = \App\Models\JournalVoucher::where('reference_type', 'local_sale')
                        ->where('reference_id', $sale->id)
                        ->first();
                    
                    if (!$existingJv) {
                        $partyName = $sale->party_name ?? 'Walk-in';
                        $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $sale->account_id ?? null,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $sale->sale_date,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyType === 'customer' ? $sale->customer_id : ($partyType === 'vendor' ? $sale->vendor_id : null),
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => floatval($sale->advance_amount),
                            'payment_method' => 'cash',
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'narration' => 'Sale - ' . ($sale->invoice_number ?? $sale->id) . ' (' . $partyName . ')',
                            'status' => 'approved',
                        ]);
                    }
                }

                $saleItems = json_decode($sale->item, true) ?? [];
                $convertData = [
                    'sale_type' => 'sale',
                    'job_status' => 'completed',
                    'delivery_date' => null,
                    'notify_days_before' => 0,
                ];
                if ($this->hasCostPriceColumn()) {
                    $convertData['cost_price'] = !empty($sale->cost_price) ? $sale->cost_price : json_encode($this->snapshotItemCosts($saleItems));
                }
                $sale->update($convertData);
            }

            DB::commit();
            return redirect()->back()->with('success', 'Sale converted successfully.');

        } catch (\Throwable $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function statusUpdateAjax(Request $request)
    {
        if (!Auth::check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'transaction_id' => 'required|exists:local_sales,id',
            'status' => 'required|in:booking,sale'
        ]);

        $userId = Auth::id();
        $targetType = $request->status;

        DB::beginTransaction();
        try {
            // Use lockForUpdate to prevent race conditions on the transaction object
            $sale = LocalSale::where('admin_or_user_id', $userId)
                ->where('id', $request->transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldType = $sale->sale_type;
            $remaining = floatval($sale->remaining_amount);
            $partyType = $sale->party_type;

            if ($sale->sale_type === 'sale') {
                return response()->json(['success' => false, 'message' => 'Cannot convert a completed sale'], 400);
            }
            if ($sale->sale_type === $targetType) {
                return response()->json(['success' => false, 'message' => 'Already in target state'], 400);
            }
            if ($targetType === 'sale' && $partyType === 'walkin' && $remaining > 0.01) {
                return response()->json([
                    'success' => false,
                    'message' => 'Walk-in booking has remaining balance (RS ' . number_format($remaining, 2) . '). Please use Update Invoice to collect the remaining payment and convert to Sale.'
                ], 400);
            }

            // 1. Target is booking
            if ($targetType === 'booking') {
                if ($remaining > 0) {
                    if ($partyType === 'customer' && $sale->customer_id) {
                        $ledger = CustomerLedger::where('customer_id', $sale->customer_id)
                            ->where('admin_or_user_id', $userId)
                            ->first();

                        if (!$ledger) {
                            $ledger = new CustomerLedger();
                            $ledger->customer_id = $sale->customer_id;
                            $ledger->admin_or_user_id = $userId;
                            $ledger->opening_balance = 0;
                            $ledger->previous_balance = 0;
                        }
                        $ledger->closing_balance += $remaining;
                        $ledger->save();
                    } elseif ($partyType === 'vendor' && $sale->vendor_id) {
                        $ledger = VendorLedger::where('vendor_id', $sale->vendor_id)
                            ->where('admin_or_user_id', $userId)
                            ->first();

                        if (!$ledger) {
                            $ledger = new VendorLedger();
                            $ledger->vendor_id = $sale->vendor_id;
                            $ledger->admin_or_user_id = $userId;
                            $ledger->opening_balance = 0;
                            $ledger->previous_balance = 0;
                        }
                        $ledger->closing_balance -= $remaining;
                        $ledger->save();
                    }
                }

                // If they paid an advance, create receipt Journal Voucher if not exists
                if (floatval($sale->advance_amount) > 0) {
                    $existingJv = \App\Models\JournalVoucher::where('reference_type', 'local_sale')
                        ->where('reference_id', $sale->id)
                        ->first();
                    
                    if (!$existingJv) {
                        $partyName = $sale->party_name ?? 'Walk-in';
                        $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $sale->account_id ?? null,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $sale->sale_date,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyType === 'customer' ? $sale->customer_id : ($partyType === 'vendor' ? $sale->vendor_id : null),
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => floatval($sale->advance_amount),
                            'payment_method' => 'cash',
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'narration' => 'Sale - ' . ($sale->invoice_number ?? $sale->id) . ' (' . $partyName . ')',
                            'status' => 'approved',
                        ]);
                    }
                }

                $sale->update([
                    'sale_type' => 'booking'
                ]);
            }

            // 2. Target is sale
            if ($targetType === 'sale') {
                if ($oldType === 'estimate') {
                    if ($remaining > 0) {
                        if ($partyType === 'customer' && $sale->customer_id) {
                            $ledger = CustomerLedger::where('customer_id', $sale->customer_id)
                                ->where('admin_or_user_id', $userId)
                                ->first();

                            if (!$ledger) {
                                $ledger = new CustomerLedger();
                                $ledger->customer_id = $sale->customer_id;
                                $ledger->admin_or_user_id = $userId;
                                $ledger->opening_balance = 0;
                                $ledger->previous_balance = 0;
                            }
                            $ledger->closing_balance += $remaining;
                            $ledger->save();
                        } elseif ($partyType === 'vendor' && $sale->vendor_id) {
                            $ledger = VendorLedger::where('vendor_id', $sale->vendor_id)
                                ->where('admin_or_user_id', $userId)
                                ->first();

                            if (!$ledger) {
                                $ledger = new VendorLedger();
                                $ledger->vendor_id = $sale->vendor_id;
                                $ledger->admin_or_user_id = $userId;
                                $ledger->opening_balance = 0;
                                $ledger->previous_balance = 0;
                            }
                            $ledger->closing_balance -= $remaining;
                            $ledger->save();
                        }
                    }
                }

                // Automatically record StockOut entries and update stock
                $items = json_decode($sale->item, true) ?? [];
                $qtys = json_decode($sale->qty, true) ?? [];

                foreach ($items as $index => $itemName) {
                    if (!empty($itemName)) {
                        // Use lockForUpdate to prevent race conditions on stock decrements
                        $productModel = Product::where('item_name', $itemName)
                            ->lockForUpdate()
                            ->first();

                        if ($productModel) {
                            $openingStock = floatval($productModel->initial_stock ?? 0);
                            $usedStock = floatval($qtys[$index] ?? 0);
                            
                            // Prevent negative stock levels
                            if ($openingStock < $usedStock) {
                                throw new \Exception("Insufficient stock for item: {$itemName}. Available: {$openingStock}, Required: {$usedStock}");
                            }

                            $closingStock = $openingStock - $usedStock;

                            // Create StockOut record (new entry with description)
                            \App\Models\StockOut::create([
                                'admin_or_user_id' => $userId,
                                'product_id' => $productModel->id,
                                'local_sales_id' => $sale->id,
                                'current_stock' => $openingStock,
                                'close_stock' => $closingStock,
                                'total_stock' => $usedStock,
                                'reason' => 'Sale - ' . ($sale->invoice_number ?? $sale->id),
                                'stock_out_date' => $sale->sale_date,
                                'reference_type' => 'local_sale',
                                'reference_id' => $sale->id,
                                'created_at' => \Carbon\Carbon::now(),
                                'updated_at' => \Carbon\Carbon::now(),
                            ]);

                            // Deduct stock from product model
                            $productModel->initial_stock = $closingStock;
                            $productModel->save();
                        }
                    }
                }

                // Create Journal Voucher (receipt) + account ledger entry for the converted sale if it doesn't exist
                if (floatval($sale->advance_amount) > 0) {
                    $existingJv = \App\Models\JournalVoucher::where('reference_type', 'local_sale')
                        ->where('reference_id', $sale->id)
                        ->first();
                    
                    if (!$existingJv) {
                        $partyName = $sale->party_name ?? 'Walk-in';
                        $jvPartyType = in_array($partyType, ['customer', 'vendor']) ? $partyType : 'other';
                        $voucherNo = \App\Models\JournalVoucher::generateVoucherNo('receipt');
                        \App\Models\JournalVoucher::create([
                            'admin_or_user_id' => $userId,
                            'account_id' => $sale->account_id ?? null,
                            'voucher_no' => $voucherNo,
                            'voucher_date' => $sale->sale_date,
                            'voucher_type' => 'receipt',
                            'party_type' => $jvPartyType,
                            'party_id' => $partyType === 'customer' ? $sale->customer_id : ($partyType === 'vendor' ? $sale->vendor_id : null),
                            'party_name' => $partyName,
                            'account_head' => 'Sale',
                            'debit_amount' => 0,
                            'credit_amount' => floatval($sale->advance_amount),
                            'payment_method' => 'cash',
                            'reference_type' => 'local_sale',
                            'reference_id' => $sale->id,
                            'narration' => 'Sale - ' . ($sale->invoice_number ?? $sale->id) . ' (' . $partyName . ')',
                            'status' => 'approved',
                        ]);
                    }
                }

                $saleItems = json_decode($sale->item, true) ?? [];
                $convertData = [
                    'sale_type' => 'sale',
                    'job_status' => 'completed',
                    'delivery_date' => null,
                    'notify_days_before' => 0,
                ];
                if ($this->hasCostPriceColumn()) {
                    $convertData['cost_price'] = !empty($sale->cost_price) ? $sale->cost_price : json_encode($this->snapshotItemCosts($saleItems));
                }
                $sale->update($convertData);
            }

            DB::commit();
            return response()->json(['success' => true, 'message' => 'Status updated successfully', 'sale_type' => $sale->sale_type]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * Parse split payment rows from the request into a normalized array.
     *
     * Expected request arrays: split_account_id[], split_amount[], split_account_name[]
     */
    protected function parseSplitPayments($request)
    {
        $result = [];

        // Prefer explicit JSON payload sent by the split-payment UI
        $json = $request->split_payments_json;
        if (!empty($json)) {
            $decoded = is_string($json) ? json_decode($json, true) : $json;
            if (is_array($decoded)) {
                foreach ($decoded as $row) {
                    $accountId = isset($row['account_id']) && $row['account_id'] !== '' ? intval($row['account_id']) : null;
                    $amount = floatval($row['amount'] ?? 0);
                    if (!$accountId || $amount <= 0) {
                        continue;
                    }
                    $account = \App\Models\Account::find($accountId);
                    $result[] = [
                        'account_id' => $accountId,
                        'account_name' => $row['account_name'] ?? ($account->name ?? ''),
                        'amount' => $amount,
                    ];
                }
                return $result;
            }
        }

        $ids = $request->split_account_id ?? [];
        $amounts = $request->split_amount ?? [];
        $names = $request->split_account_name ?? [];

        if (!is_array($ids)) {
            return $result;
        }

        foreach ($ids as $index => $id) {
            $accountId = $id !== null && $id !== '' ? intval($id) : null;
            $amount = floatval($amounts[$index] ?? 0);
            if (!$accountId || $amount <= 0) {
                continue;
            }
            $account = \App\Models\Account::find($accountId);
            $result[] = [
                'account_id' => $accountId,
                'account_name' => $names[$index] ?? ($account->name ?? ''),
                'amount' => $amount,
            ];
        }

        return $result;
    }

    protected function hasCostPriceColumn(): bool
    {
        static $exists = null;
        if ($exists === null) {
            $exists = Schema::hasColumn('local_sales', 'cost_price');
        }
        return $exists;
    }

    /**
     * Snapshot each sold item's wholesale_price at the time of sale so future purchase price changes
     * do not retroactively alter historical sale cost and profit.
     */
    protected function snapshotItemCosts(array $items, array $itemIds = []): array
    {
        $costs = [];
        foreach ($items as $idx => $itemName) {
            if (empty($itemName)) {
                $costs[] = 0;
                continue;
            }
            $product = null;
            if (!empty($itemIds[$idx])) {
                $product = Product::find(intval($itemIds[$idx]));
            }
            if (!$product) {
                $product = Product::where('item_name', $itemName)->first();
            }
            $costs[] = $product ? floatval($product->wholesale_price ?? 0) : 0;
        }
        return $costs;
    }
}