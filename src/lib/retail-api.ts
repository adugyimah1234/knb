const apiBaseUrl = (process.env.NEXT_PUBLIC_API_URL ?? 'http://127.0.0.1:8000/api').replace(/\/$/, '')

export type DashboardData = {
  baseCurrency: string
  salesToday: number
  transactionsToday: number
  averageBasket: number
  customersToday: number
  salesChange: number | null
  transactionsChange: number | null
  averageBasketChange: number | null
  customersChange: number | null
  weeklySalesTotal: number
  previousWeekSalesTotal: number
  weeklySalesChange: number | null
  weeklySales: { day: string; total: number }[]
  stockAlerts: {
    id: number
    name: string
    image: { url: string; alt_text: string } | null
    category: string | null
    unit: string
    stock: number
    reorderLevel: number
    expiryDate: string | null
  }[]
  expiringSoon: {
    id: number
    name: string
    image: { url: string; alt_text: string } | null
    category: string | null
    unit: string
    stock: number
    expiryDate: string
    daysUntilExpiry: number
  }[]
  recentSales: {
    id: number
    saleNumber: string
    customer: string
    cashier: string
    paymentMethod: string
    amount: number
    currency: string
    status: string
    createdAt: string
  }[]
  topProducts: {
    id: number
    name: string
    category: string
    image: { url: string; alt_text: string } | null
    quantitySold: number
    revenue: number
  }[]
}

export type SalesReport = {
  from: string
  to: string
  sales_total: number
  tax_total: number
  transactions: number
  average_basket: number
  by_cashier: {
    cashier: string
    transactions: number
    sales_total: number
  }[]
  top_products: {
    product_id: number
    product_name: string
    image: { url: string; alt_text: string } | null
    quantity_sold: number
    revenue: number
  }[]
}

export type InventoryReport = {
  low_stock: {
    id: number
    name: string
    sku: string
    media: { url: string; alt_text: string | null; media_type: string }[]
    stock: string
    reorder_level: string
    unit: string
  }[]
  expiring_soon: {
    id: number
    name: string
    sku: string
    media: { url: string; alt_text: string | null; media_type: string }[]
    stock: string
    unit: string
    expiry_date: string
  }[]
}

export type PosCurrency = {
  code: string
  name: string
  symbol: string
  decimal_places: number
  is_base: boolean
  rate_to_base: string
}

export type PosProductVariant = {
  id: number
  sku: string
  barcode: string | null
  unit_price: string
  unit_price_by_currency: Record<string, string>
  available_quantity: string
  attributes: { name: string; value: string }[]
}

export type PosProduct = {
  id: number
  name: string
  sku: string
  barcode: string | null
  unit: string
  unit_price: string
  unit_price_by_currency: Record<string, string>
  available_quantity: string
  image: { url: string; alt_text: string | null } | null
  variants: PosProductVariant[]
  tax_rates: { name: string; code: string; rate: string; is_compound: boolean }[]
}

export type PosBootstrapData = {
  catalog_snapshot_id: string
  created_at: string
  location: { id: number; code: string; name: string; currency: string }
  currencies: PosCurrency[]
  products: PosProduct[]
}

export type OfflineSalePayload = {
  client_order_id: string
  catalog_snapshot_id: string
  client_completed_at: string
  store_location_id: number
  customer_id?: number
  customer_name?: string
  customer_phone?: string
  customer_email?: string
  currency: 'GHS'
  payments: { method: PosPaymentMethod; amount: string; reference?: string }[]
  items: { product_id: number; product_variant_id?: number; quantity: number }[]
}

export type CustomerRecord = {
  id: number
  name: string
  phone: string | null
  email: string | null
  notes?: string | null
  is_active?: boolean
  created_at?: string
  sales?: {
    id: number
    sale_number: string
    total: string
    currency: string
    status: string
    created_at: string
  }[]
}

export type LoyaltyProgram = {
  id: number
  is_enabled: boolean
  points_per_base_currency: string
  redemption_points_per_base_currency: string
}

export type LoyaltyAccount = {
  id: number
  points_balance: string
  lifetime_points: string
  tier: string
}

export type LoyaltyTransaction = {
  id: number
  sale_id: number | null
  points: string
  type: string
  description: string
  created_at: string
  sale?: { id: number; sale_number: string } | null
}

export type PaginatedData<T> = {
  data: T[]
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export type CashierShiftSummary = {
  opening_float: string
  cash_sales: string
  cash_refunds: string
  cash_in: string
  cash_out: string
  expected_cash: string
  counted_cash: string | null
  difference: string | null
}

export type CashierShift = {
  id: number
  cashier_id: number
  store_location_id: number | null
  shift_number: string
  status: 'open' | 'closed'
  opened_at: string
  closed_at: string | null
  opening_float: string
  expected_cash: string
  cashier?: { id: number; name: string }
  cash_summary?: CashierShiftSummary
}

export type PosHold = {
  id: number
  hold_number: string
  cashier_id: number
  store_location_id: number
  customer_id: number | null
  currency: string
  note: string | null
  status: 'held' | 'completed' | 'cancelled'
  items: {
    id: number
    product_id: number
    product_variant_id: number | null
    product_name: string
    quantity: string
  }[]
  customer?: CustomerRecord | null
}

export type PosSale = {
  id: number
  sale_number: string
  subtotal: string
  tax_total: string
  total: string
  currency: string
  status: string
  payment_method: string
  customer_name: string | null
  customer_phone: string | null
  items: {
    id: number
    product_name: string
    quantity: string
    unit_price: string
    line_total: string
    tax_total: string
    tax_breakdown: { name: string; code: string; rate: string; amount: string }[]
  }[]
  payments: {
    method: PosPaymentMethod | 'loyalty_redemption'
    amount: string
    currency_code: string
    reference: string | null
  }[]
}

export type SaleSource = 'pos' | 'marketplace' | 'channel' | 'offline_pos'

export type SaleStatus = 'pending' | 'paid' | 'partially_refunded' | 'refunded' | 'cancelled'

export type DeliveryStatus = 'pending' | 'packed' | 'out_for_delivery' | 'delivered'

export type SaleItemRecord = {
  id: number
  product_id: number
  product_variant_id: number | null
  product_name: string
  quantity: string
  unit_price: string
  line_total: string
  tax_total: string
  tax_breakdown: { name: string; code: string; rate: string; amount: string }[]
}

export type SaleRefund = {
  id: number
  refund_number: string
  method: PosPaymentMethod | 'loyalty_points'
  amount: string
  reference: string | null
  status: 'pending' | 'completed'
}

export type SaleReturn = {
  id: number
  return_number: string
  reason: string
  notes: string | null
  status: 'pending' | 'completed'
  subtotal: string
  tax_total: string
  total: string
  created_at: string
  items: {
    id: number
    sale_item_id: number
    product_id: number
    quantity: string
    restock: boolean
    line_total: string
    tax_total: string
  }[]
  refunds: SaleRefund[]
}

export type SaleRecord = {
  id: number
  sale_number: string
  external_order_id: string | null
  source: SaleSource
  status: SaleStatus
  delivery_status: DeliveryStatus | null
  customer_name: string | null
  customer_phone: string | null
  customer_email: string | null
  subtotal: string
  tax_total: string
  total: string
  amount_paid: string
  balance_due: string
  currency: string
  payment_method: string
  carrier_name: string | null
  carrier_tracking_number: string | null
  rider_id: number | null
  created_at: string
  cashier?: { id: number; name: string } | null
  customer?: CustomerRecord | null
  rider?: { id: number; name: string } | null
  addresses?: {
    address_type: string
    first_name: string | null
    last_name: string | null
    address_line_1: string | null
    address_line_2: string | null
    city: string | null
    state: string | null
    postcode: string | null
    country: string | null
    phone: string | null
  }[]
  items?: SaleItemRecord[]
  payments?: {
    id: number
    method: PosPaymentMethod | 'loyalty_redemption'
    amount: string
    currency_code: string
    reference: string | null
  }[]
  returns?: SaleReturn[]
}

export type DeliveryRider = {
  id: number
  name: string
}

export type PosPaymentMethod = 'cash' | 'mobile_money' | 'card'

type ApiResponse<T> = {
  data: T
  message?: string
}

export type AuthenticatedUser = {
  id: number
  name: string
  email: string
  role: string
  phone: string | null
  permissions?: string[]
}

export const isAuthenticatedUser = (value: unknown): value is AuthenticatedUser => {
  if (typeof value !== 'object' || value === null) return false

  return (
    'id' in value &&
    'name' in value &&
    'email' in value &&
    'role' in value &&
    'phone' in value &&
    typeof value.id === 'number' &&
    typeof value.name === 'string' &&
    typeof value.email === 'string' &&
    typeof value.role === 'string' &&
    (typeof value.phone === 'string' || value.phone === null) &&
    (!('permissions' in value) ||
      (Array.isArray(value.permissions) && value.permissions.every(permission => typeof permission === 'string')))
  )
}

export class ApiError extends Error {
  constructor(message: string, readonly status: number) {
    super(message)
    this.name = 'ApiError'
  }
}

export const getAccessToken = () => {
  if (typeof window === 'undefined') return null

  return window.sessionStorage.getItem('retailpro.access-token')
}

export const saveAccessToken = (token: string) => {
  window.sessionStorage.setItem('retailpro.access-token', token)
}

export const clearAccessToken = () => {
  window.sessionStorage.removeItem('retailpro.access-token')
  window.sessionStorage.removeItem('retailpro.user')
  window.dispatchEvent(new Event('retailpro:auth-change'))
}

export const subscribeToAuthChanges = (onChange: () => void) => {
  if (typeof window === 'undefined') return () => {}

  window.addEventListener('retailpro:auth-change', onChange)

  return () => window.removeEventListener('retailpro:auth-change', onChange)
}

export const getStoredUserSnapshot = () => {
  if (typeof window === 'undefined') return ''

  return window.sessionStorage.getItem('retailpro.user') ?? ''
}

export const getAuthenticatedUser = () => {
  const serializedUser = getStoredUserSnapshot()

  if (!serializedUser) return null

  try {
    const user: unknown = JSON.parse(serializedUser)

    if (isAuthenticatedUser(user)) return user
  } catch {
    clearAccessToken()

    return null
  }

  clearAccessToken()

  return null
}

export const saveAuthenticatedUser = (user: AuthenticatedUser) => {
  window.sessionStorage.setItem('retailpro.user', JSON.stringify(user))
  window.dispatchEvent(new Event('retailpro:auth-change'))
}

export const apiRequest = async <T>(path: string, init: RequestInit = {}): Promise<T> => {
  const headers = new Headers(init.headers)

  headers.set('Accept', 'application/json')

  if (init.body) {
    if (typeof FormData !== 'undefined' && init.body instanceof FormData) {
      headers.delete('Content-Type')
    } else {
      headers.set('Content-Type', 'application/json')
    }
  }

  const token = getAccessToken()

  if (token) headers.set('Authorization', `Bearer ${token}`)

  let response: Response

  try {
    response = await fetch(`${apiBaseUrl}${path}`, { ...init, headers })
  } catch {
    throw new Error('Unable to reach the RetailPro API. Check that the Laravel server is running.')
  }

  const payload = (await response.json().catch(() => null)) as ApiResponse<T> | { message?: string } | null

  if (!response.ok) {
    const validationErrors =
      payload && 'errors' in payload && payload.errors && typeof payload.errors === 'object'
        ? Object.values(payload.errors).flat()
        : []

    const validationMessage = validationErrors.find((message): message is string => typeof message === 'string')

    throw new ApiError(
      validationMessage ?? payload?.message ?? `The API request failed (${response.status}).`,
      response.status
    )
  }

  if (!payload || !('data' in payload)) {
    throw new Error('The API returned an unexpected response.')
  }

  return payload.data
}

export const apiDownload = async (path: string): Promise<Blob> => {
  const headers = new Headers({ Accept: 'application/octet-stream' })
  const token = getAccessToken()

  if (token) headers.set('Authorization', `Bearer ${token}`)

  let response: Response

  try {
    response = await fetch(`${apiBaseUrl}${path}`, { headers })
  } catch {
    throw new Error('Unable to reach the RetailPro API. Check that the Laravel server is running.')
  }

  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as { message?: string } | null

    throw new ApiError(payload?.message ?? `The API request failed (${response.status}).`, response.status)
  }

  return response.blob()
}

export const signIn = async (email: string, password: string) => {
  const result = await apiRequest<{ token: string; user: AuthenticatedUser }>('/auth/login', {
    method: 'POST',
    body: JSON.stringify({ email, password }),
  })

  saveAccessToken(result.token)
  saveAuthenticatedUser(result.user)

  return result.user
}

export const updateAuthenticatedProfile = async (profile: Pick<AuthenticatedUser, 'name' | 'phone'>) => {
  const user = await apiRequest<AuthenticatedUser>('/auth/profile', {
    method: 'PATCH',
    body: JSON.stringify(profile),
  })

  saveAuthenticatedUser(user)

  return user
}

export const updateAuthenticatedPassword = (currentPassword: string, password: string, passwordConfirmation: string) =>
  apiRequest<{ message: string }>('/auth/password', {
    method: 'PUT',
    body: JSON.stringify({
      current_password: currentPassword,
      password,
      password_confirmation: passwordConfirmation,
    }),
  })

export const requestPasswordReset = (email: string) =>
  apiRequest<{ message: string }>('/auth/forgot-password', {
    method: 'POST',
    body: JSON.stringify({ email }),
  })

export const resetPassword = (email: string, token: string, password: string, passwordConfirmation: string) =>
  apiRequest<{ message: string }>('/auth/reset-password', {
    method: 'POST',
    body: JSON.stringify({
      email,
      token,
      password,
      password_confirmation: passwordConfirmation,
    }),
  })

export const getDashboard = () => apiRequest<DashboardData>('/dashboard')

export const getSalesReport = (from: string, to: string) => {
  const search = new URLSearchParams({ from, to })

  return apiRequest<SalesReport>(`/reports/sales?${search.toString()}`)
}

export const getInventoryReport = () => apiRequest<InventoryReport>('/reports/inventory')

export const getSales = (filters: {
  page: number
  perPage?: number
  query?: string
  status?: SaleStatus | ''
  source?: SaleSource | ''
  deliveryStatus?: DeliveryStatus | ''
  from?: string
  to?: string
}) => {
  const search = new URLSearchParams({ per_page: String(filters.perPage ?? 25), page: String(filters.page) })

  if (filters.query?.trim()) search.set('q', filters.query.trim())
  if (filters.status) search.set('status', filters.status)
  if (filters.source) search.set('source', filters.source)
  if (filters.deliveryStatus) search.set('delivery_status', filters.deliveryStatus)
  if (filters.from) search.set('from', filters.from)
  if (filters.to) search.set('to', filters.to)

  return apiRequest<PaginatedData<SaleRecord>>(`/sales?${search.toString()}`)
}

export const getSale = (saleId: number) => apiRequest<SaleRecord>(`/sales/${saleId}`)

export const getDeliveryShipments = (page = 1) =>
  apiRequest<PaginatedData<SaleRecord>>(`/delivery/shipments?per_page=25&page=${page}`)

export const getDeliveryRiders = () => apiRequest<DeliveryRider[]>('/delivery/riders')

export const updateSaleDelivery = (
  saleId: number,
  delivery: {
    delivery_status: DeliveryStatus
    rider_id?: number | null
    carrier_name?: string
    carrier_tracking_number?: string
  }
) =>
  apiRequest<SaleRecord>(`/sales/${saleId}/delivery`, {
    method: 'PATCH',
    body: JSON.stringify(delivery),
  })

export const cancelSale = (saleId: number) =>
  apiRequest<SaleRecord>(`/sales/${saleId}/cancel`, { method: 'POST' })

export const markSalePaid = (
  saleId: number,
  payment: { payment_method: PosPaymentMethod; reference?: string }
) =>
  apiRequest<SaleRecord>(`/sales/${saleId}/mark-paid`, {
    method: 'POST',
    body: JSON.stringify(payment),
  })

export const createSaleReturn = (
  saleId: number,
  saleReturn: {
    reason: string
    notes?: string
    refund_method: PosPaymentMethod
    items: { sale_item_id: number; quantity: string; restock: boolean }[]
  }
) =>
  apiRequest<SaleReturn>(`/sales/${saleId}/returns`, {
    method: 'POST',
    body: JSON.stringify(saleReturn),
  })

export const completeSaleRefund = (refundId: number, reference?: string) =>
  apiRequest<SaleRefund>(`/refunds/${refundId}/complete`, {
    method: 'POST',
    body: JSON.stringify(reference ? { reference } : {}),
  })

export const getPosBootstrap = () => apiRequest<PosBootstrapData>('/pos/bootstrap')

export const getPosCustomers = (query: string) => {
  const search = new URLSearchParams({ per_page: '10' })

  if (query.trim()) search.set('q', query.trim())

  return apiRequest<PaginatedData<CustomerRecord>>(`/customers?${search.toString()}`)
}

export const getPosCustomerLoyalty = (customerId: number) =>
  apiRequest<{
    is_enabled: boolean
    redemption_points_per_base_currency: string
    points_balance: string
  }>(`/pos/customers/${customerId}/loyalty`)

export const getCustomers = (filters: { page: number; perPage?: number; query?: string }) => {
  const search = new URLSearchParams({ per_page: String(filters.perPage ?? 25), page: String(filters.page) })

  if (filters.query?.trim()) search.set('q', filters.query.trim())

  return apiRequest<PaginatedData<CustomerRecord>>(`/customers?${search.toString()}`)
}

export const getCustomer = (customerId: number) => apiRequest<CustomerRecord>(`/customers/${customerId}`)

export const createCustomer = (customer: {
  name: string
  phone?: string
  email?: string
  notes?: string
}) =>
  apiRequest<CustomerRecord>('/customers', {
    method: 'POST',
    body: JSON.stringify(customer),
  })

export const updateCustomer = (
  customerId: number,
  customer: { name?: string; phone?: string | null; email?: string | null; notes?: string | null }
) =>
  apiRequest<CustomerRecord>(`/customers/${customerId}`, {
    method: 'PATCH',
    body: JSON.stringify(customer),
  })

export const getLoyaltyProgram = () => apiRequest<LoyaltyProgram>('/loyalty/program')

export const updateLoyaltyProgram = (settings: Partial<Omit<LoyaltyProgram, 'id'>>) =>
  apiRequest<LoyaltyProgram>('/loyalty/program', {
    method: 'PATCH',
    body: JSON.stringify(settings),
  })

export const getCustomerLoyalty = (customerId: number) =>
  apiRequest<{
    account: (LoyaltyAccount & { customer: Pick<CustomerRecord, 'id' | 'name' | 'phone'> }) | null
    transactions: PaginatedData<LoyaltyTransaction> | []
  }>(`/customers/${customerId}/loyalty`)

export const adjustCustomerLoyalty = (customerId: number, points: string, reason: string) =>
  apiRequest<LoyaltyTransaction & { account: LoyaltyAccount }>(`/customers/${customerId}/loyalty/adjustments`, {
    method: 'POST',
    body: JSON.stringify({ points, reason }),
  })

export const getOpenCashierShifts = () =>
  apiRequest<PaginatedData<CashierShift>>('/cashier-shifts?status=open&per_page=100')

export const openCashierShift = (openingFloat: string, storeLocationId: number) =>
  apiRequest<{ shift: CashierShift; cash_summary: CashierShiftSummary }>('/cashier-shifts', {
    method: 'POST',
    body: JSON.stringify({ opening_float: openingFloat, store_location_id: storeLocationId }),
  })

export const closeCashierShift = (shiftId: number, countedCash: string, note?: string) =>
  apiRequest<{ shift: CashierShift; cash_summary: CashierShiftSummary }>(`/cashier-shifts/${shiftId}/close`, {
    method: 'POST',
    body: JSON.stringify({ counted_cash: countedCash, closing_note: note }),
  })

export const getHeldPosCarts = () =>
  apiRequest<PaginatedData<PosHold>>('/pos/holds?status=held&per_page=100')

export const createPosHold = (hold: {
  store_location_id: number
  customer_id?: number
  currency: string
  items: { product_id: number; product_variant_id?: number; quantity: number }[]
}) =>
  apiRequest<PosHold>('/pos/holds', {
    method: 'POST',
    body: JSON.stringify(hold),
  })

export const cancelPosHold = (holdId: number) =>
  apiRequest<PosHold>(`/pos/holds/${holdId}/cancel`, { method: 'POST' })

export const checkoutPosSale = (sale: {
  store_location_id: number
  customer_id?: number
  customer_name?: string
  customer_phone?: string
  currency: string
  items?: { product_id: number; product_variant_id?: number; quantity: number }[]
  pos_hold_id?: number
  points_to_redeem?: string
  payments?: { method: PosPaymentMethod; amount: string; currency_code: string; reference?: string }[]
}) =>
  apiRequest<PosSale>('/sales', {
    method: 'POST',
    body: JSON.stringify(sale),
  })

export const syncOfflineSale = (sale: OfflineSalePayload) =>
  apiRequest<PosSale>('/sync/offline-sales', {
    method: 'POST',
    body: JSON.stringify(sale)
  })

export const signOut = async () => {
  try {
    await apiRequest('/auth/logout', { method: 'POST' })
  } finally {
    clearAccessToken()
  }
}
