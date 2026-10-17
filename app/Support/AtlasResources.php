<?php

namespace App\Support;

final class AtlasResources
{
    /** @var array<string, array<string, array{label: string, table: string, columns: list<string>, search: list<string>, order: string, roles: list<string>}>> */
    public const MODULES = [
        'travel' => [
            'enquiries' => ['label' => 'Enquiries', 'table' => 'TravelEnquiry', 'columns' => ['reference', 'customerName', 'phone', 'requestedDestination', 'status', 'followUpAt'], 'search' => ['reference', 'customerName', 'phone'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'packages' => ['label' => 'Packages', 'table' => 'TravelPackage', 'columns' => ['code', 'name', 'destination', 'durationDays', 'listPrice', 'active'], 'search' => ['code', 'name', 'destination'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'departures' => ['label' => 'Departures', 'table' => 'TravelDeparture', 'columns' => ['departureDate', 'returnDate', 'minimumPax', 'maximumPax', 'status'], 'search' => [], 'order' => 'departureDate', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'bookings' => ['label' => 'Bookings', 'table' => 'TravelBooking', 'columns' => ['reference', 'status', 'travelers', 'total', 'financeInvoiceNumber', 'createdAt'], 'search' => ['reference', 'financeInvoiceNumber'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'travellers' => ['label' => 'Travellers', 'table' => 'TravelCustomer', 'columns' => ['name', 'email', 'phone', 'createdAt'], 'search' => ['name', 'email', 'phone'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'deposits' => ['label' => 'Deposits', 'table' => 'TravelUnallocatedDeposit', 'columns' => ['paymentNumber', 'date', 'amount', 'method', 'reference'], 'search' => ['paymentNumber', 'reference'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK']],
        ],
        'finance' => [
            'invoices' => ['label' => 'Customer invoices', 'table' => 'CustomerInvoice', 'columns' => ['number', 'date', 'dueDate', 'total', 'paid', 'balance', 'status', 'einvoiceStatus'], 'search' => ['number', 'externalReference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'receipts' => ['label' => 'Customer payments', 'table' => 'CustomerPayment', 'columns' => ['number', 'date', 'amount', 'method', 'reference', 'status'], 'search' => ['number', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'supplier-bills' => ['label' => 'Supplier bills', 'table' => 'SupplierInvoice', 'columns' => ['number', 'date', 'dueDate', 'total', 'paid', 'balance', 'status'], 'search' => ['number', 'externalReference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'supplier-payments' => ['label' => 'Supplier payments', 'table' => 'SupplierPayment', 'columns' => ['number', 'date', 'amount', 'method', 'reference', 'status'], 'search' => ['number', 'reference'], 'order' => 'date', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
        ],
        'hr' => [
            'employees' => ['label' => 'Employees', 'table' => 'AtlasEmployee', 'columns' => ['employeeNo', 'fullName', 'employmentStatus', 'department', 'jobTitle', 'startDate'], 'search' => ['employeeNo', 'fullName', 'department'], 'order' => 'fullName', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'leave' => ['label' => 'Leave', 'table' => 'AtlasHrLeaveRequest', 'columns' => ['leaveType', 'startDate', 'endDate', 'status', 'createdAt'], 'search' => ['leaveType'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'claims' => ['label' => 'Claims', 'table' => 'AtlasHrClaim', 'columns' => ['claimDate', 'category', 'description', 'amount', 'status'], 'search' => ['category', 'description'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'attendance' => ['label' => 'Attendance', 'table' => 'AtlasHrAttendance', 'columns' => ['clockIn', 'clockOut', 'workedMinutes', 'status', 'mode'], 'search' => [], 'order' => 'clockIn', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER']],
            'payroll' => ['label' => 'Payroll', 'table' => 'AtlasPayrollRun', 'columns' => ['year', 'month', 'status', 'approvedAt', 'createdAt'], 'search' => [], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
        ],
        'settings' => [
            'company' => ['label' => 'Company profile', 'table' => 'TravelCompanyProfile', 'columns' => ['name', 'registrationNumber', 'tin', 'updatedAt'], 'search' => ['name'], 'order' => 'updatedAt', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT']],
            'branches' => ['label' => 'Branches', 'table' => 'AtlasBranch', 'columns' => ['code', 'name', 'isHeadOffice', 'active', 'phone'], 'search' => ['code', 'name'], 'order' => 'name', 'roles' => ['OWNER', 'ADMIN']],
            'team' => ['label' => 'Account & users', 'table' => 'AtlasCompanyMembership', 'columns' => ['userId', 'role', 'active', 'createdAt'], 'search' => [], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN']],
            'whatsapp' => ['label' => 'WhatsApp routing', 'table' => 'WhatsAppNumberMapping', 'columns' => ['displayPhoneNumber', 'targetPackageName', 'isActive', 'createdAt'], 'search' => ['displayPhoneNumber', 'targetPackageName'], 'order' => 'createdAt', 'roles' => ['OWNER', 'ADMIN']],
        ],
    ];

    public static function definition(string $module, string $resource): ?array
    {
        return self::MODULES[$module][$resource] ?? null;
    }
}
