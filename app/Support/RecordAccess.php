<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RecordAccess
{
    public static function restricted(Request $request): bool
    {
        return ! $request->attributes->get('atlas.record_admin', in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true));
    }

    public static function workflowRole(Request $request): string
    {
        return self::restricted($request) ? 'CLERK' : $request->attributes->get('atlas.role');
    }

    public static function table(Request $request, string $table): Builder
    {
        $query = DB::table($table);

        return self::scope($request, $query, $table);
    }

    public static function scope(Request $request, Builder $query, string $table, ?string $alias = null, bool $includeReview = true): Builder
    {
        $companyId = $request->attributes->get('atlas.company')?->id;
        abort_unless(is_string($companyId) && $companyId !== '', 403, 'A verified agency context is required.');
        $query->where(($alias ?? $table).'.accountBookId', $companyId);
        if (! self::restricted($request)) {
            return $query;
        }

        $userId = $request->user()->id;
        $prefix = ($alias ?? $table).'.';
        $column = match ($table) {
            'TravelEnquiry', 'TravelConversation' => 'assignedToUserId',
            'TravelBooking' => 'salesUserId',
            'TravelReminder' => 'assigneeId',
            'TravelPackage', 'TravelDeparture', 'TravelUnallocatedDeposit' => 'created_by_id',
            'AtlasEmployee' => 'userId',
            'AtlasCashTransaction', 'AtlasFundTransfer', 'AtlasPayrollRun', 'AtlasBookingRefund', 'AtlasBookingRefundDebitNote' => 'createdById',
            default => null,
        };

        if ($column !== null) {
            return $query->where($prefix.$column, $userId);
        }

        if (in_array($table, ['TravelCustomer', 'CustomerInvoice', 'CustomerPayment'], true)
            && (! Schema::hasTable('TravelBooking') || ($table === 'CustomerPayment' && ! Schema::hasTable('TravelBookingPayment')))) {
            return $query->whereRaw('1 = 0');
        }

        $bookings = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('salesUserId', $userId);
        if ($table === 'TravelCustomer') {
            return $query->whereIn($prefix.'id', $bookings->select('customerId'));
        }
        if ($table === 'CustomerInvoice') {
            return $query->whereIn($prefix.'id', $bookings->whereNotNull('financeInvoiceId')->select('financeInvoiceId'));
        }
        if ($table === 'CustomerPayment') {
            return $query->whereIn($prefix.'id', DB::table('TravelBookingPayment')
                ->whereIn('bookingId', $bookings->select('id'))->select('financePaymentId'));
        }
        if (in_array($table, ['AtlasHrLeaveRequest', 'AtlasHrClaim', 'AtlasHrAttendance'], true)) {
            $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->select('id');
            $steps = [];
            if ($includeReview && $table !== 'AtlasHrAttendance' && Schema::hasTable('AtlasHrSetting')) {
                $key = $table === 'AtlasHrClaim' ? 'claims-approval' : 'leave-approval';
                $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
                $settings = is_string($raw) ? json_decode($raw, true) : $raw;
                if (($settings['enabled'] ?? true) !== false) {
                    $roles = collect($settings['steps'] ?? [])->pluck('role')
                        ->filter(fn ($role) => in_array($role, ['DIRECT_MANAGER', 'ADMIN', 'OWNER'], true))->values()->all();
                    $steps = array_keys($roles ?: [$settings['approverRole'] ?? 'ADMIN'], 'DIRECT_MANAGER', true);
                }
            }

            return $query->where(function (Builder $visible) use ($employees, $prefix, $steps, $userId): void {
                $visible->whereIn($prefix.'employeeId', (clone $employees)->where('userId', $userId));
                if ($steps !== []) {
                    $visible->orWhere(function (Builder $review) use ($employees, $prefix, $steps, $userId): void {
                        $review->where($prefix.'status', 'PENDING')->whereIn($prefix.'approvalStep', $steps)
                            ->whereIn($prefix.'employeeId', (clone $employees)->where('managerUserId', $userId));
                    });
                }
            });
        }

        return $query->whereRaw('1 = 0');
    }

    public static function permitsRoute(Request $request): bool
    {
        $name = $request->route()?->getName();
        if (in_array($name, ['dashboard', 'dashboard.ticketing.records', 'today', 'modules.show', 'resources.index',
            'assistant.conversations.store', 'assistant.conversations.index', 'assistant.conversations.destroy', 'assistant.conversations.show', 'assistant.conversations.status',
            'assistant.messages.store', 'assistant.messages.attachments.store', 'assistant.messages.process',
            'assistant.proposals.update', 'assistant.proposals.claim-options', 'assistant.proposals.payroll-options', 'assistant.proposals.attachments.store', 'assistant.proposals.leave-options',
            'assistant.proposals.approve', 'assistant.proposals.reject',
            'administration.users.index', 'administration.users.show', 'company.switch', 'company.logo', 'profile.photo', 'profile.edit', 'profile.update', 'finance.overview', 'finance.documents.show', 'finance.invoices.pdf',
            'travel.invoices.index', 'travel.invoices.show', 'travel.invoices.pdf', 'travel.invoices.email',
            'travel.payments', 'travel.payments.receipts', 'travel.payments.proof',
            'travel.whatsapp', 'travel.whatsapp.show', 'travel.whatsapp.send', 'travel.whatsapp.quote',
            'travel.whatsapp.assign', 'travel.whatsapp.status',
            'travel.passengers', 'travel.reminders', 'travel.reminders.close', 'travel.commissions', 'travel.commissions.decision',
            'bookings.accepted-quote.pdf', 'bookings.quote-link', 'bookings.quote-link.mark-sent', 'bookings.confirm', 'bookings.edit-requests.store',
            'packages.details', 'packages.itinerary.store', 'packages.itinerary.destroy', 'packages.components.save',
            'attendance.clock-in', 'attendance.clock-out',
            'finance.cash-payments', 'finance.cash-receipts', 'finance.transfers', 'finance.refunds.index'], true)) {
            return true;
        }

        return $name !== null && preg_match('/^(?:enquiries|bookings|packages|departures|leave|claims)\.(?:create|store|edit|update|destroy|import|decision|attachment)$|^bookings\.passengers(?:\.(?:store|update|destroy))?$|^travellers\.(?:edit|update|destroy)$/D', $name) === 1;
    }
}
