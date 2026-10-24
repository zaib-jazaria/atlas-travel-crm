export interface FormPage {
    title: string;
    returnHref: string;
}

export function formPageFor(component: string, props: Record<string, unknown>, url: string): FormPage | null {
    const action = url.split('?')[0].endsWith('/edit') ? 'Edit' : 'Add';
    const travelResources: Record<string, [string, string]> = {
        'Travel/EnquiryForm': ['enquiry', 'enquiries'],
        'Travel/BookingForm': ['booking', 'bookings'],
        'Travel/PackageForm': ['package', 'packages'],
        'Travel/DepartureForm': ['departure', 'departures'],
        'Travel/TravelerForm': ['traveller', 'travellers'],
    };
    if (travelResources[component]) {
        const [name, resource] = travelResources[component];
        return { title: `${action} ${name}`, returnHref: `/modules/travel/${resource}` };
    }

    switch (component) {
        case 'Settings/AccessForm': {
            const section = String(props.section ?? 'users');
            const name = section === 'permissions' ? 'permission' : section === 'roles' ? 'role' : 'user';
            return { title: `${props.record ? 'Edit' : 'Add'} ${name}`, returnHref: `/users/${section}` };
        }
        case 'Settings/BranchForm':
            return { title: `${action} branch`, returnHref: '/modules/settings/branches' };
        case 'Settings/CompanyProfile':
            return { title: 'Edit company profile', returnHref: '/modules/settings' };
        case 'Travel/WhatsAppLineForm':
            return { title: `${action} WhatsApp sender line`, returnHref: '/modules/settings/whatsapp' };
        case 'Hr/EmployeeForm':
            return { title: `${action} employee`, returnHref: '/modules/hr/employees' };
        case 'Hr/EmployeeImport':
            return { title: 'Import employees', returnHref: '/modules/hr/employees' };
        case 'Hr/PayrollImport':
            return { title: 'Import payroll figures', returnHref: '/hr/payroll' };
        case 'Hr/LeaveForm':
            return { title: props.leave ? 'Edit leave request' : 'Apply for leave', returnHref: '/modules/hr/leave' };
        case 'Hr/ClaimForm':
            return { title: props.claim ? 'Edit claim' : 'Submit a claim', returnHref: '/modules/hr/claims' };
        case 'Finance/PartyForm': {
            const kind = String(props.kind ?? 'customers');
            return { title: `${props.party ? 'Edit' : 'Add'} ${kind === 'suppliers' ? 'supplier' : 'customer'}`, returnHref: `/finance/parties/${kind}` };
        }
        case 'Finance/InvoiceForm': {
            const kind = String(props.kind ?? 'invoices');
            return { title: `${props.invoice ? 'Edit' : 'Add'} ${kind === 'supplier-bills' ? 'supplier bill' : 'customer invoice'}`, returnHref: `/modules/finance/${kind}` };
        }
        case 'Finance/PaymentForm': {
            const supplier = props.kind === 'supplier';
            return { title: supplier ? 'Record supplier payment' : 'Record receipt', returnHref: `/modules/finance/${supplier ? 'supplier-payments' : 'receipts'}` };
        }
        default:
            return null;
    }
}
