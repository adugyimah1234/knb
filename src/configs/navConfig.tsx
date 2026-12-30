import type * as Icon from 'lucide-react'

type IconName = keyof typeof Icon

export type MenuLeafSubItem = {
  label: string
  href: string
  activePath?: string
  badge?: string
  badgeClassName?: string
  target?: '_blank' | '_self' | '_parent' | '_top'
}

export type MenuGroupSubItem = {
  label: string
  childItems: MenuLeafSubItem[]
}

export type MenuSubItem = MenuLeafSubItem | MenuGroupSubItem

export type MenuItem = {
  icon: IconName
  label: string
} & (
  | {
      href: string
      badge?: string
      badgeClassName?: string
      childItems?: never
      target?: '_blank' | '_self' | '_parent' | '_top'
    }
  | {
      href?: never
      badge?: string
      badgeClassName?: string
      childItems: MenuSubItem[]
    }
)

export type NavItem = {
  groupLabel?: string
  items: MenuItem[]
}

export const navItems: NavItem[] = [
  {
    groupLabel: 'Store',
    items: [
      { icon: 'LayoutDashboard', label: 'Overview', href: '/dashboard/orders' },
      { icon: 'ShoppingCart', label: 'POS', href: '/pos' },
      { icon: 'PackageCheck', label: 'Deliveries', href: '/deliveries' },
      { icon: 'Truck', label: 'Sales', href: '/sales' },
      { icon: 'ChartNoAxesCombined', label: 'Reports', href: '/reports' },
      { icon: 'Package', label: 'Products', href: '/catalog' },
      { icon: 'Warehouse', label: 'Inventory', href: '/inventory' },
      { icon: 'UsersRound', label: 'Customers & loyalty', href: '/customers' },
      { icon: 'Truck', label: 'Purchasing', href: '/purchasing' }
    ]
  },
  {
    groupLabel: 'Finance',
    items: [
      { icon: 'BookOpenCheck', label: 'Accounting', href: '/accounting' }
    ]
  },
  {
    groupLabel: 'People',
    items: [{ icon: 'UsersRound', label: 'Workforce', href: '/workforce' }]
  },
  {
    groupLabel: 'Administration',
    items: [{ icon: 'Settings2', label: 'Settings', href: '/settings' }]
  }
]
