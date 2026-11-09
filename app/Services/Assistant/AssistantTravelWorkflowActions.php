<?php

namespace App\Services\Assistant;

use App\Support\AccessPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Company-scoped Travel reads and approval-gated operations that mirror the Travel controllers. */
final class AssistantTravelWorkflowActions
{
    public function authorizeRead(AssistantActor $actor, array $args): void
    {
        abort_unless($actor->allowsPermission('use-assistant'), 403);
        $operation = (string) ($args['operation'] ?? '');
        $permission = match ($operation) {
            'package_details' => 'travel.packages.view',
            'departure_availability' => 'travel.departures.view',
            'passengers', 'passenger_manifest' => 'manage-visa-pipeline',
            'booking_documents' => 'travel.bookings.view',
            'tour_operations' => 'travel.tour-load.view',
            'commissions' => 'travel.commissions.view',
            'reminders' => 'travel.reminders.view',
            'deposits' => 'travel.payments.view',
            default => null,
        };
        abort_unless($permission && $actor->allowsPermission($permission), 403);
    }

    public function authorizeWrite(AssistantActor $actor, array $args): void
    {
        abort_unless($actor->allowsPermission('use-assistant'), 403);
        $operation = (string) ($args['operation'] ?? '');
        $role = $actor->role;
        $allowed = match ($operation) {
            'save_departure' => in_array($role, ['OWNER', 'ADMIN'], true) && $actor->allowsPermission('travel.departures.manage'),
            'save_passenger' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true)
                && $actor->allowsPermission('travel.passengers.manage')
                && $actor->allowsPermission('manage-visa-pipeline'),
            'save_room' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) && $actor->allowsPermission('travel.tour-load.manage'),
            'save_cost_component', 'save_allotment' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) && $actor->allowsPermission('travel.tour-load.manage'),
            'update_commission' => in_array($role, ['OWNER', 'ADMIN'], true)
                && $actor->allowsPermission('travel.commissions.manage')
                && $actor->allowsPermission('override-commission'),
            'decide_commission' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
                && $actor->allowsPermission('travel.commissions.'.AccessPermissions::decisionAction($args['status'] ?? null)),
            'close_reminder' => $role !== 'VIEWER' && $actor->allowsPermission('travel.reminders.manage'),
            default => false,
        };
        abort_unless($allowed, 403);
        if ($operation === 'save_passenger' && $role === 'CLERK' && ! empty($args['bookingId'])) {
            abort_unless(DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $args['bookingId'])
                ->where('salesUserId', $actor->user->id)->exists(), 404);
        }
        if ($operation === 'close_reminder' && $role === 'CLERK' && ! empty($args['reminderId'])) {
            abort_unless(DB::table('TravelReminder')->where('accountBookId', $actor->companyId)->where('id', $args['reminderId'])
                ->where('assigneeId', $actor->user->id)->exists(), 404);
        }
    }

    public function read(AssistantActor $actor, array $args): array
    {
        $companyId = $actor->companyId;
        $op = (string) $args['operation'];
        $query = trim((string) ($args['query'] ?? ''));
        $booking = in_array($op, ['passengers', 'booking_documents'], true)
            ? $this->booking($actor, $args, false)
            : null;

        return match ($op) {
            'package_details' => $this->packageDetails($actor, $args, $query),
            'departure_availability' => $this->departureAvailability($actor, $args, $query),
            'passengers' => $booking ? $this->passengerDetails($booking) : ['passengers' => []],
            'passenger_manifest' => $this->passengerManifest($actor, $args),
            'tour_operations' => $this->tourOperations($actor, $args, $query),
            'commissions' => $this->commissions($actor, $args, $query),
            'reminders' => ['reminders' => DB::table('TravelReminder')->where('accountBookId', $companyId)->where('status', 'OPEN')
                ->when($actor->role === 'CLERK', fn ($q) => $q->where('assigneeId', $actor->user->id))
                ->orderBy('dueAt')->limit(50)->get(['title', 'detail', 'kind', 'dueAt', 'targetType', 'targetId'])->all()],
            'deposits' => $this->unallocatedDeposits($actor, $query),
            'booking_documents' => $booking ? $this->bookingDocuments($actor, $booking) : ['documents' => []],
            default => throw new \InvalidArgumentException('Unsupported Travel read operation.'),
        };
    }

    public function validate(AssistantActor $actor, array $args): array
    {
        $op = (string) ($args['operation'] ?? '');
        $values = match ($op) {
            'save_departure' => $this->validateDeparture($actor, $args),
            'save_passenger' => $this->validatePassenger($actor, $args),
            'save_room' => $this->validateRoom($actor, $args),
            'save_cost_component' => $this->validateCost($actor, $args),
            'save_allotment' => $this->validateAllotment($actor, $args),
            'update_commission' => $this->validateCommission($actor, $args),
            'decide_commission' => $this->validateCommissionDecision($actor, $args),
            'close_reminder' => $this->validateReminder($actor, $args),
            default => throw new \InvalidArgumentException('Unsupported Travel operation.'),
        };

        return ['operation' => $op, ...$values, '_missing_fields' => []];
    }

    public function preview(array $args): array
    {
        $operation = (string) $args['operation'];
        $title = match ($operation) {
            'save_departure' => isset($args['departureId']) ? 'Update departure' : 'Create departure',
            'save_passenger' => isset($args['passengerId']) ? 'Update passenger record' : 'Add passenger record',
            'save_room' => isset($args['roomId']) ? 'Update room' : 'Add room',
            'save_cost_component' => isset($args['componentId']) ? 'Update tour cost' : 'Add tour cost',
            'save_allotment' => isset($args['allotmentId']) ? 'Update supplier allotment' : 'Add supplier allotment',
            'update_commission' => 'Update pending commission',
            'decide_commission' => 'Change commission status',
            'close_reminder' => 'Close travel reminder',
            default => 'Review Travel change',
        };
        $sideEffect = match ($operation) {
            'save_departure' => 'Departure availability and confirmed-seat capacity will be checked again when approved.',
            'save_passenger' => 'Passenger data is saved only after approval. Passport and visa checks require staff verification.',
            'save_cost_component' => 'This saves a cost component only; it does not post a supplier bill or payment.',
            'save_allotment' => 'This changes the supplier allotment record only; no supplier accounting or payment is posted.',
            'decide_commission' => 'The existing commission status transition is checked again when approved.',
            default => 'The change is saved only after approval and final server-side validation.',
        };

        return ['title' => $title, 'summary' => $this->summary($operation, $args),
            'details' => array_diff_key($args, array_flip(['operation', 'continueProposalId'])),
            'side_effects' => [$sideEffect]];
    }

    public function fingerprint(AssistantActor $actor, array $args): array
    {
        $op = (string) $args['operation'];
        $company = $actor->companyId;
        $tableAndId = match ($op) {
            'save_departure' => ['TravelDeparture', $args['departureId'] ?? null],
            'save_passenger' => ['TravelPassenger', $args['passengerId'] ?? null],
            'save_room' => ['TravelRoom', $args['roomId'] ?? null],
            'save_cost_component' => ['TourCostComponent', $args['componentId'] ?? null],
            'save_allotment' => ['TourAllotment', $args['allotmentId'] ?? null],
            'update_commission', 'decide_commission' => ['TravelBooking', $args['bookingId'] ?? null],
            'close_reminder' => ['TravelReminder', $args['reminderId'] ?? null],
            default => [null, null],
        };
        $row = $tableAndId[0] && $tableAndId[1] ? DB::table($tableAndId[0])->where('id', $tableAndId[1])->first() : null;
        $departureId = $args['departureId'] ?? ($row->departureId ?? null);
        $bookingId = $args['bookingId'] ?? ($row->bookingId ?? null);
        $roomId = $args['roomId'] ?? ($row->roomId ?? null);
        $fingerprint = ['action' => 'travel.workflow.prepare.v1', 'operation' => $op,
            'target_id' => $row->id ?? null, 'target_hash' => $row ? hash('sha256', json_encode((array) $row)) : null];
        if ($departureId) {
            $departure = DB::table('TravelDeparture')->where('accountBookId', $company)->where('id', $departureId)->first();
            $fingerprint['departure_hash'] = $departure ? hash('sha256', json_encode((array) $departure)) : null;
            $fingerprint['confirmed_seats'] = DB::table('TravelBooking')->where('accountBookId', $company)->where('departureId', $departureId)->where('status', 'CONFIRMED')->sum('travelers');
        }
        if ($bookingId) {
            $booking = DB::table('TravelBooking')->where('accountBookId', $company)->where('id', $bookingId)->first();
            $fingerprint['booking_hash'] = $booking ? hash('sha256', json_encode((array) $booking)) : null;
        }
        if ($roomId) {
            $fingerprint['room_occupancy'] = DB::table('TravelPassenger')->where('roomId', $roomId)->count();
        }

        return $fingerprint;
    }

    public function execute(AssistantActor $actor, array $args): array
    {
        $clean = $this->validate($actor, $args);
        unset($clean['_missing_fields']);

        return match ($clean['operation']) {
            'save_departure' => $this->executeDeparture($actor, $clean),
            'save_passenger' => $this->executePassenger($actor, $clean),
            'save_room' => $this->executeRoom($actor, $clean),
            'save_cost_component' => $this->executeCost($actor, $clean),
            'save_allotment' => $this->executeAllotment($actor, $clean),
            'update_commission' => $this->executeCommission($actor, $clean),
            'decide_commission' => $this->executeCommissionDecision($actor, $clean),
            'close_reminder' => $this->executeReminder($actor, $clean),
            default => throw new \InvalidArgumentException('Unsupported Travel operation.'),
        };
    }

    private function packageDetails(AssistantActor $actor, array $args, string $query): array
    {
        $q = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('active', true);
        if (! empty($args['packageId'])) {
            $q->where('id', $args['packageId']);
        } elseif ($query !== '') {
            $q->where(fn ($b) => $b->where('name', 'like', "%{$query}%")->orWhere('code', 'like', "%{$query}%")->orWhere('destination', 'like', "%{$query}%"));
        }
        $rows = $q->orderBy('name')->limit(10)->get();
        $packages = $rows->map(fn ($p) => [...(array) $p, 'itinerary' => DB::table('TravelItineraryDay')->where('packageId', $p->id)->orderBy('dayNumber')->get(['dayNumber', 'title', 'description', 'meals'])->all()])->all();

        return ['packages' => $packages];
    }

    private function departureAvailability(AssistantActor $actor, array $args, string $query): array
    {
        $rows = DB::table('TravelDeparture as d')->join('TravelPackage as p', function ($join) use ($actor): void {
            $join->on('p.id', '=', 'd.packageId')->where('p.accountBookId', '=', $actor->companyId);
        })->where('d.accountBookId', $actor->companyId)->whereNotIn('d.status', ['CANCELLED', 'COMPLETED'])
            ->when(! empty($args['departureId']), fn ($b) => $b->where('d.id', $args['departureId']))
            ->when(! empty($args['departureDate']), fn ($b) => $b->whereDate('d.departureDate', $args['departureDate']))
            ->when($query !== '', fn ($b) => $b->where(fn ($x) => $x->where('p.name', 'like', "%{$query}%")->orWhere('p.destination', 'like', "%{$query}%")))
            ->when(! empty($args['packageId']), fn ($b) => $b->where('d.packageId', $args['packageId']))
            ->orderBy('d.departureDate')->limit(30)->get(['d.id', 'd.packageId', 'd.departureDate', 'd.returnDate', 'd.minimumPax', 'd.maximumPax', 'd.status', 'p.name as packageName', 'p.destination']);

        return ['departures' => $rows->map(function ($d) use ($actor): array {
            $confirmed = (int) DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('departureId', $d->id)->where('status', 'CONFIRMED')->sum('travelers');

            return [...(array) $d, 'confirmedSeats' => $confirmed, 'remainingSeats' => $d->maximumPax === null ? null : max(0, (int) $d->maximumPax - $confirmed)];
        })->all()];
    }

    private function passengerDetails(?object $booking): array
    {
        return ['booking' => ['reference' => $booking->reference, 'status' => $booking->status, 'travelers' => $booking->travelers],
            'passengers' => DB::table('TravelPassenger')->where('bookingId', $booking->id)->orderBy('createdAt')->get([
                'id', 'fullName', 'category', 'gender', 'dateOfBirth', 'nationality', 'visaStatus', 'passportChecked', 'visaDocsChecked', 'ticketChecked', 'roomId', 'notes'])->all()];
    }

    private function passengerManifest(AssistantActor $actor, array $args): array
    {
        $departureMonth = trim((string) ($args['departureMonth'] ?? ''));
        $monthly = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $departureMonth) === 1;
        abort_if($departureMonth !== '' && ! $monthly, 422, 'Departure month must use YYYY-MM format.');
        $periodStart = $monthly ? $departureMonth.'-01' : null;
        $periodEnd = $monthly ? date('Y-m-t', strtotime($periodStart)) : null;
        $departure = DB::table('TravelDeparture as d')->join('TravelPackage as p', function ($join) use ($actor): void {
            $join->on('p.id', '=', 'd.packageId')->where('p.accountBookId', '=', $actor->companyId);
        })->where('d.accountBookId', $actor->companyId)
            ->when(! empty($args['departureId']), fn ($q) => $q->where('d.id', $args['departureId']))
            ->when(! empty($args['departureDate']), fn ($q) => $q->whereDate('d.departureDate', $args['departureDate']))
            ->when($monthly, fn ($q) => $q->whereBetween('d.departureDate', [$periodStart, $periodEnd]))
            ->when(! empty($args['query']), fn ($q) => $q->where(fn ($search) => $search
                ->where('p.name', 'like', '%'.trim($args['query']).'%')
                ->orWhere('d.id', $args['query'])))
            ->orderBy('d.departureDate')->when(! $monthly, fn ($q) => $q->limit(2))
            ->get(['d.id', 'd.departureDate', 'd.returnDate', 'p.name as packageName']);

        if ($monthly) {
            return $this->monthlyPassengerManifest($actor, $departureMonth, $departure);
        }

        abort_if($departure->count() > 1, 422, 'More than one departure matches. Please provide a departure date or select a specific departure.');
        $departure = $departure->first();
        if (! $departure) {
            return ['manifest' => null, 'passengers' => [], 'rooming' => []];
        }

        $rows = DB::table('TravelBooking as booking')->join('TravelPassenger as passenger', 'passenger.bookingId', '=', 'booking.id')
            ->leftJoin('TravelRoom as room', 'room.id', '=', 'passenger.roomId')
            ->where('booking.accountBookId', $actor->companyId)->where('booking.departureId', $departure->id)
            ->where('booking.status', 'CONFIRMED')
            ->when($actor->role === 'CLERK', fn ($q) => $q->where('booking.salesUserId', $actor->user->id))
            ->orderBy('booking.reference')->orderBy('passenger.fullName')
            ->get(['booking.reference as bookingReference', 'passenger.id', 'passenger.fullName', 'passenger.category',
                'passenger.gender', 'passenger.dateOfBirth', 'passenger.nationality', 'passenger.visaStatus',
                'passenger.passportChecked', 'passenger.visaDocsChecked', 'passenger.ticketChecked',
                'room.id as roomId', 'room.label as roomLabel', 'room.type as roomType']);

        $passengers = $rows->map(fn (object $row): array => (array) $row)->all();
        $rooming = $rows->groupBy(fn (object $row): string => $row->roomId ?: '__unassigned__')
            ->map(fn ($group, string $roomId): array => [
                'roomId' => $roomId === '__unassigned__' ? null : $roomId,
                'roomLabel' => $group->first()->roomLabel ?? 'Not assigned',
                'roomType' => $group->first()->roomType,
                'passengers' => $group->map(fn (object $row): string => $row->fullName)->values()->all(),
                'count' => $group->count(),
            ])->values()->all();

        return ['manifest' => (array) $departure, 'passengerCount' => count($passengers),
            'passengers' => $passengers, 'rooming' => $rooming,
            'unassignedRoomCount' => collect($passengers)->whereNull('roomId')->count(),
            'verificationOutstandingCount' => collect($passengers)->filter(fn (array $passenger): bool => ! $passenger['passportChecked'] || ! $passenger['visaDocsChecked'] || ! $passenger['ticketChecked'])->count()];
    }

    private function monthlyPassengerManifest(AssistantActor $actor, string $month, Collection $departures): array
    {
        if ($departures->isEmpty()) {
            return ['period' => $month, 'totalConfirmedPax' => 0, 'listedPassengerRecords' => 0,
                'passengerRecordsOutstanding' => 0, 'departures' => [], 'passengers' => []];
        }

        $departureIds = $departures->pluck('id')->all();
        $bookings = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->whereIn('departureId', $departureIds)
            ->where('status', 'CONFIRMED')->when($actor->role === 'CLERK', fn ($q) => $q->where('salesUserId', $actor->user->id))
            ->orderBy('reference')->get(['id', 'departureId', 'reference', 'travelers']);
        $bookingIds = $bookings->pluck('id')->all();
        $passengers = $bookingIds === [] ? collect() : DB::table('TravelPassenger as passenger')
            ->join('TravelBooking as booking', 'booking.id', '=', 'passenger.bookingId')
            ->leftJoin('TravelRoom as room', 'room.id', '=', 'passenger.roomId')
            ->where('booking.accountBookId', $actor->companyId)->whereIn('booking.id', $bookingIds)
            ->where('booking.status', 'CONFIRMED')
            ->orderBy('booking.reference')->orderBy('passenger.fullName')
            ->get(['booking.id as bookingId', 'booking.departureId', 'booking.reference as bookingReference',
                'passenger.fullName', 'passenger.category', 'passenger.dateOfBirth', 'passenger.nationality',
                'passenger.visaStatus', 'passenger.passportChecked', 'passenger.visaDocsChecked', 'passenger.ticketChecked',
                'room.label as roomLabel']);

        $bookingGroups = $bookings->groupBy('departureId');
        $passengerGroups = $passengers->groupBy('departureId');
        $departureSummaries = $departures->map(function (object $row) use ($bookingGroups, $passengerGroups): array {
            $departureBookings = $bookingGroups->get($row->id, collect());
            $departurePassengers = $passengerGroups->get($row->id, collect());
            $confirmedPax = (int) $departureBookings->sum('travelers');

            return ['departureDate' => substr((string) $row->departureDate, 0, 10), 'packageName' => $row->packageName,
                'confirmedPax' => $confirmedPax, 'bookingCount' => $departureBookings->count(),
                'listedPassengerRecords' => $departurePassengers->count(),
                'passengerRecordsOutstanding' => max(0, $confirmedPax - $departurePassengers->count())];
        })->all();
        $passengerDetails = $passengers->map(function (object $passenger) use ($departures): array {
            $departure = $departures->firstWhere('id', $passenger->departureId);

            return ['departureDate' => $departure ? substr((string) $departure->departureDate, 0, 10) : null,
                'packageName' => $departure?->packageName, 'bookingReference' => $passenger->bookingReference,
                'fullName' => $passenger->fullName, 'category' => $passenger->category, 'dateOfBirth' => $passenger->dateOfBirth,
                'nationality' => $passenger->nationality, 'visaStatus' => $passenger->visaStatus,
                'passportChecked' => (bool) $passenger->passportChecked, 'visaDocsChecked' => (bool) $passenger->visaDocsChecked,
                'ticketChecked' => (bool) $passenger->ticketChecked, 'room' => $passenger->roomLabel];
        })->all();
        $totalConfirmedPax = (int) $bookings->sum('travelers');

        return ['period' => $month, 'totalConfirmedPax' => $totalConfirmedPax,
            'listedPassengerRecords' => $passengers->count(),
            'passengerRecordsOutstanding' => max(0, $totalConfirmedPax - $passengers->count()),
            'departures' => $departureSummaries, 'passengers' => $passengerDetails];
    }

    private function tourOperations(AssistantActor $actor, array $args, string $query): array
    {
        $q = DB::table('TravelDeparture as d')->join('TravelPackage as p', function ($join): void {
            $join->on('p.id', '=', 'd.packageId')->on('p.accountBookId', '=', 'd.accountBookId');
        })->where('d.accountBookId', $actor->companyId)->where('p.accountBookId', $actor->companyId)
            ->when(! empty($args['departureId']), fn ($b) => $b->where('d.id', $args['departureId']))
            ->when(! empty($args['departureDate']), fn ($b) => $b->whereDate('d.departureDate', $args['departureDate']))
            ->when($query !== '', fn ($b) => $b->where('p.name', 'like', "%{$query}%"))->orderBy('d.departureDate')->limit(10);
        $departures = $q->get(['d.id', 'd.departureDate', 'd.returnDate', 'd.minimumPax', 'd.maximumPax', 'd.status', 'p.name as packageName']);
        $result = [];
        foreach ($departures as $d) {
            $sheet = DB::table('TourCostSheet')->where('accountBookId', $actor->companyId)->where('departureId', $d->id)->first();
            $confirmedBookings = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('departureId', $d->id)->where('status', 'CONFIRMED')
                ->when($actor->role === 'CLERK', fn ($b) => $b->where('salesUserId', $actor->user->id));
            $pax = (int) (clone $confirmedBookings)->sum('travelers');
            $revenue = (float) (clone $confirmedBookings)->sum('total');
            $components = $sheet ? DB::table('TourCostComponent')->where('costSheetId', $sheet->id)->get() : collect();
            $allotments = DB::table('TourAllotment')->where('accountBookId', $actor->companyId)->where('departureId', $d->id)->orderBy('releaseDeadlineDate')->get();
            $fixedCost = 0.0;
            $variableCost = 0.0;
            $fxExposure = 0.0;
            foreach ($components as $component) {
                $baseCost = (float) $component->quantity * (float) $component->unitCostOriginal;
                $lockedRate = (float) $component->lockedFxRate;
                if ($component->costBasis === 'FIXED') {
                    $fixedCost += $baseCost * $lockedRate;
                } else {
                    $variableCost += $baseCost * $lockedRate;
                }
                if ($component->currentFxRate !== null) {
                    $fxExposure += $baseCost * ((float) $component->currentFxRate - $lockedRate);
                }
            }
            $averageSell = $pax > 0 ? $revenue / $pax : null;
            $breakEven = $averageSell !== null && $averageSell > $variableCost
                ? (int) ceil($fixedCost / ($averageSell - $variableCost)) : null;
            $margin = $revenue - $fixedCost - ($variableCost * $pax);
            $activeDeadline = $allotments->first(fn ($allotment) => $allotment->status === 'ACTIVE')?->releaseDeadlineDate;
            $result[] = ['departure' => $d, 'confirmedPax' => $pax, 'sheet' => $sheet, 'costComponents' => $components->all(),
                'allotments' => $allotments->all(), 'fixedCostMyr' => round($fixedCost, 2), 'variableCostPerPaxMyr' => round($variableCost, 2),
                'costTotalMyr' => round($fixedCost + ($variableCost * $pax), 2), 'confirmedRevenueMyr' => round($revenue, 2),
                'averageSellPerPaxMyr' => $averageSell === null ? null : round($averageSell, 2),
                'breakEvenPax' => $breakEven, 'liveMarginMyr' => $sheet ? round($margin, 2) : null,
                'fxExposureMyr' => $sheet ? round($fxExposure, 2) : null, 'releaseDeadlineDate' => $activeDeadline];
        }

        return ['operations' => $result];
    }

    private function commissions(AssistantActor $actor, array $args, string $query): array
    {
        return ['commissions' => DB::table('TravelBooking as b')->leftJoin('TravelCustomer as c', function ($join): void {
            $join->on('c.id', '=', 'b.customerId')->on('c.accountBookId', '=', 'b.accountBookId');
        })->leftJoin('TravelPackage as p', function ($join): void {
            $join->on('p.id', '=', 'b.packageId')->on('p.accountBookId', '=', 'b.accountBookId');
        })
            ->where('b.accountBookId', $actor->companyId)->where('b.status', '<>', 'CANCELLED')
            ->when($actor->role === 'CLERK', fn ($q) => $q->where('b.salesUserId', $actor->user->id))
            ->when(! empty($args['status']), fn ($q) => $q->where('b.commissionStatus', strtoupper($args['status'])))
            ->when($query !== '', fn ($q) => $q->where('b.reference', 'like', "%{$query}%"))
            ->orderByDesc('b.createdAt')->limit(30)->get(['b.id as bookingId', 'b.reference', 'b.commissionType', 'b.commissionValue', 'b.commissionUnit', 'b.commissionAmount', 'b.commissionStatus', 'c.name as customer', 'p.name as package'])->all()];
    }

    private function unallocatedDeposits(AssistantActor $actor, string $query): array
    {
        $rows = DB::table('TravelUnallocatedDeposit as deposit')->join('TravelCustomer as customer', function ($join) use ($actor): void {
            $join->on('customer.id', '=', 'deposit.customerId')->where('customer.accountBookId', '=', $actor->companyId);
        })->where('deposit.accountBookId', $actor->companyId)
            ->when($query !== '', fn ($q) => $q->where(fn ($term) => $term->where('deposit.paymentNumber', 'like', "%{$query}%")
                ->orWhere('customer.name', 'like', "%{$query}%")))
            ->orderByDesc('deposit.date')->limit(50)
            ->get(['deposit.id', 'deposit.paymentNumber', 'deposit.amount', 'deposit.date', 'deposit.method', 'customer.id as customerId', 'customer.name as customerName']);

        return ['deposits' => $rows->map(function (object $row): array {
            $applied = (float) DB::table('CustomerPaymentApplication')->where('paymentId', function ($query) use ($row): void {
                $query->select('financePaymentId')->from('TravelUnallocatedDeposit')->where('id', $row->id);
            })->sum('amount');

            return [...(array) $row, 'appliedAmount' => round($applied, 2), 'remainingAmount' => round((float) $row->amount - $applied, 2)];
        })->filter(fn (array $row): bool => $row['remainingAmount'] > 0)->values()->all()];
    }

    private function bookingDocuments(AssistantActor $actor, object $booking): array
    {
        $invoice = $booking->financeInvoiceId ? DB::table('CustomerInvoice')->where('accountBookId', $booking->accountBookId)->where('id', $booking->financeInvoiceId)->first(['id', 'number', 'status', 'balance', 'currency']) : null;
        $latestQuote = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->first(['status', 'version']);
        $acceptedQuotePdf = $latestQuote?->status === 'ACCEPTED'
            ? route('bookings.accepted-quote.pdf', ['id' => $booking->id], false)
            : null;
        $canOpenFinanceReceipt = in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
        $receipts = DB::table('TravelBookingPayment')->where('bookingId', $booking->id)->orderByDesc('date')
            ->get(['paymentNumber', 'financePaymentId', 'amount', 'date', 'method'])
            ->map(fn (object $receipt): array => [...(array) $receipt, 'documentUrl' => $canOpenFinanceReceipt
                ? route('finance.documents.show', ['kind' => 'receipts', 'id' => $receipt->financePaymentId], false)
                : route('travel.payments', [], false)])->all();

        return ['bookingReference' => $booking->reference, 'bookingStatus' => $booking->status,
            'latestQuoteStatus' => $latestQuote?->status, 'latestQuoteVersion' => $latestQuote?->version,
            'acceptedQuotePdf' => $acceptedQuotePdf,
            'invoice' => $invoice ? [...(array) $invoice, 'pdf' => route('travel.invoices.pdf', ['id' => $invoice->id], false)] : null,
            'receipts' => $receipts,
            'bookingPage' => route('bookings.edit', ['id' => $booking->id], false)];
    }

    private function booking(AssistantActor $actor, array $args, bool $lock): ?object
    {
        $q = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
            ->when(! empty($args['bookingId']), fn ($b) => $b->where('id', $args['bookingId']))
            ->when(! empty($args['bookingReference']), fn ($b) => $b->where('reference', trim($args['bookingReference'])))
            ->when($actor->role === 'CLERK', fn ($b) => $b->where('salesUserId', $actor->user->id));
        if ($lock) {
            $q->lockForUpdate();
        }
        $matches = $q->limit(2)->get();
        abort_if($matches->count() > 1, 422, 'The booking reference is ambiguous.');

        return $matches->first();
    }

    private function validateDeparture(AssistantActor $actor, array $a): array
    {
        $v = validator($a, ['packageId' => ['required', 'uuid'], 'departureId' => ['nullable', 'uuid'], 'departureDate' => ['required', 'date_format:Y-m-d'], 'returnDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:departureDate'], 'minimumPax' => ['required', 'integer', 'between:1,10000'], 'maximumPax' => ['nullable', 'integer', 'between:1,10000'], 'status' => ['required', Rule::in(['PLANNED', 'OPEN', 'FULL', 'CANCELLED', 'COMPLETED'])], 'instructions' => ['nullable', 'string', 'max:4000']])->validate();
        abort_unless(DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $v['packageId'])->where('active', true)->exists(), 422, 'Choose an active package in this company.');
        if (! empty($v['departureId'])) {
            abort_unless(DB::table('TravelDeparture')->where('accountBookId', $actor->companyId)->where('id', $v['departureId'])->exists(), 404);
        }
        if (isset($v['maximumPax']) && $v['maximumPax'] < $v['minimumPax']) {
            throw ValidationException::withMessages(['maximumPax' => 'Maximum passenger count cannot be lower than minimum.']);
        }

        return $v;
    }

    private function validatePassenger(AssistantActor $actor, array $a): array
    {
        $booking = $this->booking($actor, $a, false);
        abort_unless($booking && $booking->status === 'CONFIRMED', 422, 'Passenger records require a confirmed booking.');
        $v = validator($a, ['bookingId' => ['nullable', 'uuid'], 'bookingReference' => ['nullable', 'string', 'max:80'], 'passengerId' => ['nullable', 'uuid'], 'fullName' => ['required', 'string', 'min:2', 'max:160'], 'category' => ['required', Rule::in(['ADULT', 'CHILD', 'INFANT'])], 'gender' => ['nullable', 'string', 'max:20'], 'dateOfBirth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'nationality' => ['nullable', 'size:2'], 'visaStatus' => ['required', Rule::in(['NOT_REQUIRED', 'PENDING_DOCS', 'SUBMITTED', 'APPROVED', 'REJECTED'])], 'passportChecked' => ['required', 'boolean'], 'visaDocsChecked' => ['required', 'boolean'], 'ticketChecked' => ['required', 'boolean'], 'roomId' => ['nullable', 'uuid'], 'notes' => ['nullable', 'string', 'max:2000']])->validate();
        $v['bookingId'] = $booking->id;
        $old = ! empty($v['passengerId']) ? DB::table('TravelPassenger')->where('bookingId', $booking->id)->where('id', $v['passengerId'])->first() : null;
        abort_if(! empty($v['passengerId']) && ! $old, 404);
        if (! $old && DB::table('TravelPassenger')->where('bookingId', $booking->id)->count() >= $booking->travelers) {
            throw ValidationException::withMessages(['bookingId' => 'All booked seats already have passenger records.']);
        }
        if (! empty($v['roomId'])) {
            $room = DB::table('TravelRoom')->where('departureId', $booking->departureId)->where('id', $v['roomId'])->first();
            abort_unless($room, 422, 'Choose a room on this booking departure.');
            $occupied = DB::table('TravelPassenger')->where('roomId', $room->id)->when($old, fn ($q) => $q->where('id', '!=', $old->id))->count();
            if ($occupied >= $room->capacity) {
                throw ValidationException::withMessages(['roomId' => 'The selected room is full.']);
            }
        }

        return $v;
    }

    private function validateRoom(AssistantActor $actor, array $a): array
    {
        abort_unless(DB::table('TravelDeparture')->where('accountBookId', $actor->companyId)->where('id', $a['departureId'] ?? '')->exists(), 404);
        $v = validator($a, ['departureId' => ['required', 'uuid'], 'roomId' => ['nullable', 'uuid'], 'label' => ['required', 'string', 'min:1', 'max:80'], 'capacity' => ['required', 'integer', 'between:1,8'], 'type' => ['required', Rule::in(['SINGLE', 'TWIN', 'TRIPLE', 'QUAD', 'OTHER'])], 'notes' => ['nullable', 'string', 'max:1000']])->validate();
        if (! empty($v['roomId'])) {
            abort_unless(DB::table('TravelRoom')->where('departureId', $v['departureId'])->where('id', $v['roomId'])->exists(), 404);
        }

        return $v;
    }

    private function validateCost(AssistantActor $actor, array $a): array
    {
        abort_unless(DB::table('TravelDeparture')->where('accountBookId', $actor->companyId)->where('id', $a['departureId'] ?? '')->exists(), 404);
        $v = validator($a, ['departureId' => ['required', 'uuid'], 'componentId' => ['nullable', 'uuid'], 'type' => ['required', Rule::in(['AIR', 'LAND', 'HOTEL', 'TRANSPORT', 'TIPPING', 'VISA', 'INSURANCE', 'MEALS', 'ACTIVITIES', 'OTHER'])], 'name' => ['required', 'string', 'max:160'], 'supplierName' => ['nullable', 'string', 'max:160'], 'costBasis' => ['required', Rule::in(['FIXED', 'PER_PAX'])], 'quantity' => ['required', 'numeric', 'gt:0'], 'originalCurrency' => ['required', 'alpha', 'size:3'], 'unitCostOriginal' => ['required', 'numeric', 'min:0'], 'lockedFxRate' => ['required', 'numeric', 'gt:0'], 'currentFxRate' => ['nullable', 'numeric', 'gt:0'], 'notes' => ['nullable', 'string', 'max:5000']])->validate();
        if (! empty($v['componentId'])) {
            $component = DB::table('TourCostComponent as c')->join('TourCostSheet as s', 's.id', '=', 'c.costSheetId')
                ->where('s.accountBookId', $actor->companyId)->where('s.departureId', $v['departureId'])->where('c.id', $v['componentId'])->exists();
            abort_unless($component, 404);
        }

        return $v;
    }

    private function validateAllotment(AssistantActor $actor, array $a): array
    {
        $departure = DB::table('TravelDeparture')->where('accountBookId', $actor->companyId)->where('id', $a['departureId'] ?? '')->first();
        abort_unless($departure, 404);
        $v = validator($a, ['departureId' => ['required', 'uuid'], 'allotmentId' => ['nullable', 'uuid'], 'type' => ['required', Rule::in(['AIR', 'HOTEL'])], 'supplierName' => ['required', 'string', 'max:160'], 'reference' => ['nullable', 'string', 'max:160'], 'blockedQuantity' => ['required', 'integer', 'min:1'], 'releasedQuantity' => ['required', 'integer', 'min:0', 'lte:blockedQuantity'], 'depositCurrency' => ['required', 'alpha', 'size:3'], 'depositAmount' => ['required', 'numeric', 'min:0'], 'materializationDate' => ['nullable', 'date_format:Y-m-d'], 'releaseDeadlineDate' => ['required', 'date_format:Y-m-d'], 'status' => ['required', Rule::in(['ACTIVE', 'RELEASED', 'FINALIZED', 'CANCELLED'])], 'notes' => ['nullable', 'string', 'max:5000']])->validate();
        if (! empty($v['allotmentId'])) {
            abort_unless(DB::table('TourAllotment')->where('accountBookId', $actor->companyId)->where('departureId', $v['departureId'])->where('id', $v['allotmentId'])->exists(), 404);
        }
        if ($v['releaseDeadlineDate'] > substr($departure->departureDate, 0, 10)) {
            throw ValidationException::withMessages(['releaseDeadlineDate' => 'The release deadline must be on or before departure.']);
        }

        return $v;
    }

    private function validateCommission(AssistantActor $actor, array $a): array
    {
        $booking = $this->booking($actor, $a, false);
        abort_unless($booking && $booking->commissionStatus === 'PENDING', 422, 'Only pending commissions can be edited.');
        $v = validator($a, ['bookingId' => ['nullable', 'uuid'], 'bookingReference' => ['nullable', 'string', 'max:80'], 'commissionType' => ['required', Rule::in(['PERCENT', 'FIXED'])], 'commissionUnit' => ['required', Rule::in(['PER_TRAVELER', 'PER_BOOKING'])], 'commissionValue' => ['required', 'numeric', 'min:0', 'max:999999', 'decimal:0,4']])->validate();
        if ($v['commissionType'] === 'PERCENT' && $v['commissionValue'] > 100) {
            throw ValidationException::withMessages(['commissionValue' => 'Percentage commission cannot exceed 100%.']);
        }
        $v['bookingId'] = $booking->id;

        return $v;
    }

    private function validateCommissionDecision(AssistantActor $actor, array $a): array
    {
        $booking = $this->booking($actor, $a, false);
        abort_unless($booking, 404);
        $v = validator($a, ['bookingId' => ['nullable', 'uuid'], 'bookingReference' => ['nullable', 'string', 'max:80'], 'status' => ['required', Rule::in(['APPROVED', 'PAID', 'VOID'])]])->validate();
        $allowed = match ($v['status']) {
            'APPROVED', 'VOID' => $booking->commissionStatus === 'PENDING', 'PAID' => $booking->commissionStatus === 'APPROVED'
        };
        if (! $allowed) {
            throw ValidationException::withMessages(['status' => 'This commission state transition is not allowed.']);
        }
        $v['bookingId'] = $booking->id;

        return $v;
    }

    private function validateReminder(AssistantActor $actor, array $a): array
    {
        $r = DB::table('TravelReminder')->where('accountBookId', $actor->companyId)->where('id', $a['reminderId'] ?? '')
            ->where('status', 'OPEN')->when($actor->role === 'CLERK', fn ($q) => $q->where('assigneeId', $actor->user->id))->first();
        abort_unless($r, 404);

        return ['reminderId' => $r->id, 'title' => $r->title];
    }

    private function executeDeparture(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($actor, $a): array {
            $q = DB::table('TravelDeparture')->where('accountBookId', $actor->companyId);
            $row = ! empty($a['departureId']) ? $q->where('id', $a['departureId'])->lockForUpdate()->first() : null;
            abort_if(! empty($a['departureId']) && ! $row, 404);
            $confirmed = $row ? (int) DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('departureId', $row->id)->where('status', 'CONFIRMED')->sum('travelers') : 0;
            if ($a['status'] === 'CANCELLED' && $confirmed > 0) {
                throw ValidationException::withMessages(['status' => 'A departure with confirmed bookings cannot be cancelled here. Review affected bookings first.']);
            }
            if ($a['maximumPax'] !== null && $confirmed > $a['maximumPax']) {
                throw ValidationException::withMessages(['maximumPax' => 'Maximum seats cannot be below confirmed passengers.']);
            }
            $values = array_diff_key($a, ['operation' => true, 'departureId' => true]);
            $now = now();
            if ($row) {
                DB::table('TravelDeparture')->where('id', $row->id)->update([...$values, 'updatedAt' => $now]);
            } else {
                $id = (string) Str::uuid();
                DB::table('TravelDeparture')->insert(['id' => $id, 'accountBookId' => $actor->companyId, ...$values, 'created_by_id' => $actor->user->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now]);
            }

            return ['status' => 'SUCCEEDED', 'message' => 'Departure saved.', 'departureId' => $row->id ?? $id];
        }, 3);
    }

    private function executePassenger(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($actor, $a): array {
            $booking = $this->booking($actor, $a, true);
            $passengerId = $a['passengerId'] ?? null;
            $existing = $passengerId ? DB::table('TravelPassenger')->where('bookingId', $booking->id)->where('id', $passengerId)->lockForUpdate()->first() : null;
            abort_if($passengerId && ! $existing, 404);
            if (! $existing && DB::table('TravelPassenger')->where('bookingId', $booking->id)->count() >= $booking->travelers) {
                throw ValidationException::withMessages(['bookingId' => 'All booked seats already have passenger records.']);
            }
            if (! empty($a['roomId'])) {
                $room = DB::table('TravelRoom')->where('departureId', $booking->departureId)->where('id', $a['roomId'])->lockForUpdate()->first();
                abort_unless($room, 404);
                $occupied = DB::table('TravelPassenger')->where('roomId', $room->id)->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->count();
                if ($occupied >= $room->capacity) {
                    throw ValidationException::withMessages(['roomId' => 'The selected room is full.']);
                }
            }
            $values = array_intersect_key($a, array_flip(['fullName', 'category', 'gender', 'dateOfBirth', 'nationality', 'visaStatus', 'passportChecked', 'visaDocsChecked', 'ticketChecked', 'roomId', 'notes']));
            $values['fullName'] = trim($values['fullName']);
            $values['nationality'] = strtoupper($values['nationality'] ?? '') ?: null;
            $values['updatedAt'] = now();
            if ($passengerId) {
                DB::table('TravelPassenger')->where('bookingId', $booking->id)->where('id', $passengerId)->update($values);
            } else {
                $passengerId = (string) Str::uuid();
                DB::table('TravelPassenger')->insert(['id' => $passengerId, 'bookingId' => $booking->id, ...$values, 'createdAt' => now()]);
            }

            return ['status' => 'SUCCEEDED', 'message' => 'Passenger record saved. Passport and visa verification remain a staff responsibility.', 'passengerId' => $passengerId, 'bookingReference' => $booking->reference];
        }, 3);
    }

    private function executeRoom(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($a): array {
            $room = ! empty($a['roomId']) ? DB::table('TravelRoom')->where('departureId', $a['departureId'])->where('id', $a['roomId'])->lockForUpdate()->first() : null;
            abort_if(! empty($a['roomId']) && ! $room, 404);
            $duplicate = DB::table('TravelRoom')->where('departureId', $a['departureId'])->where('label', $a['label'])->when($room, fn ($q) => $q->where('id', '!=', $room->id))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['label' => 'A room with this label already exists on this departure.']);
            }
            if ($room && $a['capacity'] < DB::table('TravelPassenger')->where('roomId', $room->id)->count()) {
                throw ValidationException::withMessages(['capacity' => 'Capacity cannot be lower than current occupancy.']);
            }
            $values = ['label' => trim($a['label']), 'capacity' => $a['capacity'], 'type' => $a['type'], 'notes' => $a['notes'] ?? null, 'updatedAt' => now()];
            if ($room) {
                DB::table('TravelRoom')->where('id', $room->id)->update($values);
            } else {
                $id = (string) Str::uuid();
                DB::table('TravelRoom')->insert(['id' => $id, 'departureId' => $a['departureId'], ...$values, 'createdAt' => now()]);
            }

            return ['status' => 'SUCCEEDED', 'message' => 'Room saved.', 'roomId' => $room->id ?? $id];
        }, 3);
    }

    private function executeCost(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($actor, $a): array {
            $sheet = DB::table('TourCostSheet')->where('accountBookId', $actor->companyId)->where('departureId', $a['departureId'])->lockForUpdate()->first();
            if (! $sheet) {
                $sheetId = (string) Str::uuid();
                DB::table('TourCostSheet')->insert(['id' => $sheetId, 'accountBookId' => $actor->companyId, 'departureId' => $a['departureId'], 'sellingCurrency' => 'MYR', 'createdAt' => now(), 'updatedAt' => now()]);
            } else {
                $sheetId = $sheet->id;
            }
            $id = $a['componentId'] ?? (string) Str::uuid();
            $values = array_intersect_key($a, array_flip(['type', 'name', 'supplierName', 'costBasis', 'quantity', 'originalCurrency', 'unitCostOriginal', 'lockedFxRate', 'currentFxRate', 'notes']));
            $values = [...$values, 'name' => trim($values['name']), 'supplierName' => trim($values['supplierName'] ?? '') ?: null, 'originalCurrency' => strtoupper($values['originalCurrency']), 'fxCheckedAt' => isset($values['currentFxRate']) ? now() : null, 'updatedAt' => now()];
            if (! empty($a['componentId'])) {
                $count = DB::table('TourCostComponent')->where('costSheetId', $sheetId)->where('id', $id)->update($values);
                abort_unless($count, 404);
            } else {
                DB::table('TourCostComponent')->insert(['id' => $id, 'costSheetId' => $sheetId, ...$values, 'createdAt' => now()]);
            }

            return ['status' => 'SUCCEEDED', 'message' => 'Tour cost component saved.', 'componentId' => $id, 'departureId' => $a['departureId']];
        }, 3);
    }

    private function executeAllotment(AssistantActor $actor, array $a): array
    {
        $id = $a['allotmentId'] ?? (string) Str::uuid();
        $values = array_intersect_key($a, array_flip(['type', 'supplierName', 'reference', 'blockedQuantity', 'releasedQuantity', 'depositCurrency', 'depositAmount', 'materializationDate', 'releaseDeadlineDate', 'status', 'notes']));
        $values = [...$values, 'supplierName' => trim($values['supplierName']), 'reference' => trim($values['reference'] ?? '') ?: null, 'depositCurrency' => strtoupper($values['depositCurrency']), 'updatedAt' => now()];
        if (! empty($a['allotmentId'])) {
            $count = DB::table('TourAllotment')->where('accountBookId', $actor->companyId)->where('departureId', $a['departureId'])->where('id', $id)->update($values);
            abort_unless($count, 404);
        } else {
            DB::table('TourAllotment')->insert(['id' => $id, 'accountBookId' => $actor->companyId, 'departureId' => $a['departureId'], ...$values, 'createdAt' => now()]);
        }

        return ['status' => 'SUCCEEDED', 'message' => 'Supplier allotment saved.', 'allotmentId' => $id, 'departureId' => $a['departureId']];
    }

    private function executeCommission(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($actor, $a): array {
            $booking = $this->booking($actor, $a, true);
            if ($booking->commissionStatus !== 'PENDING') {
                throw ValidationException::withMessages(['commission' => 'Only pending commissions can be edited.']);
            }
            $list = (float) $booking->listUnitPrice * $booking->travelers;
            $legacyPrice = (float) $booking->listUnitPrice - (float) $booking->discountPerTraveler;
            $categories = [
                [(int) ($booking->adults ?? $booking->travelers), $booking->adultUnitPrice ?? null],
                [(int) ($booking->childrenWithBed ?? $booking->children ?? 0), $booking->childWithBedUnitPrice ?? null],
                [(int) ($booking->childrenWithoutBed ?? 0), $booking->childWithoutBedUnitPrice ?? null],
                [(int) ($booking->infants ?? 0), $booking->infantUnitPrice ?? null],
                [(int) ($booking->single ?? 0), $booking->singleUnitPrice ?? null],
            ];
            $sale = array_sum(array_map(fn (array $category): float => $category[0] * (float) ($category[1] ?? $legacyPrice), $categories));
            $factor = $list > 0 ? $sale / $list : 0;
            $base = $a['commissionUnit'] === 'PER_TRAVELER' ? $a['commissionValue'] * $booking->travelers : $a['commissionValue'];
            $amount = $a['commissionType'] === 'PERCENT' ? $sale * $a['commissionValue'] / 100 : $base * $factor;
            DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $booking->id)->update(['commissionType' => $a['commissionType'], 'commissionUnit' => $a['commissionUnit'], 'commissionValue' => $a['commissionValue'], 'commissionAmount' => round($amount, 2), 'updatedAt' => now()]);

            return ['status' => 'SUCCEEDED', 'message' => 'Pending commission updated.', 'bookingReference' => $booking->reference, 'commissionAmount' => round($amount, 2)];
        }, 3);
    }

    private function executeCommissionDecision(AssistantActor $actor, array $a): array
    {
        return DB::transaction(function () use ($actor, $a): array {
            $booking = $this->booking($actor, $a, true);
            $allowed = match ($a['status']) {
                'APPROVED', 'VOID' => $booking->commissionStatus === 'PENDING', 'PAID' => $booking->commissionStatus === 'APPROVED'
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['status' => 'Commission status changed; prepare a fresh proposal.']);
            }
            DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $booking->id)->update(['commissionStatus' => $a['status'], 'updatedAt' => now()]);

            return ['status' => 'SUCCEEDED', 'message' => 'Commission status updated.', 'bookingReference' => $booking->reference, 'commissionStatus' => $a['status']];
        }, 3);
    }

    private function executeReminder(AssistantActor $actor, array $a): array
    {
        $query = DB::table('TravelReminder')->where('accountBookId', $actor->companyId)->where('id', $a['reminderId'])->where('status', 'OPEN');
        if ($actor->role === 'CLERK') {
            $query->where('assigneeId', $actor->user->id);
        }
        $count = $query->update(['status' => 'DONE', 'closedAt' => now(), 'updatedAt' => now()]);
        abort_unless($count, 409, 'Reminder is no longer open or assigned to you.');

        return ['status' => 'SUCCEEDED', 'message' => 'Travel reminder closed.', 'reminderId' => $a['reminderId']];
    }

    private function summary(string $op, array $a): string
    {
        return match ($op) {
            'save_departure' => ($a['departureId'] ?? null ? 'Update' : 'Create').' '.$a['departureDate'].' departure; status '.$a['status'].'.',
            'save_passenger' => ($a['passengerId'] ?? null ? 'Update' : 'Add').' '.$a['fullName'].' on booking '.($a['bookingReference'] ?? '').'.',
            'save_room' => ($a['roomId'] ?? null ? 'Update' : 'Add').' room '.$a['label'].' for departure '.$a['departureId'].'.',
            'save_cost_component' => ($a['componentId'] ?? null ? 'Update' : 'Add').' cost component '.$a['name'].' for departure '.$a['departureId'].'.',
            'save_allotment' => ($a['allotmentId'] ?? null ? 'Update' : 'Add').' '.$a['type'].' allotment from '.$a['supplierName'].'.',
            'update_commission' => 'Update commission for booking '.($a['bookingReference'] ?? '').'.',
            'decide_commission' => 'Set commission for booking '.($a['bookingReference'] ?? '').' to '.$a['status'].'.',
            'close_reminder' => 'Close reminder: '.$a['title'].'.',
            default => 'Review the requested Travel change.',
        };
    }
}
