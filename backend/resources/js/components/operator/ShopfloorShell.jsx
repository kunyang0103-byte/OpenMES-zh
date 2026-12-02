import { usePage } from '@inertiajs/react';
import AppLayout from '../../layouts/AppLayout';
import OperatorLayout from '../../layouts/OperatorLayout';

/** Business staff and shop-floor staff use the same logistics record with their own navigation. */
export default function ShopfloorShell({ children }) {
    const { auth, viewAs } = usePage().props;
    const staff = auth?.user?.roles?.some((role) => role === 'Admin' || role === 'Supervisor');
    return staff && viewAs !== 'operator' ? (
        <AppLayout>{children}</AppLayout>
    ) : (
        <OperatorLayout>{children}</OperatorLayout>
    );
}
