const apiBaseUrl = (process.env.NEXT_PUBLIC_API_URL ?? 'http://127.0.0.1:8000/api').replace(/\/$/, '')
const tokenKey = 'retailpro.supplier-portal-token'

type ApiResponse<T> = { data: T; message?: string }

export class SupplierPortalApiError extends Error {
  constructor(message: string, readonly status: number) {
    super(message)
    this.name = 'SupplierPortalApiError'
  }
}

export type SupplierPortalAccount = {
  id: number
  name: string
  email: string
  supplier: { id: number; name: string }
}

export type SupplierPortalProduct = {
  id: number
  name: string
  sku: string
  unit: string
  media?: { url: string; alt_text: string | null; media_type: string }[]
}

export type SupplierPortalOrder = {
  id: number
  order_number: string
  status: 'draft' | 'ordered' | 'partially_received' | 'received' | 'cancelled'
  supplier_response_status: 'pending' | 'accepted' | 'declined' | 'shipped'
  supplier_response_note: string | null
  supplier_expected_at: string | null
  supplier_tracking_reference: string | null
  supplier_shipped_at: string | null
  currency: string
  total: string
  notes: string | null
  created_at: string
  ordered_at: string | null
  location?: { id: number; name: string; code: string } | null
  items: {
    id: number
    quantity_ordered: string
    quantity_received: string
    unit_cost: string
    line_total: string
    product: SupplierPortalProduct
    variant?: { id: number; sku: string } | null
  }[]
}

export type SupplierPortalSupply = {
  id: number
  supplier_sku: string | null
  unit_cost: string
  lead_time_days: number | null
  is_active: boolean
  product: SupplierPortalProduct
  variant?: { id: number; sku: string } | null
}

const getToken = () => typeof window === 'undefined' ? null : window.sessionStorage.getItem(tokenKey)

const setToken = (token: string) => window.sessionStorage.setItem(tokenKey, token)

export const clearSupplierPortalSession = () => {
  if (typeof window !== 'undefined') window.sessionStorage.removeItem(tokenKey)
}

const request = async <T>(path: string, init: RequestInit = {}): Promise<T> => {
  const headers = new Headers(init.headers)

  headers.set('Accept', 'application/json')
  if (init.body) headers.set('Content-Type', 'application/json')
  const token = getToken()

  if (token) headers.set('Authorization', `Bearer ${token}`)

  let response: Response

  try {
    response = await fetch(`${apiBaseUrl}${path}`, { ...init, headers })
  } catch {
    throw new Error('Unable to reach the RetailPro API. Check that the server is running.')
  }

  const payload = await response.json().catch(() => null) as ApiResponse<T> | { message?: string } | null

  if (!response.ok) {
    const validationErrors = payload && 'errors' in payload && payload.errors && typeof payload.errors === 'object'
      ? Object.values(payload.errors).flat()
      : []

    const message = validationErrors.find((entry): entry is string => typeof entry === 'string')

    throw new SupplierPortalApiError(message ?? payload?.message ?? `The API request failed (${response.status}).`, response.status)
  }

  if (!payload || !('data' in payload)) throw new Error('The API returned an unexpected response.')

  return payload.data
}

export const supplierPortalLogin = async (email: string, password: string) => {
  const result = await request<{ token: string; account: SupplierPortalAccount }>('/supplier-portal/login', {
    method: 'POST',
    body: JSON.stringify({ email, password }),
  })

  setToken(result.token)

  return result.account
}

export const activateSupplierPortalAccount = async (email: string, token: string, password: string, passwordConfirmation: string) => {
  const result = await request<{ token: string; account: SupplierPortalAccount }>('/supplier-portal/activate', {
    method: 'POST',
    body: JSON.stringify({
      email,
      token,
      password,
      password_confirmation: passwordConfirmation,
    }),
  })

  setToken(result.token)

  return result.account
}

export const getSupplierPortalAccount = () => request<SupplierPortalAccount>('/supplier-portal/me')

export const signOutSupplierPortal = async () => {
  try {
    await request<{ message: string }>('/supplier-portal/logout', { method: 'POST', body: '{}' })
  } finally {
    clearSupplierPortalSession()
  }
}

export const getSupplierPortalOrders = () =>
  request<{ data: SupplierPortalOrder[] }>('/supplier-portal/orders?per_page=100').then(result => result.data)

export const getSupplierPortalSupplies = () =>
  request<SupplierPortalSupply[]>('/supplier-portal/supplies')

export const respondToSupplierOrder = (
  id: number,
  response: 'accepted' | 'declined',
  expectedAt: string,
  note: string
) =>
  request<SupplierPortalOrder>(`/supplier-portal/orders/${id}/response`, {
    method: 'POST',
    body: JSON.stringify({ response, expected_at: expectedAt || null, note: note || null }),
  })

export const updateSupplierOrderShipment = (
  id: number,
  trackingReference: string,
  expectedAt: string,
  note: string
) =>
  request<SupplierPortalOrder>(`/supplier-portal/orders/${id}/shipment`, {
    method: 'POST',
    body: JSON.stringify({
      tracking_reference: trackingReference || null,
      expected_at: expectedAt || null,
      note: note || null,
    }),
  })

export const updateSupplierSupply = (
  id: number,
  isAvailable: boolean,
  leadTimeDays: number | null,
  supplierSku: string,
  unitCost: string
) =>
  request<SupplierPortalSupply>(`/supplier-portal/supplies/${id}`, {
    method: 'PATCH',
    body: JSON.stringify({
      is_available: isAvailable,
      lead_time_days: leadTimeDays,
      supplier_sku: supplierSku || null,
      unit_cost: unitCost,
    }),
  })
