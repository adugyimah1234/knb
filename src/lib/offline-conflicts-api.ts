import { apiRequest, type PaginatedData } from '@/lib/retail-api'

export type OfflineStockConflict = {
  id: number
  sale_id: number
  sale_item_id: number
  product_id: number
  product_variant_id: number | null
  store_location_id: number
  quantity_sold: string
  available_before: string
  shortfall: string
  status: 'open' | 'resolved'
  resolution_note: string | null
  resolved_at: string | null
  sale?: {
    id: number
    sale_number: string
    client_order_id: string | null
    client_completed_at: string | null
  }
  product?: { id: number; name: string; sku: string; media?: { url: string; alt_text: string | null; media_type: string }[] }
  variant?: { id: number; sku: string } | null
  location?: { id: number; name: string; code: string }
  resolver?: { id: number; name: string } | null
}

export const getOfflineStockConflicts = (status: OfflineStockConflict['status'], page = 1) =>
  apiRequest<PaginatedData<OfflineStockConflict>>(
    `/inventory/offline-conflicts?status=${status}&per_page=50&page=${page}`
  )

export const resolveOfflineStockConflict = (conflictId: number, resolutionNote: string) =>
  apiRequest<OfflineStockConflict>(`/inventory/offline-conflicts/${conflictId}/resolve`, {
    method: 'POST',
    body: JSON.stringify({ resolution_note: resolutionNote })
  })
