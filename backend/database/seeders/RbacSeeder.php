<?php

namespace Database\Seeders;

use App\Models\ApplicationModule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class RbacSeeder extends Seeder
{
    public function run(): void
    {
        $modules = [
            'dashboard' => 'Dashboard',
            'pos' => 'Point of Sale',
            'catalog' => 'Catalog',
            'inventory' => 'Inventory',
            'purchasing' => 'Purchasing',
            'customers' => 'Customers',
            'sales' => 'Sales',
            'delivery' => 'Delivery',
            'accounting' => 'Accounting',
            'hr' => 'Human Resources',
            'commerce' => 'E-commerce',
            'integrations' => 'Integrations',
            'administration' => 'Administration',
        ];

        foreach ($modules as $key => $name) {
            ApplicationModule::updateOrCreate(['key' => $key], ['name' => $name]);
        }

        $actions = [
            ['view', 'View'],
            ['create', 'Create'],
            ['update', 'Update'],
            ['delete', 'Delete'],
            ['approve', 'Approve'],
            ['export', 'Export'],
        ];

        $resources = [
            'dashboard' => ['overview'],
            'pos' => ['checkout', 'cashier-shifts', 'cash-movements'],
            'catalog' => ['products', 'categories', 'brands', 'variants', 'tax-rates', 'price-lists'],
            'inventory' => ['stock', 'movements', 'batches', 'reservations', 'stock-counts', 'transfers'],
            'purchasing' => ['suppliers', 'requisitions', 'purchase-orders', 'receipts'],
            'customers' => ['customers', 'addresses', 'groups', 'loyalty'],
            'sales' => ['sales', 'quotes', 'preorders', 'returns', 'refunds', 'invoices'],
            'delivery' => ['shipments', 'riders', 'zones', 'methods', 'proofs'],
            'accounting' => ['expenses', 'bank-accounts', 'cash-accounts', 'ledger', 'reports'],
            'hr' => ['employees', 'departments', 'attendance', 'shifts', 'leave', 'payroll'],
            'commerce' => ['carts', 'promotions', 'coupons', 'wishlist', 'reviews'],
            'integrations' => ['api-clients', 'webhooks', 'payment-providers', 'tax-providers', 'notifications', 'providers', 'imports', 'exports'],
            'administration' => ['users', 'roles', 'permissions', 'modules', 'settings', 'locations', 'audit-logs'],
        ];

        foreach ($resources as $moduleKey => $moduleResources) {
            $module = ApplicationModule::where('key', $moduleKey)->firstOrFail();
            foreach ($moduleResources as $resource) {
                foreach ($actions as [$action, $actionName]) {
                    $slug = "{$moduleKey}.{$resource}.{$action}";
                    Permission::updateOrCreate(
                        ['slug' => $slug],
                        [
                            'module_id' => $module->id,
                            'name' => "{$actionName} {$resource}",
                            'action' => $action,
                            'resource' => $resource,
                        ],
                    );
                }
            }
        }

        $roleDefinitions = [
            'admin' => 'Full system administrator',
            'manager' => 'Store manager',
            'cashier' => 'Point-of-sale cashier',
            'rider' => 'Delivery rider',
            'accountant' => 'Accounting and financial reporting',
            'inventory-manager' => 'Inventory and purchasing',
            'customer-service' => 'Customer and order support',
        ];

        foreach ($roleDefinitions as $slug => $description) {
            Role::updateOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace('-', ' ', $slug)), 'description' => $description, 'is_system' => true],
            );
        }

        $admin = Role::where('slug', 'admin')->firstOrFail();
        $admin->permissions()->syncWithoutDetaching(Permission::pluck('id'));

        $manager = Role::where('slug', 'manager')->firstOrFail();
        $manager->permissions()->syncWithoutDetaching(
            Permission::where('slug', 'like', 'dashboard.%')
                ->orWhere('slug', 'like', 'pos.%')
                ->orWhere('slug', 'like', 'catalog.%')
                ->orWhere('slug', 'like', 'inventory.%')
                ->orWhere('slug', 'like', 'purchasing.%')
                ->orWhere('slug', 'like', 'customers.%')
                ->orWhere('slug', 'like', 'sales.%')
                ->orWhere('slug', 'like', 'delivery.%')
                ->orWhere('slug', 'like', 'accounting.%')
                ->orWhereIn('slug', [
                    'hr.departments.view',
                    'hr.employees.view',
                    'hr.shifts.view',
                    'hr.shifts.create',
                    'hr.shifts.update',
                    'hr.leave.view',
                    'hr.leave.create',
                    'hr.leave.update',
                    'hr.leave.approve',
                ])
                ->pluck('id'),
        );

        $cashier = Role::where('slug', 'cashier')->firstOrFail();
        $cashier->permissions()->syncWithoutDetaching(
            Permission::whereIn('slug', [
                'dashboard.overview.view',
                'pos.checkout.view',
                'pos.checkout.create',
                'pos.checkout.update',
                'pos.cashier-shifts.view',
                'pos.cashier-shifts.create',
                'pos.cashier-shifts.update',
                'pos.cash-movements.create',
                'catalog.products.view',
                'inventory.stock.view',
                'customers.customers.view',
                'customers.customers.create',
                'customers.customers.update',
                'sales.sales.view',
                'sales.sales.create',
                'sales.sales.update',
                'sales.invoices.view',
                'sales.returns.create',
            ])->pluck('id'),
        );

        $rider = Role::where('slug', 'rider')->firstOrFail();
        $rider->permissions()->syncWithoutDetaching(
            Permission::whereIn('slug', [
                'dashboard.overview.view',
                'delivery.shipments.view',
                'delivery.shipments.update',
                'delivery.proofs.create',
                'delivery.proofs.update',
            ])->pluck('id'),
        );

        $accountant = Role::where('slug', 'accountant')->firstOrFail();
        $accountant->permissions()->syncWithoutDetaching(
            Permission::where('slug', 'like', 'accounting.%')
                ->orWhere('slug', 'like', 'hr.payroll.%')
                ->orWhereIn('slug', [
                    'dashboard.overview.view',
                    'sales.sales.view',
                    'sales.invoices.view',
                ])->pluck('id'),
        );

        $inventoryManager = Role::where('slug', 'inventory-manager')->firstOrFail();
        $inventoryManager->permissions()->syncWithoutDetaching(
            Permission::where('slug', 'like', 'inventory.%')
                ->orWhere('slug', 'like', 'purchasing.%')
                ->orWhereIn('slug', [
                    'dashboard.overview.view',
                    'catalog.products.view',
                    'catalog.products.update',
                    'accounting.reports.view',
                ])->pluck('id'),
        );

        $customerService = Role::where('slug', 'customer-service')->firstOrFail();
        $customerService->permissions()->syncWithoutDetaching(
            Permission::where('slug', 'like', 'customers.%')
                ->orWhereIn('slug', [
                    'dashboard.overview.view',
                    'sales.sales.view',
                    'sales.sales.update',
                    'sales.invoices.view',
                    'sales.returns.view',
                    'sales.returns.create',
                    'delivery.shipments.view',
                ])->pluck('id'),
        );

        $attendancePermissions = Permission::whereIn('slug', [
            'hr.attendance.view',
            'hr.attendance.create',
            'hr.attendance.update',
        ])->pluck('id');
        Role::whereIn('slug', ['cashier', 'rider', 'accountant', 'inventory-manager', 'customer-service'])
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($attendancePermissions));

        $selfServiceWorkforcePermissions = Permission::whereIn('slug', [
            'hr.shifts.view',
            'hr.leave.view',
            'hr.leave.create',
        ])->pluck('id');
        Role::whereIn('slug', ['cashier', 'rider', 'accountant', 'inventory-manager', 'customer-service'])
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($selfServiceWorkforcePermissions));

        foreach (User::where('role', 'admin')->get() as $user) {
            $user->roles()->syncWithoutDetaching([$admin->id]);
        }
        foreach (User::where('role', 'manager')->get() as $user) {
            $user->roles()->syncWithoutDetaching([$manager->id]);
        }
        foreach (User::where('role', 'cashier')->get() as $user) {
            $user->roles()->syncWithoutDetaching([$cashier->id]);
        }
        foreach (User::where('role', 'rider')->get() as $user) {
            $user->roles()->syncWithoutDetaching([$rider->id]);
        }
    }
};
