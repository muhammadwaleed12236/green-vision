@include('admin_panel.include.header_include')
<style>
    :root {
        --primary-blue: #3B82F6;
        --primary-blue-dark: #2563EB;
        --success-green: #10B981;
        --danger-red: #EF4444;
        --warning-yellow: #F59E0B;
        --purple: #8B5CF6;
        --indigo: #6366F1;
        --gray-600: #4B5563;
    }

    .page-header-custom {
        background: linear-gradient(135deg, #059669, #10B981);
        color: white;
        padding: 24px;
        border-radius: 15px;
        margin-bottom: 24px;
        box-shadow: 0 4px 15px rgba(16, 185, 129, 0.25);
    }

    .filter-card {
        background: white;
        border-radius: 12px;
        padding: 20px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
        margin-bottom: 24px;
    }

    .stat-box {
        background: white;
        border-radius: 12px;
        padding: 20px;
        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        border-left: 4px solid var(--primary-blue);
        height: 100%;
    }

    .stat-box.blue { border-left-color: var(--primary-blue); }
    .stat-box.orange { border-left-color: #F97316; }
    .stat-box.green { border-left-color: var(--success-green); }
    .stat-box.red { border-left-color: var(--danger-red); }

    .stat-box .stat-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
        color: white;
        flex-shrink: 0;
    }

    .stat-icon.blue { background: linear-gradient(135deg, #3B82F6, #2563EB); }
    .stat-icon.orange { background: linear-gradient(135deg, #F97316, #EA580C); }
    .stat-icon.green { background: linear-gradient(135deg, #10B981, #059669); }
    .stat-icon.red { background: linear-gradient(135deg, #EF4444, #DC2626); }

    .stat-value {
        font-size: 1.45rem;
        font-weight: 700;
        color: #1F2937;
    }

    .stat-label {
        font-size: 0.8rem;
        color: #6B7280;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        font-weight: 600;
    }

    .net-profit-banner {
        background: linear-gradient(135deg, #059669, #10B981);
        color: white;
        border-radius: 15px;
        padding: 24px 28px;
        margin-bottom: 24px;
        box-shadow: 0 4px 15px rgba(16, 185, 129, 0.25);
    }

    .net-profit-banner.is-loss {
        background: linear-gradient(135deg, #DC2626, #EF4444);
        box-shadow: 0 4px 15px rgba(239, 68, 68, 0.25);
    }

    .net-profit-amount {
        font-size: 2.2rem;
        font-weight: 800;
        line-height: 1.1;
    }

    .section-card {
        background: white;
        border-radius: 15px;
        padding: 22px;
        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        margin-bottom: 24px;
    }

    .table-custom th {
        background: #F8FAFC;
        color: #374151;
        font-weight: 600;
        border-bottom: 2px solid #E5E7EB;
        white-space: nowrap;
    }

    .table-custom td {
        vertical-align: middle;
    }

    .items-sold-cell {
        white-space: normal !important;
        min-width: 220px;
        max-width: 340px;
        word-break: break-word;
    }

    .items-sold-list {
        list-style: none;
        padding-left: 0;
        margin-bottom: 0;
    }

    .items-sold-list li {
        font-size: 0.82rem;
        line-height: 1.4;
        padding: 1px 0;
        white-space: normal !important;
    }

    .profit-positive { color: #059669; font-weight: 600; }
    .profit-negative { color: #DC2626; font-weight: 600; }

    @media print {
        .no-print, .sidebar, .header { display: none !important; }
        .page-wrapper { margin: 0 !important; padding: 0 !important; }
        .section-card, .stat-box, .net-profit-banner { box-shadow: none !important; border: 1px solid #ddd; }
    }
</style>

<div class="main-wrapper">
    @include('admin_panel.include.navbar_include')
    @include('admin_panel.include.admin_sidebar_include')

    <div class="page-wrapper">
        <div class="content container-fluid">

            <!-- Header -->
            <div class="page-header-custom d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h3 class="mb-1 fw-bold"><i class="fas fa-chart-line me-2"></i>Sales Profit &amp; Loss Report</h3>
                    <p class="mb-0 opacity-75">
                        Period: {{ \Carbon\Carbon::parse($fromDate)->format('d M Y') }} to {{ \Carbon\Carbon::parse($toDate)->format('d M Y') }}
                    </p>
                </div>
                <div class="no-print">
                    <button type="button" onclick="window.print()" class="btn btn-light fw-semibold">
                        <i class="fas fa-print me-1"></i> Print Report
                    </button>
                </div>
            </div>

            <!-- Filters -->
            <div class="filter-card no-print">
                <form method="GET" action="{{ route('profit-loss-report') }}" class="row g-3 align-items-end">
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label fw-semibold small text-muted">From Date</label>
                        <input type="date" name="from_date" id="from_date" class="form-control" value="{{ $fromDate }}">
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label fw-semibold small text-muted">To Date</label>
                        <input type="date" name="to_date" id="to_date" class="form-control" value="{{ $toDate }}">
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label fw-semibold small text-muted">Sale Type</label>
                        <select name="sale_type" class="form-select">
                            <option value="sale" {{ $saleType === 'sale' ? 'selected' : '' }}>Confirmed Sales Only</option>
                            <option value="all_confirmed" {{ $saleType === 'all_confirmed' ? 'selected' : '' }}>Sales + Bookings</option>
                        </select>
                    </div>
                    <div class="col-md-3 col-sm-6 d-flex gap-2">
                        <button type="submit" class="btn btn-success flex-grow-1 fw-semibold">
                            <i class="fas fa-filter me-1"></i> Apply
                        </button>
                        <a href="{{ route('profit-loss-report') }}" class="btn btn-outline-secondary" title="Reset">
                            <i class="fas fa-undo"></i>
                        </a>
                    </div>
                    <div class="col-12 pt-1">
                        <span class="small text-muted me-2">Quick Range:</span>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" onclick="setRange('today')">Today</button>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" onclick="setRange('month')">This Month</button>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="setRange('last_month')">Last Month</button>
                    </div>
                </form>
            </div>

            <!-- 4 KPI Cards -->
            <div class="row g-3 mb-4">
                <div class="col-xl-3 col-md-6">
                    <div class="stat-box blue d-flex align-items-center gap-3">
                        <div class="stat-icon blue"><i class="fas fa-shopping-cart"></i></div>
                        <div>
                            <div class="stat-label">Total Sales (Net)</div>
                            <div class="stat-value">Rs. {{ number_format($summary['effective_net_sale'], 2) }}</div>
                            <div class="small text-muted">
                                {{ $summary['invoice_count'] }} {{ $summary['invoice_count'] === 1 ? 'invoice' : 'invoices' }}
                                @if($summary['total_discount'] > 0)
                                    &bull; Disc: Rs. {{ number_format($summary['total_discount'], 0) }}
                                @endif
                                @if($summary['total_sale_returns'] > 0)
                                    &bull; Ret: Rs. {{ number_format($summary['total_sale_returns'], 0) }}
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6">
                    <div class="stat-box orange d-flex align-items-center gap-3">
                        <div class="stat-icon orange"><i class="fas fa-boxes"></i></div>
                        <div>
                            <div class="stat-label">Cost of Sold Items</div>
                            <div class="stat-value">Rs. {{ number_format($summary['total_cost'], 2) }}</div>
                            <div class="small text-muted">Based on product wholesale cost</div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6">
                    <div class="stat-box green d-flex align-items-center gap-3">
                        <div class="stat-icon green"><i class="fas fa-coins"></i></div>
                        <div>
                            <div class="stat-label">Gross Profit on Sales</div>
                            <div class="stat-value {{ $summary['gross_profit'] >= 0 ? 'text-success' : 'text-danger' }}">
                                Rs. {{ number_format($summary['gross_profit'], 2) }}
                            </div>
                            <div class="small text-muted">
                                Margin: {{ number_format($summary['gross_margin_pct'], 1) }}% (Sales &minus; Cost)
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-md-6">
                    <div class="stat-box red d-flex align-items-center gap-3">
                        <div class="stat-icon red"><i class="fas fa-file-invoice-dollar"></i></div>
                        <div>
                            <div class="stat-label">Total Expenses</div>
                            <div class="stat-value text-danger">Rs. {{ number_format($summary['total_expenses'], 2) }}</div>
                            <div class="small text-muted">
                                Op: {{ number_format($summary['business_operating_expenses'] ?? $summary['operating_expenses'], 0) }}
                                &bull; Job: {{ number_format($summary['job_assignment_expenses'], 0) }}
                                &bull; Staff: {{ number_format($summary['staff_payments'], 0) }}
                                @if(($summary['home_expenses'] ?? 0) > 0)
                                    &bull; <span class="text-warning-emphasis fw-semibold">Home: {{ number_format($summary['home_expenses'], 0) }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Net Profit Banner -->
            <div class="net-profit-banner {{ $summary['net_profit'] < 0 ? 'is-loss' : '' }}">
                <div class="row align-items-center">
                    <div class="col-md-7">
                        <div class="text-uppercase small fw-semibold opacity-75 mb-1">
                            {{ $summary['net_profit'] >= 0 ? 'Net Profit (After Expenses)' : 'Net Loss (After Expenses)' }}
                        </div>
                        <div class="net-profit-amount">
                            Rs. {{ number_format($summary['net_profit'], 2) }}
                        </div>
                        <div class="mt-2 small opacity-90">
                            Gross Profit (Rs. {{ number_format($summary['gross_profit'], 2) }})
                            &minus; Total Expenses (Rs. {{ number_format($summary['total_expenses'], 2) }})
                        </div>
                    </div>
                    <div class="col-md-5 text-md-end mt-3 mt-md-0">
                        <div class="d-inline-block bg-white bg-opacity-25 rounded-3 px-4 py-2">
                            <div class="small opacity-75">Net Profit Margin</div>
                            <div class="fs-4 fw-bold">{{ number_format($summary['net_margin_pct'], 2) }}%</div>
                        </div>
                    </div>
                </div>
            </div>

            @if($summary['has_unmatched_cost'])
            <div class="alert alert-warning d-flex align-items-center mb-4" role="alert">
                <i class="fas fa-exclamation-triangle me-2"></i>
                <div>
                    Some line items were entered manually without a matching product in the catalog, so their purchase cost is counted as Rs. 0.00.
                </div>
            </div>
            @endif

            <!-- Detailed Breakdown Tabs -->
            <div class="section-card">
                <ul class="nav nav-tabs mb-3" id="profitReportTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active fw-semibold" id="invoices-tab" data-bs-toggle="tab" data-bs-target="#invoices-pane" type="button" role="tab">
                            <i class="fas fa-receipt me-1"></i> Invoice-wise Profit ({{ count($invoiceRows) }})
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link fw-semibold" id="products-tab" data-bs-toggle="tab" data-bs-target="#products-pane" type="button" role="tab">
                            <i class="fas fa-box me-1"></i> Product-wise Profit ({{ count($productSummary) }})
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link fw-semibold" id="expenses-tab" data-bs-toggle="tab" data-bs-target="#expenses-pane" type="button" role="tab">
                            <i class="fas fa-money-bill-wave me-1"></i> Expenses Subtracted ({{ count($expenseRows) }})
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="profitReportTabsContent">
                    <!-- Tab 1: Invoice-wise Profit -->
                    <div class="tab-pane fade show active" id="invoices-pane" role="tabpanel">
                        <div class="table-responsive">
                            <table class="table table-hover table-custom align-middle">
                                <thead>
                                    <tr>
                                        <th>Invoice #</th>
                                        <th>Date</th>
                                        <th>Party</th>
                                        <th>Items Sold</th>
                                        <th class="text-end">Sale (Net)</th>
                                        <th class="text-end">Item Cost</th>
                                        <th class="text-end">Profit</th>
                                        <th class="text-end">Margin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($invoiceRows as $row)
                                    <tr>
                                        <td>
                                            <a href="{{ route('local.sale.invoice', $row['id']) }}" target="_blank" class="fw-semibold text-primary text-decoration-none">
                                                {{ $row['invoice_number'] }}
                                            </a>
                                            <div class="small text-muted">{{ $row['sale_type'] }}</div>
                                        </td>
                                        <td>{{ $row['sale_date'] }}</td>
                                        <td>
                                            <div class="fw-medium">{{ $row['party_name'] }}</div>
                                            <div class="small text-muted">{{ $row['party_type'] }}</div>
                                        </td>
                                        <td class="items-sold-cell">
                                            @if(!empty($row['items_list']))
                                                <ul class="items-sold-list">
                                                    @foreach($row['items_list'] as $itemLabel)
                                                        <li>&bull; {{ $itemLabel }}</li>
                                                    @endforeach
                                                </ul>
                                            @else
                                                <span class="small text-muted">-</span>
                                            @endif
                                            @if($row['has_unmatched'])
                                                <span class="badge bg-warning text-dark mt-1">Manual item</span>
                                            @endif
                                        </td>
                                        <td class="text-end fw-semibold">
                                            Rs. {{ number_format($row['net_sale'], 2) }}
                                            @if($row['discount'] > 0)
                                                <div class="small text-muted">Disc: {{ number_format($row['discount'], 2) }}</div>
                                            @endif
                                        </td>
                                        <td class="text-end text-muted">Rs. {{ number_format($row['cost'], 2) }}</td>
                                        <td class="text-end {{ $row['profit'] >= 0 ? 'profit-positive' : 'profit-negative' }}">
                                            Rs. {{ number_format($row['profit'], 2) }}
                                        </td>
                                        <td class="text-end">
                                            <span class="badge {{ $row['margin_pct'] >= 0 ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' }}">
                                                {{ number_format($row['margin_pct'], 1) }}%
                                            </span>
                                        </td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="8" class="text-center text-muted py-4">
                                            No sales found for the selected date range.
                                        </td>
                                    </tr>
                                    @endforelse
                                </tbody>
                                @if(count($invoiceRows) > 0)
                                <tfoot class="table-light fw-bold">
                                    <tr>
                                        <td colspan="4" class="text-end">TOTAL:</td>
                                        <td class="text-end">Rs. {{ number_format($summary['total_net_sale'], 2) }}</td>
                                        <td class="text-end">Rs. {{ number_format($summary['total_cost'], 2) }}</td>
                                        <td class="text-end {{ ($summary['total_net_sale'] - $summary['total_cost']) >= 0 ? 'profit-positive' : 'profit-negative' }}">
                                            Rs. {{ number_format($summary['total_net_sale'] - $summary['total_cost'], 2) }}
                                        </td>
                                        <td class="text-end">{{ number_format($summary['gross_margin_pct'], 1) }}%</td>
                                    </tr>
                                </tfoot>
                                @endif
                            </table>
                        </div>
                    </div>

                    <!-- Tab 2: Product-wise Profit -->
                    <div class="tab-pane fade" id="products-pane" role="tabpanel">
                        <div class="table-responsive">
                            <table class="table table-hover table-custom align-middle">
                                <thead>
                                    <tr>
                                        <th>Product / Item</th>
                                        <th class="text-end">Qty Sold</th>
                                        <th class="text-end">Total Sale</th>
                                        <th class="text-end">Total Cost</th>
                                        <th class="text-end">Profit</th>
                                        <th class="text-end">Margin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($productSummary as $prod)
                                    @php
                                        $pMargin = $prod['sale_amount'] > 0 ? ($prod['profit'] / $prod['sale_amount']) * 100 : 0;
                                    @endphp
                                    <tr>
                                        <td class="fw-medium">
                                            {{ $prod['item_name'] }}
                                            @if(!$prod['has_cost'])
                                                <span class="badge bg-warning text-dark ms-1">No cost price</span>
                                            @endif
                                        </td>
                                        <td class="text-end">{{ rtrim(rtrim(number_format($prod['qty'], 2), '0'), '.') }}</td>
                                        <td class="text-end fw-semibold">Rs. {{ number_format($prod['sale_amount'], 2) }}</td>
                                        <td class="text-end text-muted">Rs. {{ number_format($prod['cost_amount'], 2) }}</td>
                                        <td class="text-end {{ $prod['profit'] >= 0 ? 'profit-positive' : 'profit-negative' }}">
                                            Rs. {{ number_format($prod['profit'], 2) }}
                                        </td>
                                        <td class="text-end">{{ number_format($pMargin, 1) }}%</td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            No product sales found for the selected date range.
                                        </td>
                                    </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Tab 3: Expenses Subtracted -->
                    <div class="tab-pane fade" id="expenses-pane" role="tabpanel">
                        <div class="row g-3 mb-3">
                            <div class="col-md-3">
                                <div class="p-3 rounded bg-light border">
                                    <div class="small text-muted">Operating / General Expenses</div>
                                    <div class="fs-5 fw-bold text-danger">Rs. {{ number_format($summary['business_operating_expenses'] ?? $summary['operating_expenses'], 2) }}</div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 rounded bg-warning-subtle border border-warning">
                                    <div class="small text-muted">Home Expenses (Alag)</div>
                                    <div class="fs-5 fw-bold text-warning-emphasis">Rs. {{ number_format($summary['home_expenses'] ?? 0, 2) }}</div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 rounded bg-light border">
                                    <div class="small text-muted">Job Assignment Expenses</div>
                                    <div class="fs-5 fw-bold text-danger">Rs. {{ number_format($summary['job_assignment_expenses'], 2) }}</div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 rounded bg-light border">
                                    <div class="small text-muted">Staff Salaries / Payments</div>
                                    <div class="fs-5 fw-bold text-danger">Rs. {{ number_format($summary['staff_payments'], 2) }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="btn-group btn-group-sm" role="group" aria-label="Expense Filter">
                                <button type="button" class="btn btn-outline-secondary active" onclick="filterExpenseRows('all', this)">All Expenses</button>
                                <button type="button" class="btn btn-outline-secondary" onclick="filterExpenseRows('business', this)">Business Only</button>
                                <button type="button" class="btn btn-outline-warning text-dark" onclick="filterExpenseRows('home', this)">Home Expense Only</button>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover table-custom align-middle">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Type</th>
                                        <th>Expense / Staff</th>
                                        <th>Description</th>
                                        <th class="text-end">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($expenseRows as $exp)
                                    <tr class="expense-item-row" data-is-home="{{ !empty($exp['is_home']) ? '1' : '0' }}" data-amount="{{ $exp['amount'] }}">
                                        <td>{{ $exp['date'] }}</td>
                                        <td><span class="badge bg-secondary-subtle text-dark">{{ $exp['type'] }}</span></td>
                                        <td class="fw-medium">{{ $exp['name'] }}</td>
                                        <td class="text-muted small">{{ $exp['description'] }}</td>
                                        <td class="text-end text-danger fw-semibold">Rs. {{ number_format($exp['amount'], 2) }}</td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-4">
                                            No expenses recorded for the selected date range.
                                        </td>
                                    </tr>
                                    @endforelse
                                </tbody>
                                @if(count($expenseRows) > 0)
                                <tfoot class="table-light fw-bold">
                                    <tr>
                                        <td colspan="4" class="text-end">TOTAL EXPENSES:</td>
                                        <td class="text-end text-danger" id="expense-table-total">Rs. {{ number_format($summary['total_expenses'], 2) }}</td>
                                    </tr>
                                </tfoot>
                                @endif
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<script>
    function setRange(type) {
        const fromInput = document.getElementById('from_date');
        const toInput = document.getElementById('to_date');
        const now = new Date();
        const fmt = d => d.toISOString().split('T')[0];

        if (type === 'today') {
            fromInput.value = fmt(now);
            toInput.value = fmt(now);
        } else if (type === 'month') {
            const first = new Date(now.getFullYear(), now.getMonth(), 1);
            fromInput.value = fmt(first);
            toInput.value = fmt(now);
        } else if (type === 'last_month') {
            const first = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            const last = new Date(now.getFullYear(), now.getMonth(), 0);
            fromInput.value = fmt(first);
            toInput.value = fmt(last);
        }
        fromInput.closest('form').submit();
    }

    function filterExpenseRows(mode, btn) {
        document.querySelectorAll('[aria-label="Expense Filter"] button').forEach(b => b.classList.remove('active'));
        if (btn) btn.classList.add('active');

        let visibleTotal = 0;
        document.querySelectorAll('.expense-item-row').forEach(row => {
            const isHome = row.getAttribute('data-is-home') === '1';
            const show = mode === 'all' || (mode === 'home' && isHome) || (mode === 'business' && !isHome);
            row.style.display = show ? '' : 'none';
            if (show) {
                visibleTotal += parseFloat(row.getAttribute('data-amount') || '0');
            }
        });

        const totalEl = document.getElementById('expense-table-total');
        if (totalEl) {
            totalEl.textContent = 'Rs. ' + visibleTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }
</script>

@include('admin_panel.include.footer_include')
