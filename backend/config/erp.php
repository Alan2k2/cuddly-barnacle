<?php

$reference = ['reference' => ['label' => 'Reference', 'type' => 'text', 'required' => true]];

$stock = [
    'sku' => ['label' => 'Item SKU', 'type' => 'code', 'required' => true],
    'warehouse' => ['label' => 'Warehouse code', 'type' => 'code', 'required' => true],
    'quantity' => ['label' => 'Quantity', 'type' => 'integer', 'required' => true],
];

return [
    'workspace_key' => env('ERP_WORKSPACE_KEY'),
    'origin' => env('ERP_WEB_ORIGIN'),
    'types' => [
        'sales-invoice' => [
            'module' => 'Sales', 'label' => 'Sales Invoice', 'prefix' => 'INV',
            'fields' => [
                'customer' => ['label' => 'Customer', 'type' => 'text', 'required' => true],
                'amount_cents' => ['label' => 'Amount (cents)', 'type' => 'integer', 'required' => true],
            ],
            'accounts' => ['1100 Accounts Receivable', '4000 Sales Revenue'],
        ],
        'journal' => ['module' => 'Finance', 'label' => 'Journal Memo', 'prefix' => 'JRN', 'fields' => $reference],
        'material-request' => ['module' => 'Inventory', 'label' => 'Material Request', 'prefix' => 'MAT', 'fields' => $reference],
        'lead' => ['module' => 'CRM', 'label' => 'Lead', 'prefix' => 'LEAD', 'fields' => $reference],
        'purchase-order' => ['module' => 'Procurement', 'label' => 'Purchase Order', 'prefix' => 'PO', 'fields' => [
            'supplier' => ['label' => 'Supplier', 'type' => 'text', 'required' => true],
            ...$stock,
        ]],
        'purchase-receipt' => ['module' => 'Purchase Receipts', 'label' => 'Purchase Receipt', 'prefix' => 'GRN', 'fields' => [
            'order_number' => ['label' => 'Submitted purchase order number', 'type' => 'code', 'required' => true],
            'quantity' => $stock['quantity'],
        ]],
        'stock-issue' => ['module' => 'Stock Issues', 'label' => 'Stock Issue', 'prefix' => 'ISS', 'fields' => $stock],
        'work-order' => ['module' => 'Manufacturing', 'label' => 'Work Order', 'prefix' => 'WO', 'fields' => $reference],
        'pos-shift' => ['module' => 'Point of Sale', 'label' => 'POS Shift', 'prefix' => 'POS', 'fields' => $reference],
        'project' => ['module' => 'Projects', 'label' => 'Project', 'prefix' => 'PRJ', 'fields' => $reference],
        'employee' => ['module' => 'People', 'label' => 'Employee Record', 'prefix' => 'EMP', 'fields' => $reference],
        'asset' => ['module' => 'Fixed Assets', 'label' => 'Asset Record', 'prefix' => 'AST', 'fields' => $reference],
        'inspection' => ['module' => 'Quality', 'label' => 'Quality Inspection', 'prefix' => 'QI', 'fields' => $reference],
        'ticket' => ['module' => 'Support', 'label' => 'Support Ticket', 'prefix' => 'TKT', 'fields' => $reference],
        'appointment' => ['module' => 'Healthcare', 'label' => 'Appointment Reference', 'prefix' => 'APT', 'fields' => $reference],
        'course' => ['module' => 'Education', 'label' => 'Course Record', 'prefix' => 'CRS', 'fields' => $reference],
        'room-booking' => ['module' => 'Hospitality', 'label' => 'Room Booking', 'prefix' => 'RMB', 'fields' => $reference],
        'boq' => ['module' => 'Construction', 'label' => 'Bill of Quantities Reference', 'prefix' => 'BOQ', 'fields' => $reference],
    ],
];
