{{-- resources/views/admin_panel/sale_return/sale_return_form.blade.php --}}
@include('admin_panel.include.header_include')

<div class="main-wrapper">
    @include('admin_panel.include.navbar_include')
    @include('admin_panel.include.admin_sidebar_include')

    <div class="page-wrapper">
        <div class="content">
            <div class="page-header d-flex justify-content-between align-items-center">
                <div class="page-title">
                    <h4>Sale Return Management</h4>
                    <h6>Manage Sale Return Efficiently</h6>
                </div>
            </div>

            <div class="card p-4">
                <div class="card-body">
                    <form action="{{ route('sale-return.store') }}" method="POST" id="sale-return-form">
                        @csrf
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label for="sale_type" class="form-label">Select Sale Type</label>
                                @if(Auth::check() && Auth::user()->usertype === 'admin')
                                    <select class="form-select" id="sale_type" name="sale_type" required>
                                        <option value="">-- Select Sale Type --</option>
                                        <option value="customer" selected>Local Customer Sale</option>
                                    </select>
                                @elseif(Auth::check() && Auth::user()->usertype === 'distributor')
                                    <select class="form-select" id="sale_type" name="sale_type" required>
                                        <option value="">-- Select Sale Type --</option>
                                        <option value="customer" selected>Local Customer Sale</option>
                                    </select>
                                @endif
                            </div>

                            <div class="col-md-4">
                                <label for="invoice_date" class="form-label">Filter by Date</label>
                                <input type="date" id="invoice_date" class="form-control" name="invoice_date" />
                                <small class="text-muted">Leave empty to show all invoices</small>
                            </div>

                            <div class="col-md-4">
                                <label for="invoice_number" class="form-label">Invoice (Number — Shop — Item)</label>
                                <select class="form-select" id="invoice_number" name="invoice_number" required>
                                    <option value="">-- Select Invoice Number --</option>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="party_display" class="form-label">Party / Customer</label>
                                <input type="text" class="form-control" id="party_display" readonly placeholder="Auto-filled when invoice is selected">
                                <input type="hidden" id="party_id" name="party_id">
                                <input type="hidden" id="party_type_detected" value="">
                            </div>

                            <div class="col-md-6 d-flex align-items-end justify-content-end">
                                <div>
                                    <button type="button" class="btn btn-success me-2" id="searchSale">
                                        <i class="fa fa-search"></i> Search
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="refreshInvoices">
                                        <i class="fa fa-sync"></i> Refresh Invoices
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Static Table for Displaying Sale Data -->
                        <div id="sale-details-section" class="mt-4">
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle mb-0" id="sale-return-table">
                                    <thead id="return-table-thead">
                                        <tr class="text-center">
                                            <th>Product Name</th>
                                            <th>Original Qty</th>
                                            <th>Unit</th>
                                            <th>Price/unit</th>
                                            <th>Total Amount</th>
                                            <th>Return Qty</th>
                                            <th>Return Amount</th>
                                        </tr>
                                    </thead>

                                    <tbody id="return-table-body" class="text-center align-middle">
                                        {{-- Rows will be generated dynamically via JS --}}
                                    </tbody>
                                </table>
                            </div>

                            <div class="row g-3 mt-3 align-items-start">
                                <div id="walkin-refund-section" class="col-lg-6 col-md-12" style="display: none;">
                                    <div class="p-3 border rounded bg-light">
                                        <h6 class="mb-1 text-primary" id="refund-section-title">Cash Refund (Journal Voucher)</h6>
                                        <small class="text-muted d-block mb-2" id="refund-section-subtitle">Creates a Payment Journal Voucher from the selected account.</small>
                                        <div class="row g-2">
                                            <div class="col-sm-6">
                                                <label for="refund_account_id" class="form-label form-label-sm mb-1">Refund Account</label>
                                                <select class="form-select form-select-sm" id="refund_account_id" name="refund_account_id">
                                                    <option value="">-- Select Account --</option>
                                                    @foreach($accounts as $account)
                                                        <option value="{{ $account->id }}" {{ stripos($account->name, 'cash') !== false ? 'data-default-cash="1"' : '' }}>
                                                            {{ $account->name }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="col-sm-6">
                                                <label for="refund_amount" class="form-label form-label-sm mb-1">Cash Refund Amount</label>
                                                <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="refund_amount" name="refund_amount" value="0.00">
                                                <small class="text-muted" id="refund-amount-hint" style="font-size: 0.75rem;">Set 0 if no cash refund</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-lg-5 col-md-12 ms-auto">
                                    <table class="table table-bordered table-sm mb-0 sale-summary-table">
                                        <tbody class="fw-bold">
                                            <tr>
                                                <td class="text-end">Gross Amount:</td>
                                                <td class="text-end" id="grossAmount" style="width: 130px;">0.00</td>
                                            </tr>
                                            <tr>
                                                <td class="text-end">Discount Amount:</td>
                                                <td class="text-end" id="discountAmount">0.00</td>
                                            </tr>
                                            <tr>
                                                <td class="text-end">Scheme Amount:</td>
                                                <td class="text-end" id="schemeAmount">0.00</td>
                                            </tr>
                                            <tr>
                                                <td class="text-end">Net Amount:</td>
                                                <td class="text-end" id="netAmount">0.00</td>
                                            </tr>
                                            <tr class="total-return-row">
                                                <td class="text-end">Total Return Amount:</td>
                                                <td class="text-end" id="totalReturnAmount">0.00</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end mt-3">
                                <button type="submit" class="btn btn-primary" id="submitReturn">Submit Return</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

        </div>
    </div>
</div>

@include('admin_panel.include.footer_include')

<!-- Styles -->
<style>
    .table th,
    .table td {
        vertical-align: middle !important;
    }

    .form-control-plaintext {
        background-color: #f1f1f1;
        text-align: center;
        font-weight: bold;
    }

    .sale-summary-table td {
        background-color: #f9f9f9;
        color: #212529;
        padding: 0.45rem 0.75rem;
    }

    .sale-summary-table tr.total-return-row td {
        background-color: #ffe5e5;
        color: #b30000;
        font-size: 1rem;
    }

    #walkin-refund-section > div {
        border-color: #dee2e6 !important;
    }
</style>

<!-- Scripts: jQuery + page logic -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<!-- Add these two libraries -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jQuery-slimScroll/1.3.8/jquery.slimscroll.min.js"></script>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function () {
        let refundManuallyEdited = false;

        function escapeAttr(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }

        function setPartyInfo(partyId, partyType, partyName) {
            $('#party_id').val(partyId || '');
            $('#party_type_detected').val(partyType || '');

            if (partyType === 'walkin') {
                $('#party_display').val('Walk-in' + (partyName ? ' (' + partyName + ')' : ''));
                $('#refund-section-title').text('Walk-in Cash Refund (Journal Voucher)');
                $('#refund-section-subtitle').text('Creates a Payment Journal Voucher from the selected account.');
                $('#refund-amount-hint').text('Set 0 if no cash refund');
                $('#walkin-refund-section').show();
                if (!$('#refund_account_id').val()) {
                    let cashOpt = $('#refund_account_id option[data-default-cash="1"]').first();
                    if (cashOpt.length) {
                        $('#refund_account_id').val(cashOpt.val());
                    }
                }
            } else if (partyType === 'customer' && partyId) {
                let label = partyName ? (partyName + ' (ID: ' + partyId + ')') : ('ID: ' + partyId);
                $('#party_display').val(label);
                $('#refund-section-title').text('Customer Cash Refund (Optional - Journal Voucher)');
                $('#refund-section-subtitle').text('Leave 0 to adjust Customer Ledger only, or enter amount to pay Cash/Bank refund.');
                $('#refund-amount-hint').text('0 = adjust ledger only');
                $('#walkin-refund-section').show();
                $('#refund_amount').val('0.00');
            } else if (partyId) {
                let label = partyName ? (partyName + ' (ID: ' + partyId + ')') : ('ID: ' + partyId);
                $('#party_display').val(label);
                $('#walkin-refund-section').hide();
                $('#refund_amount').val('0.00');
                $('#refund_account_id').val('');
            } else {
                $('#party_display').val('');
                $('#walkin-refund-section').hide();
                $('#refund_amount').val('0.00');
                $('#refund_account_id').val('');
            }
        }

        function updateTotalReturnAmount() {
            let totalReturnAmount = 0;
            $('.return-amount').each(function () {
                totalReturnAmount += parseFloat($(this).val()) || 0;
            });
            $('#totalReturnAmount').text(totalReturnAmount.toFixed(2));

            if ($('#party_type_detected').val() === 'walkin' && !refundManuallyEdited) {
                $('#refund_amount').val(totalReturnAmount.toFixed(2));
            }
        }

        // Load invoices for the initial sale_type (if set)
        function loadInvoices() {
            let saleType = $('#sale_type').val() || 'customer';
            let date = $('#invoice_date').val() || '';

            $('#invoice_number').html('<option value="">Loading...</option>');

            $.ajax({
                url: '{{ route("get-sale-invoices") }}',
                type: 'GET',
                data: { sale_type: saleType, date: date },
                success: function (data) {
                    let options = '<option value="">-- Select Invoice Number --</option>';
                    if (Array.isArray(data) && data.length) {
                        $.each(data, function (i, inv) {
                            options += `<option value="${escapeAttr(inv.invoice_number)}" data-party-id="${escapeAttr(inv.party_id)}" data-party-type="${escapeAttr(inv.party_type)}" data-party-name="${escapeAttr(inv.party_name)}" data-first-item="${escapeAttr(inv.first_item)}">${escapeAttr(inv.label)}</option>`;
                        });
                    } else {
                        options = '<option value="">No invoices found</option>';
                    }
                    $('#invoice_number').html(options).trigger('change');
                },
                error: function () {
                    $('#invoice_number').html('<option value="">Failed to load</option>');
                }
            });
        }

        // Initial load
        loadInvoices();

        // When sale type or date changes -> reload invoices
        $('#sale_type, #invoice_date').on('change', loadInvoices);
        $('#refreshInvoices').on('click', loadInvoices);

        // When invoice selected, auto-fill party info if present
        $('#invoice_number').on('change', function () {
            let sel = $(this).find('option:selected');
            refundManuallyEdited = false;
            setPartyInfo(
                sel.attr('data-party-id') || '',
                sel.attr('data-party-type') || '',
                sel.attr('data-party-name') || ''
            );
        });

        $('#refund_amount').on('input', function () {
            refundManuallyEdited = true;
        });

        // Search and show sale details
        $('#searchSale').on('click', function () {
            let saleType = $('#sale_type').val();
            let invoiceNumber = $('#invoice_number').val();

            if (!saleType) {
                alert('Please select Sale Type.');
                return;
            }

            if (!invoiceNumber) {
                alert('Please select an Invoice Number.');
                return;
            }

            $.ajax({
                url: '{{ route("fetch-sale-details") }}',
                type: 'GET',
                data: { sale_type: saleType, invoice_number: invoiceNumber },
                success: function (response) {
                    if (!response.success) {
                        alert(response.message || 'No sale details found.');
                        return;
                    }

                    let theadHTML = '';
                    let tableHTML = '';
                    let grossAmount = 0;

                    if (saleType === 'customer') {
                        theadHTML = `
                            <tr class="text-center">
                                <th>Product Name</th>
                                <th>Original Qty</th>
                                <th>Unit</th>
                                <th>Price/unit</th>
                                <th>Total Amount</th>
                                <th style="width: 15%;">Return Qty</th>
                                <th style="width: 15%;">Return Amount</th>
                            </tr>
                        `;

                        $.each(response.sales, function (index, sale) {
                            let rate = parseFloat(sale.rate) || 0;
                            let itemAmount = parseFloat(sale.item_total) || 0;
                            grossAmount += itemAmount;

                            let itemID = sale.item_id ? sale.item_id : '';

                            tableHTML += `<tr data-item-id="${itemID}">
                                <td>${sale.item}</td>
                                <td class="text-center">${sale.qty}</td>
                                <td class="text-center">${sale.unit}</td>
                                <td class="text-center">${parseFloat(rate).toFixed(2)}</td>
                                <td class="text-end">${parseFloat(itemAmount).toFixed(2)}</td>
                                <td><input type="number" min="0" max="${sale.qty}" class="form-control return-pcs-qty" data-index="${index}" data-rate="${rate}" value="0"></td>
                                <td><input type="number" step="0.01" class="form-control return-amount" value="0"></td>
                            </tr>`;
                        });
                    } else {
                        theadHTML = `
                            <tr class="text-center">
                                <th>Product Name</th>
                                <th>Pcs/Carton</th>
                                <th>Carton Qty</th>
                                <th>Pcs Qty</th>
                                <th>Liter</th>
                                <th>Rate</th>
                                <th>Discount</th>
                                <th>Total</th>
                                <th style="width: 12%;">Return Carton Qty</th>
                                <th style="width: 12%;">Return Pcs Qty</th>
                                <th style="width: 15%;">Return Amount</th>
                            </tr>
                        `;

                        $.each(response.sales, function (index, sale) {
                            let rate = parseFloat(sale.rate) || 0;
                            let itemAmount = parseFloat(sale.item_total) || 0;
                            grossAmount += itemAmount;

                            let itemID = sale.item_id ? sale.item_id : '';

                            tableHTML += `<tr data-item-id="${itemID}">
                                <td>${sale.item}</td>
                                <td class="text-center">${sale.packing}</td>
                                <td class="text-center">${sale.carton_quantity}</td>
                                <td class="text-center">${sale.pcs_quantity}</td>
                                <td class="text-center">${sale.liter ?? ''}</td>
                                <td class="text-center">${parseFloat(rate).toFixed(2)}</td>
                                <td class="text-center">${parseFloat(sale.discount_amount || 0).toFixed(2)}</td>
                                <td class="text-end">${parseFloat(itemAmount).toFixed(2)}</td>
                                <td><input type="number" min="0" max="${sale.carton_quantity}" class="form-control return-carton-qty" data-index="${index}" data-rate="${rate}" value="0"></td>
                                <td><input type="number" min="0" max="${sale.pcs_quantity}" class="form-control return-pcs-qty" data-index="${index}" data-rate="${rate}" value="0"></td>
                                <td><input type="number" step="0.01" class="form-control return-amount" value="0"></td>
                            </tr>`;
                        });
                    }

                    $('#return-table-thead').html(theadHTML);
                    $('#return-table-body').html(tableHTML);

                    $('#grossAmount').text(grossAmount.toFixed(2));
                    $('#discountAmount').text(parseFloat(response.summary.discount_value || 0).toFixed(2));
                    $('#schemeAmount').text(parseFloat(response.summary.scheme_value || 0).toFixed(2));
                    $('#netAmount').text(parseFloat(response.summary.net_amount || 0).toFixed(2));
                    $('#totalReturnAmount').text('0.00');
                    refundManuallyEdited = false;
                    $('#refund_amount').val('0.00');
                    setPartyInfo(response.party_id || '', response.party_type || '', response.party_name || '');
                },
                error: function () {
                    alert('Sale details not found.');
                }
            });
        });

        // Recalculate return amount when user inputs quantities
        $(document).on('input', '.return-carton-qty, .return-pcs-qty', function () {
            let saleType = $('#sale_type').val() || 'customer';
            let $row = $(this).closest('tr');
            let returnAmount = 0;

            if (saleType === 'customer') {
                let returnPcsQty = parseFloat($row.find('.return-pcs-qty').val()) || 0;
                let rate = parseFloat($row.find('.return-pcs-qty').data('rate')) || 0;
                returnAmount = rate * returnPcsQty;
            } else {
                let returnCartonQty = parseFloat($row.find('.return-carton-qty').val()) || 0;
                let returnPcsQty = parseFloat($row.find('.return-pcs-qty').val()) || 0;
                let rate = parseFloat($row.find('.return-carton-qty').data('rate')) || 0;
                let pcsPerCarton = parseFloat($row.find('td:nth-child(2)').text()) || 1;
                returnAmount = (rate * returnCartonQty) + ((rate / pcsPerCarton) * returnPcsQty);
            }
            $row.find('.return-amount').val(returnAmount.toFixed(2));

            updateTotalReturnAmount();
        });

        // Recalculate total when user manually edits return amount
        $(document).on('input', '.return-amount', function () {
            updateTotalReturnAmount();
        });

        // Submit return (AJAX)
        $('#sale-return-form').on('submit', function (e) {
            e.preventDefault();

            let saleType = $('#sale_type').val();
            let invoiceNumber = $('#invoice_number').val();
            let partyId = $('#party_id').val() || null;
            let partyType = $('#party_type_detected').val();
            let totalReturnAmount = parseFloat($('#totalReturnAmount').text()) || 0;
            let supportsRefund = (partyType === 'walkin' || partyType === 'customer');
            let refundAmount = supportsRefund ? (parseFloat($('#refund_amount').val()) || 0) : 0;
            let refundAccountId = supportsRefund ? ($('#refund_account_id').val() || null) : null;

            let returnItems = [];
            $('#return-table-body tr').each(function () {
                let $tr = $(this);
                let item = {};

                if (saleType === 'customer') {
                    item = {
                        item_id: $tr.data('item-id') || null,
                        item_name: $tr.find('td:eq(0)').text(),
                        pcs_per_carton: null,
                        carton_qty: 0,
                        pcs_qty: parseInt($tr.find('.return-pcs-qty').val()) || 0,
                        rate: parseFloat($tr.find('td:eq(3)').text()) || 0,
                        discount: 0,
                        total: parseFloat($tr.find('.return-amount').val()) || 0
                    };
                } else {
                    item = {
                        item_id: $tr.data('item-id') || null,
                        item_name: $tr.find('td:eq(0)').text(),
                        pcs_per_carton: parseInt($tr.find('td:eq(1)').text()) || 0,
                        carton_qty: parseInt($tr.find('.return-carton-qty').val()) || 0,
                        pcs_qty: parseInt($tr.find('.return-pcs-qty').val()) || 0,
                        rate: parseFloat($tr.find('td:eq(5)').text()) || 0,
                        discount: parseFloat($tr.find('td:eq(6)').text()) || 0,
                        total: parseFloat($tr.find('.return-amount').val()) || 0
                    };
                }

                if (item.carton_qty > 0 || item.pcs_qty > 0) {
                    returnItems.push(item);
                }
            });

            if (returnItems.length === 0) {
                Swal.fire({ icon: 'warning', title: 'No items selected', text: 'Please enter return quantity for at least one item.' });
                return;
            }

            if (refundAmount > totalReturnAmount + 0.01) {
                Swal.fire({ icon: 'warning', title: 'Invalid Refund Amount', text: 'Cash refund amount cannot exceed Total Return Amount.' });
                return;
            }

            if (refundAmount > 0 && !refundAccountId) {
                Swal.fire({ icon: 'warning', title: 'Refund Account Required', text: 'Please select a Refund Account for the cash refund.' });
                return;
            }

            // Compose payload
            let payload = {
                sale_type: saleType,
                invoice_number: invoiceNumber,
                party_id: partyId,
                invoice_date: $('#invoice_date').val() || null,
                refund_amount: refundAmount,
                refund_account_id: refundAccountId,
                return_items: returnItems,
                _token: '{{ csrf_token() }}'
            };

            $.ajax({
                url: '{{ route("sale-return.store") }}',
                type: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(payload),
                success: function (res) {
                    if (res.success) {
                        Swal.fire({ icon: 'success', title: 'Saved', text: res.message || 'Sale return recorded.' }).then(() => {
                            // reset form and reload invoices
                            $('#sale-return-form')[0].reset();
                            refundManuallyEdited = false;
                            setPartyInfo('', '', '');
                            $('#return-table-body').html('');
                            $('#grossAmount, #discountAmount, #schemeAmount, #netAmount, #totalReturnAmount').text('0.00');
                            loadInvoices();
                        });
                    } else {
                        Swal.fire({ icon: 'error', title: 'Failed', text: res.message || 'Could not save return.' });
                    }
                },
                error: function (xhr) {
                    let msg = 'Failed to submit sale return. Please try again.';
                    if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                    Swal.fire({ icon: 'error', title: 'Error', text: msg });
                }
            });
        });
    });
</script>
