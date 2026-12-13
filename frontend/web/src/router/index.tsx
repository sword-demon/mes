import { lazy, Suspense } from 'react';
import type { ComponentType, ReactNode } from 'react';
import { Spin } from 'antd';
import { createBrowserRouter, Navigate, useLocation } from 'react-router';
import Forbidden from '@/pages/forbidden';
import AdminLayout from '@/layouts/admin-layout';
import Login from '@/pages/login';
import Placeholder from '@/pages/placeholder';
import { useAuthStore } from '@/stores/auth';
import { findMenu, firstMenuPath } from '@/utils/permission';

const Dashboard = lazy(() => import('@/pages/dashboard'));
const Employees = lazy(() => import('@/pages/basic-data/employees'));
const Factories = lazy(() => import('@/pages/basic-data/factories'));
const Materials = lazy(() => import('@/pages/basic-data/materials'));
const MaterialInbound = lazy(() => import('@/pages/material/inbound'));
const MaterialInventory = lazy(() => import('@/pages/material/inventory'));
const MaterialInventoryAlerts = lazy(() => import('@/pages/material/inventory-alerts'));
const MaterialOutbound = lazy(() => import('@/pages/material/outbound'));
const MaterialRequisitions = lazy(() => import('@/pages/material/requisitions'));
const MaterialReturns = lazy(() => import('@/pages/material/returns'));
const EquipmentLedger = lazy(() => import('@/pages/equipment/ledger'));
const EquipmentMonitor = lazy(() => import('@/pages/equipment/monitor'));
const EquipmentHistory = lazy(() => import('@/pages/equipment/history'));
const EquipmentAlarms = lazy(() => import('@/pages/equipment/alarms'));
const ProductionLines = lazy(() => import('@/pages/basic-data/production-lines'));
const Products = lazy(() => import('@/pages/basic-data/products'));
const Teams = lazy(() => import('@/pages/basic-data/teams'));
const Workshops = lazy(() => import('@/pages/basic-data/workshops'));
const ProductionExceptions = lazy(() => import('@/pages/execution/exceptions'));
const ProcessFlows = lazy(() => import('@/pages/execution/flows'));
const ProductSns = lazy(() => import('@/pages/execution/sn'));
const ProcessRoutes = lazy(() => import('@/pages/process/routes'));
const Boms = lazy(() => import('@/pages/basic-data/boms'));
const Processes = lazy(() => import('@/pages/basic-data/processes'));
const ProductionOrders = lazy(() => import('@/pages/production/orders'));
const ProductionDispatches = lazy(() => import('@/pages/production/dispatch'));
const ProductionReports = lazy(() => import('@/pages/production/reports'));
const ProductionTasks = lazy(() => import('@/pages/production/tasks'));
const Users = lazy(() => import('@/pages/system/users'));
const OperationLogs = lazy(() => import('@/pages/system/logs'));
const Roles = lazy(() => import('@/pages/system/roles'));
const Menus = lazy(() => import('@/pages/system/menus'));
const Departments = lazy(() => import('@/pages/system/departments'));
const QualityStandards = lazy(() => import('@/pages/quality/standards'));
const QualityRecords = lazy(() => import('@/pages/quality/records'));
const QualityTasks = lazy(() => import('@/pages/quality/tasks'));
const QualityDefects = lazy(() => import('@/pages/quality/defects'));
const BackwardTrace = lazy(() => import('@/pages/traceability/backward'));
const ForwardTrace = lazy(() => import('@/pages/traceability/forward'));

function RequireAuth({ children }: { children: ReactNode }) {
    const token = useAuthStore((state) => state.token);

    return token ? children : <Navigate to="/login" replace />;
}

/**
 * Pages already implemented; every other menu path renders a placeholder.
 */
const pages: Record<string, ComponentType> = {
    '/dashboard/overview': () => <Dashboard />,
    '/dashboard/trend': () => <Dashboard view="trend" />,
    '/dashboard/quality': () => <Dashboard view="quality" />,
    '/dashboard/equipment': () => <Dashboard view="equipment" />,
    '/basic-data/factories': Factories,
    '/basic-data/workshops': Workshops,
    '/basic-data/lines': ProductionLines,
    '/basic-data/teams': Teams,
    '/basic-data/employees': Employees,
    '/basic-data/materials': Materials,
    '/basic-data/boms': Boms,
    '/basic-data/processes': Processes,
    '/material/inventory': MaterialInventory,
    '/material/inventory/alerts': MaterialInventoryAlerts,
    '/material/inbound': MaterialInbound,
    '/material/outbound': MaterialOutbound,
    '/material/requisitions': MaterialRequisitions,
    '/material/returns': MaterialReturns,
    '/equipment/ledger': EquipmentLedger,
    '/equipment/monitor': EquipmentMonitor,
    '/equipment/history': EquipmentHistory,
    '/equipment/alarms': EquipmentAlarms,
    '/basic-data/products': Products,
    '/production/orders': ProductionOrders,
    '/production/tasks': ProductionTasks,
    '/production/dispatch': ProductionDispatches,
    '/production/reports': ProductionReports,
    '/process/routes': ProcessRoutes,
    '/execution/exceptions': ProductionExceptions,
    '/execution/flows': ProcessFlows,
    '/execution/sn': ProductSns,
    '/system/users': Users,
    '/system/logs': OperationLogs,
    '/system/roles': Roles,
    '/system/menus': Menus,
    '/system/departments': Departments,
    '/quality/standards': QualityStandards,
    '/quality/tasks': QualityTasks,
    '/quality/records': QualityRecords,
    '/quality/defects': QualityDefects,
    '/traceability/backward': BackwardTrace,
    '/traceability/forward': ForwardTrace,
};

/**
 * The permission guard: a path is reachable only when `/me` returned a menu
 * node for it, which the backend only includes for granted permissions.
 * Anything else redirects to `/403` so the URL matches what is on screen.
 */
function MenuPage() {
    const { pathname } = useLocation();
    const user = useAuthStore((state) => state.user);

    // The layout already renders a spinner until `/me` lands.
    if (!user) {
        return null;
    }

    const menu = findMenu(user.menus, pathname);

    if (!menu) {
        return <Navigate to="/403" replace />;
    }

    const Page = pages[pathname];

    return (
        <Suspense key={pathname} fallback={<Spin className="mt-24 block" aria-label="页面加载中" />}>
            {Page ? <Page /> : <Placeholder title={menu.name} />}
        </Suspense>
    );
}

function HomeRedirect() {
    const user = useAuthStore((state) => state.user);

    if (!user) {
        return null;
    }

    const home = firstMenuPath(user.menus);

    return home ? <Navigate to={home} replace /> : <Navigate to="/403" replace />;
}

export const router = createBrowserRouter([
    { path: '/login', element: <Login /> },
    {
        path: '/',
        element: (
            <RequireAuth>
                <AdminLayout />
            </RequireAuth>
        ),
        children: [
            { index: true, element: <HomeRedirect /> },
            { path: '403', element: <Forbidden /> },
            { path: '*', element: <MenuPage /> },
        ],
    },
]);
