export interface AtlasUser {
    id: string;
    name: string;
    email: string;
    role: string;
    staffId: string | null;
    photoData: string | null;
}

export interface AtlasCompany {
    id: string;
    name: string;
    code: string;
    baseCurrency: string;
}

export interface SharedPageProps {
    auth: { user: AtlasUser | null };
    atlas: { company: AtlasCompany | null; companies: AtlasCompany[]; role: string | null; roleLabel?: string | null; branding: { logoData: string | null }; permissions?: string[] | null; canManageUsers?: boolean; assistantEnabled: boolean; inactivityTimeoutMinutes?: number };
    attendanceWidget: { employeeName: string | null; clockIn: string | null; canManageEmployees: boolean };
    flash: { success: string | null };
}
