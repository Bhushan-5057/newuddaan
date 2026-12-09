@extends('admin.layouts.app')

@section('content')
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">

<style>
    td { vertical-align: middle !important; }
    .copy-text { font-size: 13px; }
    .btn-xs { padding: 2px 6px; font-size: 11px; }
</style>

@php
    $currency = company_info('currency', '₹');
@endphp

<div class="container-xxl flex-grow-1 container-p-y">

    {{-- SUMMARY CARDS --}}
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h4 id="totalAmount">{{ $currency }} 0.00</h4>
                    <small>Total Amount</small>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h4 id="totalPaidAmount">{{ $currency }} 0.00</h4>
                    <small>Total Payout Amount</small>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h4 id="totalCount">0</h4>
                    <small>Total Entries</small>
                </div>
            </div>
        </div>
    </div>

    {{-- FILTER --}}
    <div class="card p-3 mb-3">
        <div class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">Income Type</label>
                <select id="income_type" class="form-select">
                    <option value="">All</option>
                    <option value="binary">Binary Matching</option>
                    <option value="rank">Rank Achievement</option>
                    <option value="royalty">Royalty Income</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">From Date</label>
                <input type="date" id="from_date" class="form-control">
            </div>
            <div class="col-md-3">
                <label class="form-label">To Date</label>
                <input type="date" id="to_date" class="form-control">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary w-100" id="filterBtn">Filter</button>
                <button class="btn btn-secondary w-100" id="resetBtn">Reset</button>
            </div>
        </div>
    </div>

    {{-- ACTION BUTTONS --}}
    <div class="mb-2 d-flex gap-2">
        <button class="btn btn-success btn-sm" onclick="bulkApprove()">Bulk Approve</button>
        <button class="btn btn-danger btn-sm" onclick="bulkReject()">Bulk Reject</button>
        <button class="btn btn-primary btn-sm" onclick="exportCSV()">Export Selected CSV</button>
    </div>

    {{-- TABLE --}}
    <div class="card p-2">
        <table id="transactionTable" class="table table-striped w-100">
            <thead class="table-light">
                <tr>
                    <th><input type="checkbox" id="selectAll"></th>
                    <th>#</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Amount</th>
                    <th>Charge</th>
                    <th>Payable</th>
                     <th>Account Details</th>
                    <th>Status</th>
                    <th>Date</th>
                </tr>
            </thead>
        </table>
    </div>

</div>
@endsection

@section('scripts')
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

<script>
let table;
let selectedIds = new Set();
let selectedUserMeta = new Map();

function currentFilters() {
    return {
        from_date: $('#from_date').val() || '',
        to_date: $('#to_date').val() || '',
        income_type: $('#income_type').val() || ''
    };
}

function filterQueryString() {
    const f = currentFilters();
    const params = new URLSearchParams();
    if (f.from_date) params.set('from_date', f.from_date);
    if (f.to_date) params.set('to_date', f.to_date);
    if (f.income_type) params.set('income_type', f.income_type);
    return params.toString();
}

$(document).ready(function () {

    table = $('#transactionTable').DataTable({
        processing: true,
        serverSide: true,

        pageLength: 25,
        lengthMenu: [10, 25, 50, 100],

        scrollY: '60vh',
        scrollX: true,
        scrollCollapse: true,
        fixedHeader: true,

        dom: '<"row mb-2"<"col-md-6"l><"col-md-6 text-end"f>>' +
             '<"row"<"col-12"B>>' +
             '<"row"<"col-12"tr>>' +
             '<"row mt-2"<"col-md-5"i><"col-md-7"p>>',

        buttons: [
            {
                extend: 'excel',
                title: 'Pending_Withdrawals_Report',
                action: function () {
                    const qs = filterQueryString();
                    window.location.href = "{{ route('admin.withdrwalsrequest.export.filtered.excel') }}" + (qs ? '?' + qs : '');
                }
            },
            {
                extend: 'pdf',
                title: 'Pending_Withdrawals_Report',
                action: function () {
                    const qs = filterQueryString();
                    window.location.href = "{{ route('admin.withdrwalsrequest.export.filtered.pdf') }}" + (qs ? '?' + qs : '');
                }
            },
            { extend: 'print', title: 'Pending Withdrawals Report' }
        ],

        ajax: {
            url: "{{ route('admin.withdrwalstransactionsrequest.list') }}",
            data: function (d) {
                const f = currentFilters();
                d.from_date   = f.from_date;
                d.to_date     = f.to_date;
                d.income_type = f.income_type;
            }
        },

        columns: [
            { data: 'checkbox', orderable:false, searchable:false },
            { data: 'DT_RowIndex', orderable:false },
            { data: 'tx_user' },
            { data: 'action', orderable:false },
            { data: 'amount' },
            { data: 'tx_charge' },
            { data: 'payable_amount' },
            { data: 'account_details', orderable:false, searchable:false },
            { data: 'status', orderable:false },
            { data: 'date' }
        ],

        drawCallback: function (settings) {
            if (settings.json) {
                let currency = settings.json.currency ?? '';
                $('#totalAmount').text(currency + ' ' + settings.json.filteredAmount);
                $('#totalPaidAmount').text(currency + ' ' + settings.json.filteredPaidAmount);
                $('#totalCount').text(settings.json.filteredCount);
            }

            // restore checked rows
            $('.rowCheckbox').each(function () {
                if (selectedIds.has($(this).val())) {
                    $(this).prop('checked', true);
                }
            });

            updateSelectAllState();
        }
    });

    // FILTER
    $('#filterBtn').on('click', function () {
        table.ajax.reload();
    });

    $('#resetBtn').on('click', function () {
        $('#from_date,#to_date,#income_type').val('');
        selectedIds.clear();
        selectedUserMeta.clear();
        table.ajax.reload();
    });

});

/* ================= SELECT ALL ================= */
$(document).on('change', '#selectAll', function () {
    let checked = this.checked;

    $('.rowCheckbox').each(function () {
        $(this).prop('checked', checked);
        rememberSelection($(this), checked);
    });
});

/* ================= SINGLE CHECKBOX ================= */
$(document).on('change', '.rowCheckbox', function () {
    rememberSelection($(this), this.checked);
    updateSelectAllState();
});

function rememberSelection($el, checked) {
    const id = String($el.val());
    if (checked) {
        selectedIds.add(id);
        selectedUserMeta.set(id, {
            userId: String($el.data('userid') || ''),
            username: String($el.data('username') || '')
        });
    } else {
        selectedIds.delete(id);
        selectedUserMeta.delete(id);
    }
}

function updateSelectAllState() {
    let total = $('.rowCheckbox').length;
    let checked = $('.rowCheckbox:checked').length;
    $('#selectAll').prop('checked', total > 0 && total === checked);
}

window.getSelectedIds = function() {
    return Array.from(selectedIds);
};

function buildExportFilename() {
    const ids = getSelectedIds();
    const labels = [];
    ids.forEach(function (id) {
        const meta = selectedUserMeta.get(String(id));
        const label = (meta && (meta.username || meta.userId)) || String(id);
        if (label && !labels.includes(label)) {
            labels.push(label);
        }
    });

    let idPart = labels.slice(0, 8).join('_') || 'selected';
    if (labels.length > 8) {
        idPart += '_plus' + (labels.length - 8);
    }

    const type = ($('#income_type').val() || 'all').replace(/[^a-z0-9_-]/gi, '');
    const date = new Date().toISOString().slice(0, 10);
    return 'withdrawal_' + type + '_' + idPart + '_' + date + '.csv';
}

async function saveCsvBlob(blob, filename) {
    if (window.showSaveFilePicker) {
        const handle = await window.showSaveFilePicker({
            suggestedName: filename,
            types: [{
                description: 'CSV File',
                accept: { 'text/csv': ['.csv'] }
            }]
        });
        const writable = await handle.createWritable();
        await writable.write(blob);
        await writable.close();
        return;
    }

    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
}

function bulkApprove() {
    let ids = getSelectedIds();
    if (!ids.length) return alert('Select records');

    $.post("{{ route('admin.withdrwalsrequest.bulkApprove') }}", {
        _token: "{{ csrf_token() }}",
        ids
    }, () => $('#transactionTable').DataTable().ajax.reload());
}

function bulkReject() {
    let ids = getSelectedIds();
    let reason = prompt('Enter reject reason');
    if (!ids.length || !reason) return;

    $.post("{{ route('admin.withdrwalsrequest.bulkReject') }}", {
        _token: "{{ csrf_token() }}",
        ids,
        reason
    }, () => $('#transactionTable').DataTable().ajax.reload());
}

async function exportCSV() {
    let ids = getSelectedIds();
    if (!ids.length) return alert('Select records');

    const filename = buildExportFilename();
    const qs = filterQueryString();
    let url = "{{ route('admin.withdrwalsrequest.export') }}?ids=" + encodeURIComponent(ids.join(','));
    if (qs) url += '&' + qs;

    try {
        const res = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'text/csv' }
        });
        if (!res.ok) throw new Error('Export failed');
        const blob = await res.blob();
        await saveCsvBlob(blob, filename);
        if (typeof Swal !== 'undefined') {
            Swal.fire('Saved', 'CSV exported successfully.', 'success');
        }
    } catch (err) {
        if (err && err.name === 'AbortError') {
            return;
        }
        if (typeof Swal !== 'undefined') {
            Swal.fire('Error', 'Unable to export CSV.', 'error');
        } else {
            alert('Unable to export CSV.');
        }
    }
}

$(document).on('click', '.copy-btn', function() {
    navigator.clipboard.writeText(
        $(this).siblings('.copy-text').data('copy')
    );
    alert('Copied');
});
</script>
@endsection
