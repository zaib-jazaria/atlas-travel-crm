<?php

namespace App\Services\Travel;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class TicketingDashboardService
{
    private const TIMEZONE = 'Asia/Kuala_Lumpur';

    public function can(Request $request, string $permission): bool
    {
        $permissions = $request->attributes->get('atlas.permissions');
        if (! is_array($permissions)) {
            return in_array($request->attributes->get('atlas.role'), ['CLERK', 'TICKETING'], true);
        }

        return (str_ends_with($permission, '.view') && in_array('travel.view', $permissions, true)) || in_array($permission, $permissions, true)
            || (str_ends_with($permission, '.view') && in_array(substr($permission, 0, -5).'.manage', $permissions, true));
    }

    /** @return array<string, mixed> */
    public function data(Request $request): array
    {
        $enquiriesAllowed = $this->can($request, 'travel.enquiries.view');
        $bookingsAllowed = $this->can($request, 'travel.bookings.view');
        $monthStart = CarbonImmutable::now(self::TIMEZONE)->startOfMonth();
        $now = CarbonImmutable::now();
        $actions = [];
        if ($enquiriesAllowed) {
            $actions[] = ['type' => 'recent-enquiries', 'label' => 'New enquiries', 'detail' => 'Still new · received in the last 48 hours',
                'count' => $this->recentEnquiries($request)->count(), 'tone' => 'amber',
                'recordsUrl' => route('dashboard.ticketing.records', ['type' => 'recent-enquiries'], false)];
        }
        if ($bookingsAllowed) {
            $actions[] = ['type' => 'awaiting-approval', 'label' => 'Waiting for customer approval',
                'detail' => 'Sent bookings · no acceptance or rejection yet',
                'count' => $this->awaitingApproval($request)->count(), 'tone' => 'blue',
                'recordsUrl' => route('dashboard.ticketing.records', ['type' => 'awaiting-approval'], false)];
        }
        $outcomes = ['won' => 0, 'lost' => 0, 'inProgress' => 0];
        if ($enquiriesAllowed) {
            $counts = $this->enquiries($request)->where('createdAt', '>=', $monthStart->utc())->where('createdAt', '<=', $now)
                ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->get();
            foreach ($counts as $row) {
                $key = match ($row->status) {
                    'WON' => 'won', 'LOST' => 'lost', default => 'inProgress'
                };
                $outcomes[$key] += (int) $row->total;
            }
        }
        $trend = [];
        if ($bookingsAllowed) {
            for ($offset = 5; $offset >= 0; $offset--) {
                $start = $monthStart->subMonths($offset);
                $end = $start->addMonth();
                $rows = $this->bookings($request)->where('booking.createdAt', '>=', $start->utc())
                    ->where('booking.createdAt', '<', $end->utc())->where('booking.createdAt', '<=', $now)
                    ->select('booking.status')->selectRaw('COUNT(*) as total_count, COALESCE(SUM(total), 0) as total_value, COALESCE(SUM(travelers), 0) as total_travelers')
                    ->groupBy('booking.status')->get()->keyBy('status');
                $trend[] = ['label' => $start->format('M'), 'month' => $start->format('M Y'),
                    'confirmed' => (int) ($rows->get('CONFIRMED')->total_count ?? 0),
                    'quoted' => (int) ($rows->get('QUOTED')->total_count ?? 0),
                    'cancelled' => (int) ($rows->get('CANCELLED')->total_count ?? 0),
                    'confirmedValue' => (float) ($rows->get('CONFIRMED')->total_value ?? 0),
                    'travelers' => (int) ($rows->get('CONFIRMED')->total_travelers ?? 0)];
            }
        }
        $current = $trend[array_key_last($trend)] ?? null;

        return ['access' => ['enquiries' => $enquiriesAllowed, 'bookings' => $bookingsAllowed,
            'createEnquiry' => $this->can($request, 'travel.enquiries.manage'), 'createBooking' => $this->can($request, 'travel.bookings.manage')],
            'actions' => $actions, 'outcomes' => $outcomes, 'bookingTrend' => $trend,
            'metrics' => ['confirmedThisMonth' => $current['confirmed'] ?? 0, 'confirmedValue' => $current['confirmedValue'] ?? 0,
                'travelersThisMonth' => $current['travelers'] ?? 0,
                'openQuotes' => $bookingsAllowed ? $this->bookings($request)->where('booking.status', 'QUOTED')->count() : 0],
            'period' => $monthStart->format('F Y'), 'asOf' => CarbonImmutable::now(self::TIMEZONE)->format('d/m/Y H:i')];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function records(Request $request, string $type): LengthAwarePaginator
    {
        abort_unless(in_array($type, ['recent-enquiries', 'awaiting-approval'], true), 404);
        $isEnquiry = $type === 'recent-enquiries';
        abort_unless($this->can($request, $isEnquiry ? 'travel.enquiries.view' : 'travel.bookings.view'), 403);
        $query = $isEnquiry ? $this->recentEnquiries($request) : $this->awaitingApproval($request);
        if ($isEnquiry) {
            $query->select(['id', 'reference', 'customerName', 'requestedDestination', 'phone', 'email', 'createdAt', 'status'])
                ->orderByDesc('createdAt')->orderBy('id');
        } else {
            $companyId = $request->attributes->get('atlas.company')->id;
            $query->leftJoin('TravelCustomer as customer', fn ($join) => $join->on('customer.id', '=', 'booking.customerId')->where('customer.accountBookId', $companyId))
                ->leftJoin('TravelPackage as package', fn ($join) => $join->on('package.id', '=', 'booking.packageId')->where('package.accountBookId', $companyId))
                ->select(['booking.id', 'booking.reference', 'booking.status', 'booking.total', 'quote.createdAt', 'quote.expiresAt',
                    'customer.name as customerName', 'customer.email', 'customer.phone', 'package.destination as requestedDestination'])
                ->orderBy('quote.createdAt')->orderBy('booking.id');
        }

        return $query->paginate(10)->through(function (object $row) use ($isEnquiry, $request): array {
            $resource = $isEnquiry ? 'enquiries' : 'bookings';
            $href = $this->can($request, 'travel.'.$resource.'.manage')
                ? route($resource.'.edit', ['id' => $row->id], false)
                : route('resources.index', ['module' => 'travel', 'resource' => $resource, 'search' => $row->reference], false);

            return ['id' => $row->id, 'reference' => $row->reference, 'status' => $row->status, 'customerName' => $row->customerName,
                'destination' => $row->requestedDestination, 'contact' => $row->phone ?: $row->email,
                'date' => CarbonImmutable::parse($row->createdAt, 'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d'),
                'expiresOn' => $isEnquiry ? null : CarbonImmutable::parse($row->expiresAt, 'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d'),
                'amount' => $isEnquiry ? null : (float) $row->total, 'href' => $href];
        });
    }

    private function enquiries(Request $request): Builder
    {
        return DB::table('TravelEnquiry')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('assignedToUserId', $request->user()->id);
    }

    private function recentEnquiries(Request $request): Builder
    {
        return $this->enquiries($request)->where('status', 'NEW')->where('createdAt', '>=', now()->subHours(48))->where('createdAt', '<=', now());
    }

    private function bookings(Request $request): Builder
    {
        return DB::table('TravelBooking as booking')->where('booking.accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('booking.salesUserId', $request->user()->id);
    }

    private function awaitingApproval(Request $request): Builder
    {
        return $this->bookings($request)->join('TravelQuoteRevision as quote', 'quote.bookingId', '=', 'booking.id')
            ->where('booking.status', 'QUOTED')->where('quote.status', 'SENT')->where('quote.expiresAt', '>', now())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('TravelQuoteRevision as newer')
                ->whereColumn('newer.bookingId', 'quote.bookingId')->whereColumn('newer.version', '>', 'quote.version'));
    }
}
