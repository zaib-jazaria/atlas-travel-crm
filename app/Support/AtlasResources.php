<?php

namespace App\Support;

final class AtlasResources
{
    /** @var array<string, array<string, array{label: string, table: string, columns: list<string>, search: list<string>, order: string, roles: list<string>}>> */
    public const MODULES = [
        'travel' => [
            'enquiries' => ['label' => 'Enquiries', 'table' => 'TravelEnquiry', 'columns' => ['reference', 'customerName', 'phone', 'requestedDestination', 'requestedTravelDate', 'status', 'created_by_id', 'created_at'], 'search' => ['reference', 'customerName', 'phone'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'packages' => ['label' => 'Packages', 'table' => 'TravelPackage', 'columns' => ['code', 'name', 'destination', 'durationDays', 'durationNights', 'listPrice', 'promoPrice', 'currency', 'active', 'created_by_id', 'created_at'], 'search' => ['code', 'name', 'destination'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'departures' => ['label' => 'Departures', 'table' => 'TravelDeparture', 'columns' => ['departureDate', 'returnDate', 'minimumPax', 'maximumPax', 'status', 'created_by_id', 'created_at'], 'search' => [], 'order' => 'departureDate', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'bookings' => ['label' => 'Bookings', 'table' => 'TravelBooking', 'columns' => ['reference', 'status', 'travelers', 'total', 'financeInvoiceNumber', 'createdAt'], 'search' => ['reference', 'financeInvoiceNumber'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'travellers' => ['label' => 'Travellers', 'table' => 'TravelCustomer', 'columns' => ['name', 'email', 'phone', 'createdAt'], 'search' => ['name', 'email', 'phone'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
        ],
        'finance' => [
            'customers' => ['label' => 'Customers', 'table' => 'Customer', 'columns' => ['code', 'name', 'currency', 'outstanding', 'active'], 'search' => ['code', 'name', 'email', 'phone'], 'order' => 'name', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'suppliers' => ['label' => 'Suppliers', 'table' => 'Supplier', 'columns' => ['code', 'name', 'currency', 'outstanding', 'active'], 'search' => ['code', 'name', 'email', 'phone'], 'order' => 'name', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'invoices' => ['label' => 'Customer invoices', 'table' => 'CustomerInvoice', 'columns' => ['number', 'date', 'dueDate', 'total', 'paid', 'balance', 'status', 'einvoiceStatus'], 'search' => ['number', 'externalReference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'receipts' => ['label' => 'Receipt payments', 'table' => 'CustomerPayment', 'columns' => ['number', 'date', 'amount', 'method', 'reference', 'status'], 'search' => ['number', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'supplier-bills' => ['label' => 'Supplier bills', 'table' => 'SupplierInvoice', 'columns' => ['number', 'date', 'dueDate', 'total', 'paid', 'balance', 'status'], 'search' => ['number', 'externalReference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'supplier-payments' => ['label' => 'Supplier payments', 'table' => 'SupplierPayment', 'columns' => ['number', 'date', 'amount', 'method', 'reference', 'status'], 'search' => ['number', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'banks' => ['label' => 'Bank accounts', 'table' => 'BankAccount', 'columns' => ['name', 'bankName', 'glAccountCode', 'currency', 'active'], 'search' => ['name', 'bankName', 'glAccountCode'], 'order' => 'name', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'cash-payments' => ['label' => 'Cash payments', 'table' => 'AtlasCashTransaction', 'columns' => ['number', 'date', 'amount', 'method', 'description', 'reference', 'status'], 'search' => ['number', 'description', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'cash-receipts' => ['label' => 'Cash receipts', 'table' => 'AtlasCashTransaction', 'columns' => ['number', 'date', 'amount', 'method', 'description', 'reference', 'status'], 'search' => ['number', 'description', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'transfers' => ['label' => 'Fund transfers', 'table' => 'AtlasFundTransfer', 'columns' => ['number', 'date', 'amount', 'description', 'reference', 'status'], 'search' => ['number', 'description', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'credit-notes' => ['label' => 'Credit notes', 'table' => 'CreditNote', 'columns' => ['number', 'date', 'total', 'status', 'einvoiceStatus'], 'search' => ['number', 'reason'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'debit-notes' => ['label' => 'Debit notes', 'table' => 'DebitNote', 'columns' => ['number', 'date', 'total', 'status'], 'search' => ['number', 'reason'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'recurring' => ['label' => 'Recurring invoices', 'table' => 'RecurringInvoice', 'columns' => ['name', 'frequency', 'nextRunDate', 'lastRunDate', 'currency', 'active'], 'search' => ['name'], 'order' => 'nextRunDate', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'inventory' => ['label' => 'Inventory items', 'table' => 'Item', 'columns' => ['code', 'name', 'onHand', 'reorderLevel', 'uom', 'active'], 'search' => ['code', 'name', 'barcode'], 'order' => 'code', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'sales-orders' => ['label' => 'Sales orders', 'table' => 'SalesOrder', 'columns' => ['number', 'date', 'total', 'status'], 'search' => ['number', 'notes'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'purchase-orders' => ['label' => 'Purchase orders', 'table' => 'PurchaseOrder', 'columns' => ['number', 'date', 'total', 'status'], 'search' => ['number', 'notes'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
        ],
        'hr' => [
            'employees' => ['label' => 'Employees', 'table' => 'AtlasEmployee', 'columns' => ['employeeNo', 'fullName', 'employmentStatus', 'department', 'jobTitle', 'startDate', 'created_by_id', 'created_at'], 'search' => ['employeeNo', 'fullName', 'department'], 'order' => 'fullName', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'leave' => ['label' => 'Leave', 'table' => 'AtlasHrLeaveRequest', 'columns' => ['leaveType', 'startDate', 'endDate', 'status', 'created_by_id', 'created_at'], 'search' => ['leaveType'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'claims' => ['label' => 'Claims', 'table' => 'AtlasHrClaim', 'columns' => ['claimDate', 'category', 'description', 'amount', 'status', 'created_by_id', 'created_at'], 'search' => ['category', 'description'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'attendance' => ['label' => 'Attendance', 'table' => 'AtlasHrAttendance', 'columns' => ['clockIn', 'clockOut', 'workedHours', 'mode'], 'search' => [], 'order' => 'clockIn', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'payroll' => ['label' => 'Payroll', 'table' => 'AtlasPayrollRun', 'columns' => ['year', 'month', 'status', 'approvedAt', 'createdAt'], 'search' => [], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
        ],
        'settings' => [
            'company' => ['label' => 'Company profile', 'table' => 'TravelCompanyProfile', 'columns' => ['name', 'registrationNumber', 'tin', 'updatedAt'], 'search' => ['name'], 'order' => 'updatedAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'branches' => ['label' => 'Branches', 'table' => 'AtlasBranch', 'columns' => ['code', 'name', 'isHeadOffice', 'active', 'phone'], 'search' => ['code', 'name'], 'order' => 'name', 'roles' => ['OWNER', 'ADMIN']],
            'whatsapp' => ['label' => 'WhatsApp routing', 'table' => 'WhatsAppNumberMapping', 'columns' => ['displayPhoneNumber', 'targetPackageName', 'isActive', 'createdAt'], 'search' => ['displayPhoneNumber', 'targetPackageName'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN']],
        ],
    ];

    public static function definition(string $module, string $resource): ?array
    {
        return self::MODULES[$module][$resource] ?? null;
    }
}
