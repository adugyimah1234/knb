import { apiRequest, type PaginatedData } from '@/lib/retail-api'
import type { ProductVariant } from '@/lib/catalog-inventory-api'

export type SupplierRecord = {
  id: number
  name: string
  contact_name: string | null
  phone: string | null
  email: string | null
  address: string | null
  tax_id: string | null
  is_active: boolean
}

export type SupplierPayload = Pick<
  SupplierRecord,
  'name' | 'contact_name' | 'phone' | 'email' | 'address' | 'tax_id'
>

export type PurchaseOrderItem = {
  id: number
  product_id: number
  product_variant_id: number | null
  quantity_ordered: string
  quantity_received: string
  unit_cost: string
  line_total: string
  product: { id: number; name: string; sku: string; unit?: string }
  variant?: ProductVariant | null
}

export type PurchaseReceipt = {
  id: number
  receipt_number: string
  received_at: string
  notes: string | null
  location?: { id: number; name: string; code: string }
  receiver?: { id: number; name: string }
  items: {
    id: number
    purchase_order_item_id: number
    product_id: number
    product_variant_id: number | null
    quantity: string
    unit_cost: string
    product?: { id: number; name: string; sku: string }
    variant?: ProductVariant | null
  }[]
}

export type PurchaseOrderStatus = 'draft' | 'ordered' | 'partially_received' | 'received' | 'cancelled'

export type PurchaseOrderRecord = {
  id: number
  order_number: string
  supplier_id: number
  store_location_id: number
  created_by: number
  status: PurchaseOrderStatus
  subtotal: string
  tax_total: string
  total: string
  notes: string | null
  created_at: string
  ordered_at: string | null
  received_at: string | null
  supplier?: { id: number; name: string }
  creator?: { id: number; name: string }
  location?: { id: number; name: string; code: string }
  items?: PurchaseOrderItem[]
  receipts?: PurchaseReceipt[]
}

export const getSuppliers = (page = 1, query = '') => {
  const search = new URLSearchParams({ page: String(page), per_page: '50' })

  if (query.trim()) search.set('q', query.trim())

  return apiRequest<PaginatedData<SupplierRecord>>(`/suppliers?${search.toString()}`)
}

export const createSupplier = (payload: SupplierPayload) =>
  apiRequest<SupplierRecord>('/suppliers', { method: 'POST', body: JSON.stringify(payload) })

export const updateSupplier = (id: number, payload: Partial<SupplierPayload>) =>
  apiRequest<SupplierRecord>(`/suppliers/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getPurchaseOrders = (page = 1, status: PurchaseOrderStatus | '' = '') => {
  const search = new URLSearchParams({ page: String(page), per_page: '25' })

  if (status) search.set('status', status)

  return apiRequest<PaginatedData<PurchaseOrderRecord>>(`/purchase-orders?${search.toString()}`)
}

export const getPurchaseOrder = (id: number) =>
  apiRequest<PurchaseOrderRecord>(`/purchase-orders/${id}`)

export const createPurchaseOrder = (payload: {
  supplier_id: number
  store_location_id: number
  notes: string | null
  items: { product_id: number; product_variant_id?: number; quantity: string; unit_cost: string }[]
}) =>
  apiRequest<PurchaseOrderRecord>('/purchase-orders', { method: 'POST', body: JSON.stringify(payload) })

export const sendPurchaseOrder = (id: number) =>
  apiRequest<PurchaseOrderRecord>(`/purchase-orders/${id}/send`, { method: 'POST', body: '{}' })

export const receivePurchaseOrder = (
  id: number,
  items: { purchase_order_item_id: number; quantity: string }[],
  notes: string | null
) =>
  apiRequest<PurchaseOrderRecord>(`/purchase-orders/${id}/receive`, {
    method: 'POST',
    body: JSON.stringify({ items, notes }),
  })
