'use client'

import { useCallback, useEffect, useMemo, useState, useSyncExternalStore } from 'react'

import { ArrowLeft, ArrowRight, BookOpenCheck, Check, CircleHelp, ListChecks, X } from 'lucide-react'
import { usePathname, useRouter } from 'next/navigation'

import { Button } from '@/components/ui/button'
import {
  getStoredUserSnapshot,
  isAuthenticatedUser,
  subscribeToAuthChanges,
} from '@/lib/retail-api'

type TourStep = {
  title: string
  description: string
  pathname: string
  target: string
  activateTab?: string
}

type PageGuide = {
  label: string
  pathname: string
  summary: string
  steps: TourStep[]
}

type StaffRole = 'admin' | 'manager' | 'cashier' | 'rider'

type TargetRect = {
  top: number
  right: number
  bottom: number
  left: number
  width: number
  height: number
}

const pageGuides: PageGuide[] = [
  {
    label: 'Store overview',
    pathname: '/dashboard/orders',
    summary: 'Read today’s trading snapshot and spot sales, stock, or customer trends that need attention.',
    steps: [
      { title: 'Start with today’s numbers', description: 'The summary cards show sales, transactions, average basket, and customers served. Compare each value with yesterday to spot changes.', pathname: '/dashboard/orders', target: 'overview-metrics' },
      { title: 'Review the sales trend', description: 'This chart compares the current week with the previous one. Use the sales page for individual orders and fulfillment actions.', pathname: '/dashboard/orders', target: 'overview-sales' },
      { title: 'Check stock alerts', description: 'Low-stock and soon-to-expire products appear here so you can plan replenishment before they affect sales.', pathname: '/dashboard/orders', target: 'overview-stock-watch' },
      { title: 'See recent transactions', description: 'Use the latest transactions as a quick activity check, then open Sales for payment, delivery, return, or refund details.', pathname: '/dashboard/orders', target: 'overview-transactions' },
    ],
  },
  {
    label: 'Point of sale',
    pathname: '/pos',
    summary: 'Build a basket, attach a customer when relevant, and record a payment at the register.',
    steps: [
      { title: 'Open the register', description: 'The POS is for recording a sale in person. Confirm the active location before adding items.', pathname: '/pos', target: 'pos-heading' },
      { title: 'Find or scan a product', description: 'Search by product name or SKU, or scan a barcode. Selecting a result adds it to the current sale.', pathname: '/pos', target: 'pos-product-search' },
      { title: 'Add customer details only when useful', description: 'Customer selection is optional. You can find a saved customer or add a walk-in name and phone to this sale only, without creating a website account.', pathname: '/pos', target: 'pos-customer' },
      { title: 'Review before checkout', description: 'Check quantities, discounts, tax, and total in the basket. Checkout records a real payment and sale and updates stock.', pathname: '/pos', target: 'pos-checkout' },
    ],
  },
  {
    label: 'Sales & fulfillment',
    pathname: '/sales',
    summary: 'Track orders from POS and online channels, then manage delivery, returns, and refunds.',
    steps: [
      { title: 'Understand the sales workspace', description: 'This register brings together in-store and online orders so you can follow their payment and delivery progress.', pathname: '/sales', target: 'sales-heading' },
      { title: 'Narrow down the order list', description: 'Search by order or customer and filter by payment status, source, delivery status, or date range.', pathname: '/sales', target: 'sales-filters' },
      { title: 'Open an order to take action', description: 'Order details contain line items and the controls for payment, delivery updates, returns, and refunds.', pathname: '/sales', target: 'sales-order-register' },
    ],
  },
  {
    label: 'Reports',
    pathname: '/reports',
    summary: 'Set a reporting period and use the sales, product, cashier, and inventory summaries to guide decisions.',
    steps: [
      { title: 'Choose the reporting period', description: 'Set the start and end dates, then apply them to refresh the report totals and breakdowns.', pathname: '/reports', target: 'reports-period' },
      { title: 'Read the headline figures', description: 'These cards summarize activity for the selected period. Amounts follow the currency recorded on each sale.', pathname: '/reports', target: 'reports-metrics' },
      { title: 'Compare products and cashiers', description: 'The breakdowns below show which products drive revenue and how sales are distributed across cashiers.', pathname: '/reports', target: 'reports-breakdowns' },
    ],
  },
  {
    label: 'Products',
    pathname: '/catalog',
    summary: 'Maintain product details, pricing, categories, images, tax treatment, and product availability.',
    steps: [
      { title: 'Explore the product catalog', description: 'The catalog is the source of product information used by POS and online sales.', pathname: '/catalog', target: 'catalog-heading' },
      { title: 'Add or import products', description: 'Create a product with its selling price, unit, category, tax, and opening stock, or import a larger catalog. Additional catalog tools are available under More.', pathname: '/catalog', target: 'catalog-actions' },
      { title: 'Maintain the product register', description: 'Search the register to edit products, manage variants, review stock and tax assignments, or change whether an item is active.', pathname: '/catalog', target: 'catalog-register' },
    ],
  },
  {
    label: 'Inventory',
    pathname: '/inventory',
    summary: 'Check stock by location, investigate movements, transfer goods, and perform controlled stock counts.',
    steps: [
      { title: 'Choose an inventory workflow', description: 'Use the tabs to switch between stock on hand, the movement ledger, transfers between locations, stock counts, and offline conflicts.', pathname: '/inventory', target: 'inventory-tabs' },
      { title: 'Review stock on hand', description: 'Start with the selected location’s balances, including reserved quantities and product variants. Use adjustments only to record a documented stock change.', pathname: '/inventory', target: 'inventory-stock', activateTab: 'inventory-stock-tab' },
      { title: 'Move stock between locations', description: 'Create a transfer, have it approved, record dispatch, and then record received quantities at the destination.', pathname: '/inventory', target: 'inventory-transfers', activateTab: 'inventory-transfers-tab' },
      { title: 'Count and reconcile', description: 'Create a count for a location, enter physical quantities, submit differences, and have an authorized second user approve the result.', pathname: '/inventory', target: 'inventory-counts', activateTab: 'inventory-counts-tab' },
    ],
  },
  {
    label: 'Customers & loyalty',
    pathname: '/customers',
    summary: 'Maintain customer contact records and configure transparent points earning and redemption rules.',
    steps: [
      { title: 'Build customer records', description: 'Save a customer’s name and optional contact details so staff can find them at checkout and associate purchases.', pathname: '/customers', target: 'customers-register', activateTab: 'customers-tab' },
      { title: 'Add a customer', description: 'Save a customer’s name and optional contact details. Later, open their profile from the register to review linked sales and loyalty activity.', pathname: '/customers', target: 'customers-add' },
      { title: 'Configure the rewards program', description: 'Set whether points are enabled, how customers earn them, and how many points are needed for redemption. Save changes to apply the rules.', pathname: '/customers', target: 'customers-program', activateTab: 'customers-program-tab' },
    ],
  },
  {
    label: 'Purchasing & suppliers',
    pathname: '/purchasing',
    summary: 'Track supplier orders from draft through receipt, and optionally give suppliers their own portal access.',
    steps: [
      { title: 'Choose orders or suppliers', description: 'Purchase orders track what you are buying; the supplier directory stores supplier details and optional portal access.', pathname: '/purchasing', target: 'purchasing-tabs' },
      { title: 'Create and receive purchase orders', description: 'Choose a supplier and receiving location, add products with quantities and unit costs, then track dispatch and receipt.', pathname: '/purchasing', target: 'purchasing-orders', activateTab: 'purchasing-orders-tab' },
      { title: 'Maintain the supplier directory', description: 'Add supplier contact details and, when useful, invite them to a separate portal to view assigned supply requests and share updates.', pathname: '/purchasing', target: 'purchasing-suppliers', activateTab: 'purchasing-suppliers-tab' },
    ],
  },
  {
    label: 'Accounting',
    pathname: '/accounting',
    summary: 'Review financial statements, manage journals and fiscal periods, and configure accounting workflows.',
    steps: [
      { title: 'Explore the accounting workspace', description: 'The sections separate financial statements, journal entries, accounts and periods, posting rules, tax, payables, and reconciliation.', pathname: '/accounting', target: 'accounting-tabs' },
      { title: 'Review financial statements', description: 'Set the reporting dates and review income, expenses, net income, assets, and the trial balance. These figures reflect posted accounting activity.', pathname: '/accounting', target: 'accounting-statements', activateTab: 'accounting-overview-tab' },
      { title: 'Manage journal entries', description: 'Draft balanced entries, review them, and post only when they are ready. Posted journals cannot be edited.', pathname: '/accounting', target: 'accounting-journals', activateTab: 'accounting-journals-tab' },
      { title: 'Set up accounts and periods', description: 'Configure the chart of accounts and fiscal periods before relying on journals or automated posting rules.', pathname: '/accounting', target: 'accounting-setup', activateTab: 'accounting-setup-tab' },
    ],
  },
  {
    label: 'Workforce',
    pathname: '/workforce',
    summary: 'Coordinate employee records, shift coverage, and time-clock attendance based on staff permissions.',
    steps: [
      { title: 'Choose a people workflow', description: 'Use the available tabs to view employee records, schedules, and attendance. What you can see depends on your staff permissions.', pathname: '/workforce', target: 'workforce-tabs' },
      { title: 'Plan shift coverage', description: 'Review the schedule by week. Managers can create shift templates and assign staff to active shifts.', pathname: '/workforce', target: 'workforce-schedule', activateTab: 'workforce-schedule-tab' },
      { title: 'Record attendance', description: 'Staff can clock in and out here, while authorized managers can review the attendance register.', pathname: '/workforce', target: 'workforce-attendance', activateTab: 'workforce-attendance-tab' },
    ],
  },
  {
    label: 'Settings',
    pathname: '/settings',
    summary: 'Configure your store identity, receipts, locations, taxes, team access, integrations, and website connections.',
    steps: [
      { title: 'Start with store identity', description: 'Set the business details used throughout the app, dashboard, and customer receipts.', pathname: '/settings', target: 'settings-general', activateTab: 'settings-tab-store' },
      { title: 'Upload brand assets', description: 'Add your logo and favicon. The saved assets apply to the dashboard, receipts, and browser tab.', pathname: '/settings', target: 'settings-brand', activateTab: 'settings-tab-brand' },
      { title: 'Set up receipts', description: 'Choose what customer, cashier, tax, and payment details appear on receipts, then review the preview before saving.', pathname: '/settings', target: 'settings-receipt', activateTab: 'settings-tab-receipt' },
      { title: 'Choose a company theme', description: 'Select a restrained shadcn theme. It applies across buttons, links, charts, selected controls, and sidebar accents.', pathname: '/settings', target: 'settings-theme', activateTab: 'settings-tab-theme' },
      { title: 'Add store and warehouse locations', description: 'Maintain active locations and choose the primary location used for stock and purchasing workflows.', pathname: '/settings', target: 'settings-locations', activateTab: 'settings-tab-locations' },
      { title: 'Configure tax and currency', description: 'Review store tax and currency settings before relying on product tax assignments, checkout totals, or reports.', pathname: '/settings', target: 'settings-tax', activateTab: 'settings-tab-tax' },
      { title: 'Configure delivery', description: 'Add a delivery method, address zone, and zone rate so checkout can show available shipping options.', pathname: '/settings', target: 'settings-delivery', activateTab: 'settings-tab-delivery' },
      { title: 'Organize your departments', description: 'Create departments to group employee profiles and keep workforce records organized.', pathname: '/settings', target: 'settings-departments', activateTab: 'settings-tab-departments' },
      { title: 'Manage staff accounts', description: 'Create staff profiles and assign their primary role. Staff must be active before they can sign in.', pathname: '/settings', target: 'settings-staff', activateTab: 'settings-tab-staff' },
      { title: 'Review roles and permissions', description: 'Assign roles and fine-tune permissions to control which pages and actions each staff member can access.', pathname: '/settings', target: 'settings-roles', activateTab: 'settings-tab-roles' },
      { title: 'Configure payment providers', description: 'Set up Paystack, ExpressPay, or Hubtel Checkout. Save credentials, enable the provider, and mark one provider as default.', pathname: '/settings', target: 'settings-payments', activateTab: 'settings-tab-payments' },
      { title: 'Configure email and SMS', description: 'Set up SMTP and Hubtel SMS credentials, enable the channels you use, and test delivery before relying on them.', pathname: '/settings', target: 'settings-messaging', activateTab: 'settings-tab-messaging' },
      { title: 'Set up AI tools', description: 'Configure the AI provider and models used by optional report assistance and product-image tools.', pathname: '/settings', target: 'settings-ai', activateTab: 'settings-tab-ai' },
      { title: 'Review message templates', description: 'Customize the reusable notification content used for customer and operational messages.', pathname: '/settings', target: 'settings-templates', activateTab: 'settings-tab-templates' },
      { title: 'Choose how customers shop online', description: 'Enable or pause RetailPro’s hosted storefront independently of POS and external website API access.', pathname: '/settings', target: 'settings-website', activateTab: 'settings-tab-website' },
      { title: 'Connect an existing website', description: 'Use a channel and a scoped API client for your own site. Keep API secrets on your server, never in public browser code.', pathname: '/settings', target: 'settings-api', activateTab: 'settings-tab-api' },
    ],
  },
]

const rolePageScopes: Record<StaffRole, string[]> = {
  admin: pageGuides.map(guide => guide.pathname),
  manager: pageGuides.map(guide => guide.pathname),
  cashier: ['/dashboard/orders', '/pos', '/sales', '/reports', '/catalog', '/inventory', '/customers', '/workforce'],
  rider: ['/dashboard/orders', '/sales', '/workforce'],
}

const roleGuidance: Record<StaffRole, string> = {
  admin: 'As administrator, you can configure the whole system, manage staff and permissions, review financials, and support every team.',
  manager: 'As manager, you can supervise store operations, staff, stock, sales, reports, and approvals within your assigned permissions.',
  cashier: 'As cashier, focus on accurate checkout, customer details, payments, shifts, and the sales records you are authorized to view.',
  rider: 'As delivery rider, focus on assigned deliveries, delivery status updates, and the sales information required for fulfilment.',
}

const getRole = (role?: string): StaffRole => {
  return role === 'admin' || role === 'manager' || role === 'cashier' || role === 'rider'
    ? role
    : 'cashier'
}

const getPageGuide = (pathname: string, role: StaffRole) =>
  pageGuides.find(guide =>
    rolePageScopes[role].includes(guide.pathname)
    && (pathname === guide.pathname || pathname.startsWith(`${guide.pathname}/`))
  )

const getFullTourSteps = (role: StaffRole) =>
  pageGuides
    .filter(guide => rolePageScopes[role].includes(guide.pathname))
    .flatMap(guide => guide.steps.slice(0, 1))

const RetailTourGuide = () => {
  const pathname = usePathname()
  const router = useRouter()

  const userSnapshot = useSyncExternalStore(
    subscribeToAuthChanges,
    getStoredUserSnapshot,
    () => ''
  )

  const role = useMemo(() => {
    try {
      const value: unknown = JSON.parse(userSnapshot)

      return getRole(isAuthenticatedUser(value) ? value.role : undefined)
    } catch {
      return getRole()
    }
  }, [userSnapshot])

  const currentGuide = getPageGuide(pathname, role)
  const fullTourSteps = useMemo(() => getFullTourSteps(role), [role])

  const [menuOpen, setMenuOpen] = useState(false)
  const [tourActive, setTourActive] = useState(false)
  const [activeSteps, setActiveSteps] = useState<TourStep[]>([])
  const [stepIndex, setStepIndex] = useState(0)
  const [targetRect, setTargetRect] = useState<TargetRect | null>(null)
  const [targetMissing, setTargetMissing] = useState(false)
  const [completed, setCompleted] = useState(false)
  const currentStep = activeSteps[stepIndex]

  const closeTour = useCallback((markComplete = false) => {
    setTourActive(false)
    setActiveSteps([])
    setTargetRect(null)
    setTargetMissing(false)
    if (markComplete) setCompleted(true)
  }, [])

  useEffect(() => {
    if (!tourActive || !currentStep) return

    if (pathname !== currentStep.pathname) {
      router.push(currentStep.pathname)

      return
    }

    if (currentStep.activateTab) {
      const tab = document.querySelector<HTMLElement>(`[data-tour="${currentStep.activateTab}"]`)

      if (tab && tab.getAttribute('aria-selected') !== 'true') tab.click()
    }

    let target: HTMLElement | null = null
    let observer: MutationObserver | undefined
    let frame = 0
    let missingTimer = 0

    const updateRect = () => {
      if (!target) return
      const rect = target.getBoundingClientRect()

      setTargetRect({
        top: rect.top,
        right: rect.right,
        bottom: rect.bottom,
        left: rect.left,
        width: rect.width,
        height: rect.height,
      })
    }

    const locateTarget = () => {
      const candidate = document.querySelector<HTMLElement>(`[data-tour="${currentStep.target}"]`)

      if (!candidate || candidate.getClientRects().length === 0) return false
      target = candidate

      window.clearTimeout(missingTimer)
      setTargetMissing(false)
      target.scrollIntoView({ block: 'center', behavior: 'smooth' })
      frame = window.requestAnimationFrame(updateRect)
      window.addEventListener('resize', updateRect)
      window.addEventListener('scroll', updateRect, true)

      return true
    }

    if (!locateTarget()) {
      missingTimer = window.setTimeout(() => setTargetMissing(true), 1400)
      observer = new MutationObserver(() => {
        if (locateTarget()) observer?.disconnect()
      })
      observer.observe(document.body, {
        attributes: true,
        attributeFilter: ['aria-selected', 'data-state', 'hidden'],
        childList: true,
        subtree: true,
      })
    }

    return () => {
      window.cancelAnimationFrame(frame)
      window.clearTimeout(missingTimer)
      window.removeEventListener('resize', updateRect)
      window.removeEventListener('scroll', updateRect, true)
      observer?.disconnect()
    }
  }, [currentStep, pathname, router, tourActive])

  useEffect(() => {
    if (!tourActive) return

    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') closeTour()
    }

    window.addEventListener('keydown', closeOnEscape)

    return () => window.removeEventListener('keydown', closeOnEscape)
  }, [closeTour, tourActive])

  const startTour = (steps: TourStep[]) => {
    setActiveSteps(steps)
    setStepIndex(0)
    setTargetRect(null)
    setTargetMissing(false)
    setMenuOpen(false)
    setTourActive(true)
  }

  const goToStep = (nextIndex: number) => {
    if (nextIndex < 0) return

    if (nextIndex >= activeSteps.length) {
      closeTour(activeSteps === fullTourSteps)

      return
    }

    setTargetRect(null)
    setTargetMissing(false)
    setStepIndex(nextIndex)
  }

  const spotlight = targetRect && targetRect.width > 0 && targetRect.height > 0
  const viewportWidth = typeof window === 'undefined' ? 1200 : window.innerWidth
  const viewportHeight = typeof window === 'undefined' ? 800 : window.innerHeight
  const tooltipWidth = Math.min(384, viewportWidth - 24)

  const tooltipLeft = spotlight
    ? Math.max(12, Math.min(targetRect.left, viewportWidth - tooltipWidth - 12))
    : Math.max(12, (viewportWidth - tooltipWidth) / 2)

  const tooltipTop = spotlight
    ? targetRect.bottom + 340 < viewportHeight
      ? targetRect.bottom + 12
      : Math.max(12, targetRect.top - 340)
    : Math.max(12, (viewportHeight - 340) / 2)

  const progress = useMemo(
    () => activeSteps.length ? `${((stepIndex + 1) / activeSteps.length) * 100}%` : '0%',
    [activeSteps.length, stepIndex]
  )

  return (
    <>
      {!tourActive && (
        <div className='fixed right-6 bottom-20 z-40'>
          {menuOpen && (
            <section aria-label='Guided help options' className='bg-popover text-popover-foreground mb-3 w-[min(22rem,calc(100vw-2rem))] rounded-2xl border p-4 shadow-2xl'>
              <div className='flex items-start gap-3'>
                <span className='flex size-9 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary'>
                  <BookOpenCheck className='size-5' />
                </span>
                <div>
                  <p className='text-sm font-semibold'>{currentGuide ? `Help for ${currentGuide.label}` : 'Guided help'}</p>
                  <p className='mt-1 text-xs leading-5 text-muted-foreground'>
                    {currentGuide?.summary ?? 'Choose a RetailPro page to see its workflow guide, or take the full product tour.'}
                  </p>
                  <p className='mt-2 rounded-lg bg-muted/60 px-3 py-2 text-xs leading-5 text-muted-foreground'>
                    {roleGuidance[role]}
                  </p>
                </div>
              </div>
              <div className='mt-4 flex flex-col gap-2'>
                {currentGuide && (
                  <Button onClick={() => startTour(currentGuide.steps)}>
                    <CircleHelp data-icon='inline-start' />
                    Guide me through this page
                    <span className='ml-auto text-xs opacity-70'>{currentGuide.steps.length} steps</span>
                  </Button>
                )}
                <Button variant='outline' onClick={() => startTour(fullTourSteps)}>
                  <ListChecks data-icon='inline-start' />
                  {completed ? 'Retake full product tour' : 'Full product tour'}
                  <span className='ml-auto text-xs text-muted-foreground'>{fullTourSteps.length} steps</span>
                </Button>
              </div>
              <p className='mt-3 text-center text-[11px] text-muted-foreground'>Press Esc at any time to close a guide.</p>
            </section>
          )}
          <Button
            className='rounded-full shadow-lg'
            aria-expanded={menuOpen}
            aria-label={menuOpen ? 'Close help and tour menu' : 'Open help and tour menu'}
            onClick={() => setMenuOpen(open => !open)}
          >
            {menuOpen ? <X data-icon='inline-start' /> : <CircleHelp data-icon='inline-start' />}
            {menuOpen ? 'Close' : 'Help & tour'}
          </Button>
        </div>
      )}

      {tourActive && currentStep && (
        <>
          {spotlight ? (
            <>
              <div aria-hidden='true' className='pointer-events-none fixed inset-x-0 top-0 z-[60] bg-black/55' style={{ height: Math.max(0, targetRect.top) }} />
              <div aria-hidden='true' className='pointer-events-none fixed inset-x-0 bottom-0 z-[60] bg-black/55' style={{ top: Math.min(viewportHeight, targetRect.bottom) }} />
              <div aria-hidden='true' className='pointer-events-none fixed left-0 z-[60] bg-black/55' style={{ top: targetRect.top, width: Math.max(0, targetRect.left), height: targetRect.height }} />
              <div aria-hidden='true' className='pointer-events-none fixed right-0 z-[60] bg-black/55' style={{ top: targetRect.top, left: Math.min(viewportWidth, targetRect.right), height: targetRect.height }} />
              <div
                aria-hidden='true'
                className='pointer-events-none fixed z-[61] rounded-lg border-2 border-primary shadow-[0_0_0_4px_color-mix(in_oklab,var(--primary)_25%,transparent)]'
                style={{
                  top: targetRect.top - 4,
                  left: targetRect.left - 4,
                  width: targetRect.width + 8,
                  height: targetRect.height + 8,
                }}
              />
            </>
          ) : (
            <div aria-hidden='true' className='pointer-events-none fixed inset-0 z-[60] bg-black/55' />
          )}
          <section
            role='dialog'
            aria-label='RetailPro guided help'
            aria-live='polite'
            className='bg-popover text-popover-foreground fixed z-[70] flex w-[min(24rem,calc(100vw-1.5rem))] flex-col overflow-y-auto rounded-2xl border shadow-2xl'
            style={{ top: tooltipTop, left: tooltipLeft, width: tooltipWidth, maxHeight: 'calc(100dvh - 24px)' }}
          >
            <div className='px-4 pt-4'>
              <div className='flex items-center justify-between gap-3'>
                <p className='text-xs font-medium uppercase tracking-wide text-muted-foreground'>
                  {currentGuide?.label ?? 'RetailPro'} · Step {stepIndex + 1} of {activeSteps.length}
                </p>
                <Button variant='ghost' size='icon-sm' aria-label='End guided tour' onClick={() => closeTour()}>
                  <X />
                </Button>
              </div>
              <div className='mt-3 h-1 overflow-hidden rounded-full bg-muted'>
                <div className='h-full rounded-full bg-primary transition-[width] duration-300' style={{ width: progress }} />
              </div>
              <h2 className='mt-4 text-base font-semibold'>{currentStep.title}</h2>
              <p className='mt-2 text-sm leading-6 text-muted-foreground'>{currentStep.description}</p>
              {!spotlight && targetMissing && (
                <p className='mt-2 rounded-lg bg-muted/70 p-2.5 text-xs leading-5 text-muted-foreground'>
                  This control is not visible for your current role or view. You can continue the guide.
                </p>
              )}
            </div>
            <div className='mt-4 flex items-center justify-between gap-2 border-t px-3 py-3'>
              <Button variant='ghost' size='sm' onClick={() => closeTour()}>
                End guide
              </Button>
              <div className='flex items-center gap-2'>
                {stepIndex > 0 && (
                  <Button variant='outline' size='sm' onClick={() => goToStep(stepIndex - 1)}>
                    <ArrowLeft data-icon='inline-start' />
                    Back
                  </Button>
                )}
                <Button size='sm' onClick={() => goToStep(stepIndex + 1)}>
                  {stepIndex === activeSteps.length - 1 ? 'Finish' : 'Next'}
                  {stepIndex === activeSteps.length - 1 ? <Check data-icon='inline-end' /> : <ArrowRight data-icon='inline-end' />}
                </Button>
              </div>
            </div>
          </section>
        </>
      )}
    </>
  )
}

export default RetailTourGuide
