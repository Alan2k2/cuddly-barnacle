<?php

$reference = ['reference' => ['label' => 'Reference', 'type' => 'text', 'required' => true]];

$field = static fn (string $label, string $type = 'text'): array => [
    'label' => $label, 'type' => $type, 'required' => true,
];
$amount = static fn (string $label, int $minimum = 1): array => $field($label, 'integer') + ['min' => $minimum];
$link = static fn (string $label, string $target): array => $field($label, 'code') + ['target' => $target];
$choice = static fn (string $label, array $options): array => $field($label, 'choice') + ['options' => $options];
$type = static fn (string $module, string $label, string $prefix, array $fields, array $rules = []): array => [
    'module' => $module, 'label' => $label, 'prefix' => $prefix, 'fields' => $fields,
] + $rules;

$postingAccounts = [
    '1000 Cash',
    '1100 Accounts Receivable',
    '1200 Inventory',
    '1500 Fixed Assets',
    '1590 Accumulated Depreciation',
    '2000 Accounts Payable',
    '2100 Sales Tax Payable',
    '2200 Payroll Payable',
    '2210 Payroll Withholdings Payable',
    '3000 Owner Equity',
    '4000 Sales Revenue',
    '5000 Cost of Goods Sold',
    '6000 Operating Expenses',
    '6100 Payroll Expense',
    '6200 Depreciation Expense',
    '6900 Cash Over and Short',
];

$stock = [
    'sku' => ['label' => 'Item SKU', 'type' => 'code', 'required' => true],
    'warehouse' => ['label' => 'Warehouse code', 'type' => 'code', 'required' => true],
    'quantity' => ['label' => 'Quantity', 'type' => 'integer', 'required' => true],
];

return [
    'workspace_name' => env('ERP_WORKSPACE_NAME', 'Atlas ERP'),
    'profile' => env('ERP_INDUSTRY_PROFILE', 'all'),
    'profiles' => json_decode(file_get_contents(__DIR__.'/../resources/erp/profiles.json'), true, flags: JSON_THROW_ON_ERROR),
    'workspace_key' => env('ERP_WORKSPACE_KEY'),
    'origin' => env('ERP_WEB_ORIGIN'),
    'types' => [
        'sales-invoice' => [
            'module' => 'Sales', 'label' => 'Sales Invoice', 'prefix' => 'INV',
            'fields' => [
                'customer' => ['label' => 'Customer', 'type' => 'text', 'required' => true],
                'amount_cents' => $amount('Subtotal (cents)'),
                'due_on' => ['label' => 'Due date', 'type' => 'date', 'required' => false],
                'tax_bps' => ['label' => 'Tax rate (basis points, 1800 = 18%)', 'type' => 'integer',
                    'required' => false, 'min' => 0, 'max' => 10000],
            ],
            'accounts' => ['1100 Accounts Receivable', '4000 Sales Revenue'],
            'sales_tax_account' => '2100 Sales Tax Payable',
        ],
        'customer-payment' => $type('Finance', 'Customer Payment', 'PAY', [
            'invoice' => $link('Sales invoice number', 'sales-invoice'),
            'amount_cents' => $field('Amount received (cents)', 'integer'),
            'received_on' => $field('Payment date', 'date'),
            'reference' => $field('Payment reference'),
        ], ['accounts' => ['1000 Cash', '1100 Accounts Receivable'],
            'quantity_limit' => ['invoice', 'amount_cents', 'amount_cents'],
            'limit_account' => '1100 Accounts Receivable']),
        'journal-voucher' => $type('Finance', 'Journal Voucher', 'JV', [
            'debit_account' => $choice('Debit account', $postingAccounts),
            'credit_account' => $choice('Credit account', $postingAccounts),
            'amount_cents' => $field('Amount (cents)', 'integer'),
            'reason' => $field('Posting reason'),
        ], ['account_fields' => ['debit_account', 'credit_account']]),
        'journal' => ['module' => 'Finance', 'label' => 'Journal Memo', 'prefix' => 'JRN', 'fields' => $reference],
        'material-request' => ['module' => 'Inventory', 'label' => 'Material Request', 'prefix' => 'MAT', 'fields' => $reference],
        'lead' => $type('CRM', 'Lead', 'LEAD', [
            'company' => $field('Company or customer'),
            'source' => $choice('Source', ['Referral', 'Website', 'Outbound', 'Event', 'Other']),
        ]),
        'opportunity' => $type('CRM', 'Opportunity', 'OPP', [
            'lead' => $link('Lead number', 'lead'),
            'value_cents' => $field('Estimated value (cents)', 'integer'),
            'close_on' => $field('Target close date', 'date'),
        ]),
        'quotation' => $type('Sales', 'Quotation', 'QTE', [
            'opportunity' => $link('Opportunity number', 'opportunity'),
            'amount_cents' => $field('Quoted amount (cents)', 'integer'),
            'valid_until' => $field('Valid through', 'date'),
        ]),
        'sales-order' => $type('Sales', 'Sales Order', 'SO', [
            'quotation' => $link('Quotation number', 'quotation'),
            'customer_reference' => $field('Customer order reference'),
            'deliver_on' => $field('Expected delivery date', 'date'),
        ], ['unique_links' => ['quotation']]),
        'purchase-order' => ['module' => 'Procurement', 'label' => 'Purchase Order', 'prefix' => 'PO', 'fields' => [
            'supplier' => ['label' => 'Supplier', 'type' => 'text', 'required' => true],
            ...$stock,
        ]],
        'purchase-receipt' => ['module' => 'Procurement', 'label' => 'Purchase Receipt', 'prefix' => 'GRN', 'fields' => [
            'order_number' => $link('Purchase order number', 'purchase-order'),
            'quantity' => $stock['quantity'],
        ]],
        'supplier-invoice' => $type('Procurement', 'Supplier Invoice', 'PIN', [
            'receipt' => $link('Purchase receipt number', 'purchase-receipt'),
            'invoice_reference' => $field('Supplier invoice reference'),
            'invoiced_on' => $field('Invoice date', 'date'),
            'due_on' => ['label' => 'Due date', 'type' => 'date', 'required' => false],
            'amount_cents' => $amount('Bill amount (cents)'),
        ], ['accounts' => ['6000 Operating Expenses', '2000 Accounts Payable'], 'unique_links' => ['receipt']]),
        'supplier-payment' => $type('Finance', 'Supplier Payment', 'SPY', [
            'invoice' => $link('Supplier invoice number', 'supplier-invoice'),
            'paid_on' => $field('Payment date', 'date'),
            'reference' => $field('Payment reference'),
            'amount_cents' => $amount('Amount paid (cents)'),
        ], ['accounts' => ['2000 Accounts Payable', '1000 Cash'], 'quantity_limit' => ['invoice', 'amount_cents', 'amount_cents']]),
        'stock-transfer' => $type('Inventory', 'Stock Transfer', 'STF', [
            'sku' => $stock['sku'],
            'from_warehouse' => $field('Source warehouse code', 'code'),
            'to_warehouse' => $field('Destination warehouse code', 'code'),
            'quantity' => $stock['quantity'],
        ], ['distinct_fields' => ['from_warehouse', 'to_warehouse']]),
        'stock-issue' => ['module' => 'Inventory', 'label' => 'Stock Issue', 'prefix' => 'ISS', 'fields' => $stock],
        'bill-of-materials' => $type('Manufacturing', 'Bill of Materials', 'BOM', [
            'finished_sku' => $field('Finished item SKU', 'code'),
            'component_sku' => $field('Component SKU', 'code'),
            'component_qty' => $field('Component units per finished item', 'integer'),
        ], ['distinct_fields' => ['finished_sku', 'component_sku']]),
        'work-order' => $type('Manufacturing', 'Work Order', 'WO', [
            'bom' => $link('Bill of materials number', 'bill-of-materials'),
            'quantity' => $field('Planned output units', 'integer'),
            'due_on' => $field('Due date', 'date'),
        ]),
        'production-run' => $type('Manufacturing', 'Production Run Record', 'RUN', [
            'work_order' => $link('Work order number', 'work-order'),
            'quantity' => $field('Completed units', 'integer'),
            'completed_on' => $field('Completion date', 'date'),
            'warehouse' => ['label' => 'Warehouse for stock posting (optional)', 'type' => 'code', 'required' => false],
        ], ['quantity_limit' => ['work_order', 'quantity', 'quantity']]),
        'pos-shift' => $type('Point of Sale', 'POS Shift', 'POS', [
            'register' => $field('Register code', 'code'),
            'operator' => $field('Operator'),
            'shift_date' => $field('Shift date', 'date'),
            'opening_cash_cents' => ['label' => 'Opening float (cents)', 'type' => 'integer', 'min' => 0, 'required' => false],
        ]),
        'pos-sale' => $type('Point of Sale', 'POS Cash Sale', 'PCS', [
            'shift' => $link('POS shift number', 'pos-shift'),
            'item' => $field('Item description'),
            'amount_cents' => $field('Cash received (cents)', 'integer'),
        ], ['accounts' => ['1000 Cash', '4000 Sales Revenue']]),
        'pos-closing' => $type('Point of Sale', 'POS Shift Closing', 'PCLOSE', [
            'shift' => $link('POS shift number', 'pos-shift'),
            'counted_cash_cents' => $amount('Counted cash (cents)', 0),
        ], ['unique_links' => ['shift']]),
        'project' => $type('Projects', 'Project', 'PRJ', [
            'owner' => $field('Project owner'),
            'starts_on' => $field('Start date', 'date'),
            'ends_on' => $field('End date', 'date'),
        ], ['date_range' => ['starts_on', 'ends_on']]),
        'project-task' => $type('Projects', 'Project Task', 'TSK', [
            'project' => $link('Project number', 'project'),
            'assignee' => $field('Assignee'),
            'due_on' => $field('Due date', 'date'),
        ]),
        'timesheet' => $type('Projects', 'Timesheet', 'TIM', [
            'task' => $link('Task number', 'project-task'),
            'employee' => $link('Employee number', 'employee'),
            'worked_on' => $field('Work date', 'date'),
            'minutes' => $field('Minutes worked', 'integer'),
            'billing' => $choice('Billing status', ['Billable', 'Non-billable']),
        ]),
        'employee' => $type('People', 'Employee Record', 'EMP', [
            'department' => $field('Department'),
            'position' => $field('Position'),
            'hired_on' => $field('Hire date', 'date'),
        ]),
        'leave-request' => $type('People', 'Leave Request', 'LVE', [
            'employee' => $link('Employee number', 'employee'),
            'category' => $choice('Leave category', ['Annual', 'Sick', 'Unpaid', 'Other']),
            'starts_on' => $field('First day', 'date'),
            'ends_on' => $field('Last day', 'date'),
        ], ['date_range' => ['starts_on', 'ends_on'], 'exclusive_by' => 'employee']),
        'payroll-entry' => $type('Payroll', 'Payroll Entry', 'PRL', [
            'employee' => $link('Employee number', 'employee'),
            'period_start' => $field('Period start', 'date'),
            'period_end' => $field('Period end', 'date'),
            'amount_cents' => $amount('Gross pay (cents)'),
            'withholding_cents' => $amount('Total withholding (cents)', 0),
        ], ['date_range' => ['period_start', 'period_end'], 'exclusive_by' => 'employee',
            'at_most_fields' => ['withholding_cents' => 'amount_cents'],
            'accounts' => ['6100 Payroll Expense', '2200 Payroll Payable'],
            'withholding_account' => '2210 Payroll Withholdings Payable']),
        'payroll-payment' => $type('Payroll', 'Payroll Payment', 'PYP', [
            'payroll' => $link('Payroll entry number', 'payroll-entry'),
            'paid_on' => $field('Payment date', 'date'),
            'reference' => $field('Payment reference'),
            'amount_cents' => $amount('Take-home amount paid (cents)'),
        ], ['accounts' => ['2200 Payroll Payable', '1000 Cash'],
            'quantity_limit' => ['payroll', 'amount_cents', 'amount_cents'], 'limit_account' => '2200 Payroll Payable']),
        'training-record' => $type('People', 'Training Record', 'TRN', [
            'employee' => $link('Employee number', 'employee'),
            'completed_on' => $field('Completion date', 'date'),
            'result' => $choice('Outcome', ['Completed', 'Passed', 'Failed']),
        ]),
        'asset' => $type('Fixed Assets', 'Asset Record', 'AST', [
            'asset_tag' => $field('Asset tag', 'code'),
            'location' => $field('Location'),
            'acquired_on' => $field('Acquisition date', 'date'),
        ]),
        'asset-capitalization' => $type('Fixed Assets', 'Asset Capitalization', 'CAP', [
            'asset' => $link('Asset number', 'asset'),
            'capitalized_on' => $field('Capitalization date', 'date'),
            'amount_cents' => $amount('Asset cost (cents)'),
            'salvage_cents' => $amount('Salvage value (cents)', 0),
        ], ['accounts' => ['1500 Fixed Assets', '1000 Cash'], 'unique_links' => ['asset'],
            'at_most_fields' => ['salvage_cents' => 'amount_cents']]),
        'asset-depreciation' => $type('Fixed Assets', 'Asset Depreciation', 'DEP', [
            'capitalization' => $link('Capitalization number', 'asset-capitalization'),
            'period_start' => $field('Period start', 'date'),
            'period_end' => $field('Period end', 'date'),
            'amount_cents' => $amount('Depreciation expense (cents)'),
        ], ['accounts' => ['6200 Depreciation Expense', '1590 Accumulated Depreciation'],
            'date_range' => ['period_start', 'period_end'], 'exclusive_by' => 'capitalization',
            'quantity_limit' => ['capitalization', 'amount_cents', 'amount_cents'], 'limit_less_field' => 'salvage_cents']),
        'maintenance-job' => $type('Fixed Assets', 'Maintenance Job', 'MNT', [
            'asset' => $link('Asset number', 'asset'),
            'service_on' => $field('Service date', 'date'),
            'kind' => $choice('Job type', ['Preventive', 'Corrective', 'Inspection']),
        ]),
        'inspection' => $type('Quality', 'Quality Inspection', 'QI', [
            'item' => $field('Item or process'),
            'inspected_on' => $field('Inspection date', 'date'),
            'result' => $choice('Result', ['Pass', 'Fail', 'Conditional']),
            'finding' => $field('Finding or evidence'),
        ]),
        'corrective-action' => $type('Quality', 'Corrective Action', 'CAPA', [
            'inspection' => $link('Inspection number', 'inspection'),
            'owner' => $field('Action owner'),
            'due_on' => $field('Due date', 'date'),
            'action' => $field('Action to take'),
        ]),
        'ticket' => $type('Support', 'Support Ticket', 'TKT', [
            'requester' => $field('Requester reference'),
            'priority' => $choice('Priority', ['Low', 'Normal', 'High', 'Urgent']),
            'description' => $field('Issue summary'),
        ]),
        'ticket-resolution' => $type('Support', 'Ticket Resolution', 'RES', [
            'ticket' => $link('Support ticket number', 'ticket'),
            'resolved_on' => $field('Resolution date', 'date'),
            'resolution' => $field('Resolution summary'),
        ]),
        'patient-reference' => $type('Healthcare', 'Patient Reference', 'PAT', [
            'external_id' => $field('External patient reference', 'code'),
        ]),
        'appointment' => $type('Healthcare', 'Appointment', 'APT', [
            'patient' => $link('Patient reference number', 'patient-reference'),
            'clinic' => $field('Clinic or service'),
            'appointment_on' => $field('Appointment date', 'date'),
        ]),
        'student' => $type('Education', 'Student Record', 'STU', [
            'external_id' => $field('Student reference', 'code'),
            'admitted_on' => $field('Admission date', 'date'),
        ]),
        'course' => $type('Education', 'Course Record', 'CRS', [
            'code' => $field('Course code', 'code'),
            'term' => $field('Academic term'),
        ]),
        'enrollment' => $type('Education', 'Enrollment', 'ENR', [
            'course' => $link('Course number', 'course'),
            'student' => $link('Student number', 'student'),
            'enrolled_on' => $field('Enrollment date', 'date'),
        ], ['unique_links' => ['course', 'student']]),
        'room' => $type('Hospitality', 'Room Record', 'ROM', [
            'code' => $field('Room code', 'code'),
            'capacity' => $field('Guest capacity', 'integer'),
        ]),
        'room-booking' => $type('Hospitality', 'Room Booking', 'RMB', [
            'room' => $link('Room number', 'room'),
            'guest_ref' => $field('Guest reference'),
            'guests' => $field('Number of guests', 'integer'),
            'check_in' => $field('Check-in date', 'date'),
            'check_out' => $field('Check-out date', 'date'),
        ], ['date_range' => ['check_in', 'check_out'], 'exclusive_by' => 'room', 'end_exclusive' => true,
            'capacity' => ['room', 'guests', 'capacity']]),
        'construction-site' => $type('Construction', 'Construction Site', 'SIT', [
            'project' => $link('Project number', 'project'),
            'location' => $field('Site location'),
        ]),
        'boq' => $type('Construction', 'Bill of Quantities Line', 'BOQ', [
            'site' => $link('Construction site number', 'construction-site'),
            'work_item' => $field('Work item'),
            'quantity' => $field('Planned whole units', 'integer'),
            'unit' => $field('Unit of measure'),
        ]),
        'site-progress' => $type('Construction', 'Site Progress Record', 'SPR', [
            'boq' => $link('Bill of quantities line number', 'boq'),
            'quantity' => $field('Completed whole units', 'integer'),
            'reported_on' => $field('Report date', 'date'),
        ], ['quantity_limit' => ['boq', 'quantity', 'quantity']]),
        'field-plot' => $type('Agriculture', 'Field Plot', 'PLT', [
            'location' => $field('Plot location'),
            'plot_code' => $field('Plot code', 'code'),
        ]),
        'crop-cycle' => $type('Agriculture', 'Crop Cycle', 'CRP', [
            'plot' => $link('Field plot number', 'field-plot'),
            'crop' => $field('Crop'),
            'starts_on' => $field('Planting date', 'date'),
            'ends_on' => $field('Expected final harvest date', 'date'),
        ], ['date_range' => ['starts_on', 'ends_on'], 'exclusive_by' => 'plot']),
        'harvest' => $type('Agriculture', 'Harvest Record', 'HRV', [
            'cycle' => $link('Crop cycle number', 'crop-cycle'),
            'harvested_on' => $field('Harvest date', 'date'),
            'kilograms' => $field('Harvest weight (whole kg)', 'integer'),
        ]),
        'vehicle' => $type('Logistics', 'Vehicle Record', 'VEH', [
            'registration' => $field('Registration reference'),
            'capacity' => $field('Payload capacity (whole kg)', 'integer'),
        ]),
        'dispatch' => $type('Logistics', 'Dispatch', 'DSP', [
            'vehicle' => $link('Vehicle number', 'vehicle'),
            'destination' => $field('Destination'),
            'payload' => $field('Payload (whole kg)', 'integer'),
            'starts_on' => $field('Departure date', 'date'),
            'ends_on' => $field('Return date', 'date'),
        ], ['date_range' => ['starts_on', 'ends_on'], 'exclusive_by' => 'vehicle',
            'capacity' => ['vehicle', 'payload', 'capacity']]),
        'delivery-confirmation' => $type('Logistics', 'Delivery Confirmation', 'POD', [
            'dispatch' => $link('Dispatch number', 'dispatch'),
            'delivered_on' => $field('Delivery date', 'date'),
            'reference' => $field('Proof of delivery reference'),
        ]),
        'utility-meter' => $type('Utilities', 'Meter Record', 'MTR', [
            'location' => $field('Service location'),
            'unit' => $choice('Unit', ['kWh', 'm³', 'L']),
        ]),
        'meter-reading' => $type('Utilities', 'Meter Reading', 'RDG', [
            'meter' => $link('Meter number', 'utility-meter'),
            'reading_on' => $field('Reading date', 'date'),
            'reading' => $field('Whole-unit reading', 'integer'),
        ]),
    ],
];
