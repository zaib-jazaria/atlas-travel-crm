<?php

namespace App\Http\Controllers;

use App\Support\AtlasResources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class ModuleController extends Controller
{
    private const MODULES = [
        'travel' => [
            'title' => 'Travel',
            'description' => 'Manage enquiries, quotations, bookings, departures and tour operations.',
            'resources' => [
                ['label' => 'Packages', 'table' => 'TravelPackage'],
                ['label' => 'Departures', 'table' => 'TravelDeparture'],
                ['label' => 'Bookings', 'table' => 'TravelBooking'],
                ['label' => 'Enquiries', 'table' => 'TravelEnquiry'],
            ],
        ],
        'finance' => [
            'title' => 'Finance',
            'description' => 'Open invoices, supplier bills, payments and accounting in the Atlas company ledger.',
            'resources' => [
                ['label' => 'Customer invoices', 'table' => 'CustomerInvoice'],
                ['label' => 'Supplier bills', 'table' => 'SupplierInvoice'],
                ['label' => 'Customer payments', 'table' => 'CustomerPayment'],
                ['label' => 'Supplier payments', 'table' => 'SupplierPayment'],
            ],
        ],
        'hr' => [
            'title' => 'HR',
            'description' => 'Manage employees, leave, claims, attendance and payroll records.',
            'resources' => [
                ['label' => 'Employees', 'table' => 'AtlasEmployee'],
                ['label' => 'Leave requests', 'table' => 'AtlasHrLeaveRequest'],
                ['label' => 'Claims', 'table' => 'AtlasHrClaim'],
                ['label' => 'Payroll periods', 'table' => 'AtlasPayrollRun'],
            ],
        ],
        'settings' => [
            'title' => 'Settings',
            'description' => 'Manage company workspace, branches, users, access and integrations.',
            'resources' => [
                ['label' => 'Company profile', 'table' => 'TravelCompanyProfile'],
                ['label' => 'Branches', 'table' => 'AtlasBranch'],
                ['label' => 'Staff accounts', 'table' => 'AtlasCompanyMembership'],
                ['label' => 'WhatsApp number mappings', 'table' => 'WhatsAppNumberMapping'],
            ],
        ],
    ];

    public function __invoke(Request $request, string $module): InertiaResponse
    {
        if ($module === 'marketing') {
            return Inertia::render('Marketing/Index');
        }

        abort_unless(isset(self::MODULES[$module]), 404);

        $company = $request->attributes->get('atlas.company');
        $data = self::MODULES[$module];
        $role = $request->attributes->get('atlas.role');
        $data['resources'] = Cache::remember(
            "atlas:module-counts:{$company->id}:{$request->user()->id}:{$role}:{$module}",
            now()->addSeconds(15),
            function () use ($request, $company, $role, $module): array {
                $resources = [];
                foreach (AtlasResources::MODULES[$module] as $key => $definition) {
                    if (! in_array($role, $definition['roles'], true)) {
                        continue;
                    }

                    $query = DB::table($definition['table'])->where('accountBookId', $company->id);
                    if ($role === 'CLERK' && $key === 'enquiries') {
                        $query->where('assignedToUserId', $request->user()->id);
                    } elseif ($role === 'CLERK' && $key === 'bookings') {
                        $query->where('salesUserId', $request->user()->id);
                    } elseif ($role === 'CLERK' && $key === 'travellers') {
                        $query->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $company->id)->where('salesUserId', $request->user()->id)->select('customerId'));
                    } elseif ($module === 'hr' && in_array($role, ['CLERK', 'VIEWER'], true)) {
                        $query->whereIn('employeeId', DB::table('AtlasEmployee')->where('accountBookId', $company->id)->where('userId', $request->user()->id)->select('id'));
                    }

                    $resources[] = ['key' => $key, 'label' => $definition['label'], 'count' => $query->count()];
                }

                return $resources;
            },
        );
        abort_if($data['resources'] === [], 403);

        return Inertia::render('Modules/Index', [
            'module' => $module,
            'title' => $data['title'],
            'description' => $data['description'],
            'resources' => $data['resources'],
        ]);
    }
}
