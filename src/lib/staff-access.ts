import { isAuthenticatedUser } from '@/lib/retail-api'

export type StaffAccessUser = {
  role: string
  permissions?: string[]
}

const routePermissions: Record<string, string[]> = {
  '/dashboard/orders': ['dashboard.overview.view'],
  '/deliveries': ['delivery.shipments.view'],
  '/pos': ['pos.checkout.view'],
  '/sales': ['sales.sales.view'],
  '/reports': ['accounting.reports.view'],
  '/catalog': ['catalog.products.view'],
  '/inventory': ['inventory.stock.view', 'inventory.movements.view'],
  '/customers': ['customers.customers.view'],
  '/purchasing': ['purchasing.purchase-orders.view', 'purchasing.suppliers.view'],
  '/accounting': ['accounting.ledger.view', 'accounting.reports.view', 'accounting.expenses.view'],
  '/workforce': [
    'hr.employees.view',
    'hr.departments.view',
    'hr.attendance.view',
    'hr.shifts.view',
    'hr.leave.view',
    'hr.payroll.view',
    'hr.attendance.create',
    'hr.attendance.update',
    'hr.shifts.create',
    'hr.leave.create',
  ],
  '/settings': ['administration.settings.view'],
  '/apps/users': ['administration.users.view'],
}

const preferredLanding: Record<string, string[]> = {
  admin: ['/dashboard/orders', '/settings'],
  manager: ['/dashboard/orders', '/sales'],
  cashier: ['/pos', '/dashboard/orders'],
  rider: ['/deliveries'],
  accountant: ['/accounting', '/reports'],
  'inventory-manager': ['/inventory', '/purchasing'],
  'customer-service': ['/sales', '/customers'],
}

const permissionsForPath = (pathname: string) => {
  const matchingRoute = Object.keys(routePermissions)
    .sort((left, right) => right.length - left.length)
    .find(route => pathname === route || pathname.startsWith(`${route}/`))

  return matchingRoute ? routePermissions[matchingRoute] : null
}

export const getStaffUserFromSnapshot = (snapshot: string): StaffAccessUser | null => {
  if (!snapshot) return null

  try {
    const parsed: unknown = JSON.parse(snapshot)

    return isAuthenticatedUser(parsed) ? parsed : null
  } catch {
    return null
  }
}

export const canAccessStaffPath = (pathname: string, user: StaffAccessUser) => {
  if (pathname === '/dashboard/orders' && user.role === 'rider') return false

  const requiredPermissions = permissionsForPath(pathname)

  if (!requiredPermissions) return true

  const grantedPermissions = new Set(user.permissions ?? [])

  return requiredPermissions.some(permission => grantedPermissions.has(permission))
}

export const getStaffLandingPath = (user: StaffAccessUser) => {
  const preferred = preferredLanding[user.role] ?? []
  const available = [...preferred, ...Object.keys(routePermissions)].find(path => canAccessStaffPath(path, user))

  return available ?? '/pages/user-profile'
}
