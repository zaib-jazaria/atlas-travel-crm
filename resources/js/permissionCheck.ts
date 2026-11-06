import { usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from './types';

export function usePermissionCheck(): (permission: string) => boolean {
    const page = usePage<SharedPageProps>();

    return permission => page.props.atlas.permissions?.includes(permission) ?? true;
}
