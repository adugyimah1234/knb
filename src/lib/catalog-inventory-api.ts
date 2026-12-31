import { apiDownload, apiRequest, type PaginatedData } from '@/lib/retail-api'

export type CatalogProduct = {
  id: number
  name: string
  sku: string
  barcode: string | null
  category: string | null
  category_id?: number | null
  brand_id?: number | null
  brand?: { id: number; name: string; slug: string } | null
  primary_category?: { id: number; name: string; slug: string } | null
  categories?: { id: number; name: string; slug: string; parent_id?: number | null }[]
  tags?: { id: number; name: string; slug: string }[]
  media?: ProductMedia[]
  product_type?: 'simple' | 'variable' | 'grouped' | 'external'
  status?: 'draft' | 'pending' | 'publish' | 'private'
  stock_status?: 'instock' | 'outofstock' | 'onbackorder'
  is_featured?: boolean
  unit: string
  price: string
  cost_price: string
  stock: string
  reorder_level: string
  expiry_date: string | null
  is_active: boolean
  created_at?: string
  updated_at?: string
  tax_rates?: { id: number; name: string; code: string; rate: string; is_compound: boolean }[]
  location_stocks?: { id: number; store_location_id: number; stock: string; reserved_stock: string; location?: { id: number; name: string; code: string } }[]
}

export type ProductVariant = {
  id: number
  product_id: number
  sku: string
  barcode: string | null
  price: string | null
  cost_price: string | null
  stock: string
  reorder_level: string
  is_active: boolean
  attribute_values?: { id: number; value: string; attribute?: { id: number; name: string } }[]
}

export type InventoryStock = {
  id: number
  product_id: number
  product_variant_id: number | null
  store_location_id: number
  stock: string
  reserved_stock: string
  product: { id: number; name: string; sku: string; unit: string; media?: ProductMedia[] }
  variant?: { id: number; product_id: number; sku: string } | null
  location: { id: number; name: string; code: string }
}

export type InventoryMovement = {
  id: number
  type: string
  quantity_change: string
  running_balance: string
  reference: string | null
  note: string | null
  created_at: string
  product: { id: number; name: string; sku: string; media?: ProductMedia[] }
  variant?: { id: number; sku: string } | null
  user?: { id: number; name: string } | null
  location?: { id: number; name: string; code: string } | null
}

export type InventoryTransfer = {
  id: number
  transfer_number: string
  status: 'requested' | 'approved' | 'in_transit' | 'received' | 'cancelled'
  notes: string | null
  from_location_id: number
  to_location_id: number
  from_location?: { id: number; name: string; code: string }
  to_location?: { id: number; name: string; code: string }
  creator?: { id: number; name: string }
  created_at: string
  items: {
    id: number
    product_id: number
    product_variant_id: number | null
    requested_quantity: string
    dispatched_quantity: string
    received_quantity: string
    product: { id: number; name: string; sku: string; unit?: string; media?: ProductMedia[] }
    variant?: { id: number; sku: string } | null
  }[]
}

export type StockCount = {
  id: number
  count_number: string
  status: 'draft' | 'counting' | 'submitted' | 'approved' | 'cancelled'
  notes: string | null
  store_location_id: number
  location?: { id: number; name: string; code: string }
  creator?: { id: number; name: string }
  approver?: { id: number; name: string } | null
  items_count?: number
  items?: {
    id: number
    product_id: number
    product_variant_id: number | null
    system_quantity: string
    counted_quantity: string
    difference: string
    counted_at: string | null
    note: string | null
    product: { id: number; name: string; sku: string; unit: string; media?: ProductMedia[] }
    variant?: { id: number; sku: string } | null
  }[]
}

export type StockCountItem = NonNullable<StockCount['items']>[number]

export type ProductPayload = {
  name: string
  sku: string
  barcode: string | null
  category: string | null
  brand_id?: number | null
  category_id?: number | null
  category_ids?: number[]
  tag_ids?: number[]
  unit: string
  price: string
  cost_price: string
  reorder_level: string
  expiry_date: string | null
  tax_rate_ids: number[]
  opening_stock?: string
  opening_stock_location_id?: number
}

export type CatalogBrand = {
  id: number
  name: string
  slug: string
  description: string | null
  logo?: string | null
  logo_url?: string | null
  website: string | null
  is_active: boolean
}

export type CatalogCategory = {
  id: number
  parent_id: number | null
  parent?: { id: number; name: string } | null
  name: string
  slug: string
  description: string | null
  image?: string | null
  image_url?: string | null
  sort_order: number
  is_active: boolean
}

export type CatalogTag = {
  id: number
  name: string
  slug: string
  products_count?: number
}

export type ProductMedia = {
  id: number
  product_id: number
  url: string
  alt_text: string | null
  media_type: string
  sort_order: number
}

export type ProductReview = {
  id: number
  reviewer_name?: string | null
  rating: number
  title: string | null
  body: string | null
  status: 'pending' | 'approved' | 'rejected'
  created_at: string
  product?: { id: number; name: string; sku: string }
  customer?: { id: number; name: string; email: string } | null
}

export type ProductImportResult = {
  id: number
  status: 'completed' | 'failed' | 'processing'
  total_rows: number
  processed_rows: number
  failed_rows: number
  errors: { row: number; error: string }[] | null
}

export const getProducts = (options: {
  page?: number
  perPage?: number
  query?: string
  activeOnly?: boolean
  isActive?: boolean
  categoryId?: number
  brandId?: number
  productType?: string
  stockStatus?: string
} = {}) => {
  const search = new URLSearchParams({
    page: String(options.page ?? 1),
    per_page: String(options.perPage ?? 25),
    active_only: String(options.activeOnly ?? false),
  })

  if (options.query?.trim()) search.set('q', options.query.trim())
  if (options.isActive !== undefined) search.set('is_active', options.isActive ? '1' : '0')
  if (options.categoryId) search.set('category_id', String(options.categoryId))
  if (options.brandId) search.set('brand_id', String(options.brandId))
  if (options.productType) search.set('product_type', options.productType)
  if (options.stockStatus) search.set('stock_status', options.stockStatus)

  return apiRequest<PaginatedData<CatalogProduct>>(`/products?${search.toString()}`)
}

export const getAllProducts = async (activeOnly = true) => {
  const products: CatalogProduct[] = []
  let page = 1
  let lastPage = 1

  do {
    const result = await getProducts({ page, perPage: 100, activeOnly })

    products.push(...result.data)
    lastPage = result.last_page
    page += 1
  } while (page <= lastPage)

  return products
}

export const createProduct = (payload: ProductPayload) =>
  apiRequest<CatalogProduct>('/products', { method: 'POST', body: JSON.stringify(payload) })

export const updateProduct = (id: number, payload: Partial<ProductPayload> & { is_active?: boolean; is_featured?: boolean }) =>
  apiRequest<CatalogProduct>(`/products/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const bulkAddProductTaxRates = (taxRateIds: number[]) =>
  apiRequest<{ products_count: number }>('/products/bulk/tax-rates', {
    method: 'POST',
    body: JSON.stringify({ tax_rate_ids: taxRateIds }),
  })

export const getCatalogTaxonomies = async () => {
  const [brands, categories, tags] = await Promise.all([
    apiRequest<CatalogBrand[]>('/catalog/brands'),
    apiRequest<CatalogCategory[]>('/catalog/categories'),
    apiRequest<CatalogTag[]>('/catalog/tags'),
  ])

  return { brands, categories, tags }
}

export const createCatalogBrand = (payload: Pick<CatalogBrand, 'name'> & Partial<Pick<CatalogBrand, 'description' | 'website'>>) =>
  apiRequest<CatalogBrand>('/catalog/brands', { method: 'POST', body: JSON.stringify(payload) })

export const updateCatalogBrand = (id: number, payload: Partial<CatalogBrand>) =>
  apiRequest<CatalogBrand>(`/catalog/brands/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const uploadCatalogBrandLogo = (id: number, file: File) => {
  const formData = new FormData()

  formData.append('file', file)

  return apiRequest<CatalogBrand>(`/catalog/brands/${id}/logo`, { method: 'POST', body: formData })
}

export const createCatalogCategory = (payload: Pick<CatalogCategory, 'name'> & Partial<Pick<CatalogCategory, 'parent_id' | 'description' | 'sort_order'>>) =>
  apiRequest<CatalogCategory>('/catalog/categories', { method: 'POST', body: JSON.stringify(payload) })

export const updateCatalogCategory = (id: number, payload: Partial<CatalogCategory>) =>
  apiRequest<CatalogCategory>(`/catalog/categories/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const uploadCatalogCategoryImage = (id: number, file: File) => {
  const formData = new FormData()

  formData.append('file', file)

  return apiRequest<CatalogCategory>(`/catalog/categories/${id}/image`, { method: 'POST', body: formData })
}

export const createCatalogTag = (name: string) =>
  apiRequest<CatalogTag>('/catalog/tags', { method: 'POST', body: JSON.stringify({ name }) })

export const updateCatalogTag = (id: number, name: string) =>
  apiRequest<CatalogTag>(`/catalog/tags/${id}`, { method: 'PATCH', body: JSON.stringify({ name }) })

export const deleteCatalogTag = (id: number) =>
  apiRequest<{ id: number; deleted: boolean }>(`/catalog/tags/${id}`, { method: 'DELETE' })

export const uploadProductMedia = (productId: number, files: File[]) => {
  const formData = new FormData()

  files.forEach(file => formData.append('files[]', file))

  return apiRequest<ProductMedia[]>(`/products/${productId}/media`, { method: 'POST', body: formData })
}


export const deleteProductMedia = (productId: number, mediaId: number) =>
  apiRequest<{ id: number; deleted: boolean }>(`/products/${productId}/media/${mediaId}`, { method: 'DELETE' })

export const getProductReviews = (status: ProductReview['status'] | 'all' = 'pending') => {
  const query = status === 'all' ? '' : `?status=${status}`

  return apiRequest<{ data: ProductReview[]; current_page: number; last_page: number }>(`/admin/product-reviews${query}`)
}

export const moderateProductReview = (id: number, status: 'approved' | 'rejected') =>
  apiRequest<ProductReview>(`/admin/product-reviews/${id}/moderate`, { method: 'PATCH', body: JSON.stringify({ status }) })

export const getStorefrontProductReviews = (productId: number) =>
  apiRequest<{ average_rating: number; review_count: number; reviews: PaginatedData<ProductReview> }>(`/store/v1/products/${productId}/reviews`)

export const submitStorefrontProductReview = (productId: number, payload: {
  reviewer_name: string
  rating: number
  title?: string
  body: string
}) => apiRequest<{ id: number; status: 'pending'; message: string }>(`/store/v1/products/${productId}/reviews`, {
  method: 'POST',
  body: JSON.stringify(payload),
})

export const importProducts = (file: File, mode: 'create' | 'upsert') => {
  const formData = new FormData()

  formData.append('file', file)
  formData.append('mode', mode)

  return apiRequest<ProductImportResult>('/products/import', { method: 'POST', body: formData })
}

export const downloadProductImportTemplate = () => apiDownload('/products/import/template')

export const getProductVariants = (productId: number) =>
  apiRequest<ProductVariant[]>(`/products/${productId}/variants`)

export const createProductVariant = (productId: number, payload: {
  sku: string
  barcode: string | null
  price: string | null
  cost_price: string | null
  reorder_level: string
  opening_stock?: string
  store_location_id?: number
}) =>
  apiRequest<ProductVariant>(`/products/${productId}/variants`, { method: 'POST', body: JSON.stringify(payload) })

export const updateProductVariant = (
  productId: number,
  variantId: number,
  payload: Partial<Pick<ProductVariant, 'sku' | 'barcode' | 'price' | 'cost_price' | 'reorder_level' | 'is_active'>>
) =>
  apiRequest<ProductVariant>(`/products/${productId}/variants/${variantId}`, { method: 'PATCH', body: JSON.stringify(payload) })

const queryPage = (page: number, storeLocationId?: number | '', perPage = 50) => {
  const params = new URLSearchParams({ page: String(page), per_page: String(perPage) })

  if (storeLocationId) params.set('store_location_id', String(storeLocationId))

  return params.toString()
}

export const getInventoryStock = (page = 1, storeLocationId?: number | '', perPage = 50) =>
  apiRequest<PaginatedData<InventoryStock>>(`/inventory/stock?${queryPage(page, storeLocationId, perPage)}&include_variants=1`)

export const getInventoryMovements = (page = 1, storeLocationId?: number | '', perPage = 50) =>
  apiRequest<PaginatedData<InventoryMovement>>(`/inventory/movements?${queryPage(page, storeLocationId, perPage)}`)

export const createInventoryAdjustment = (payload: {
  product_id: number
  product_variant_id?: number
  store_location_id: number
  quantity_change: string
  type: 'purchase' | 'adjustment' | 'return' | 'damage' | 'expiry'
  note: string
}) =>
  apiRequest<InventoryMovement>('/inventory/adjustments', { method: 'POST', body: JSON.stringify(payload) })

export const getInventoryTransfers = (page = 1, storeLocationId?: number | '', perPage = 50) =>
  apiRequest<PaginatedData<InventoryTransfer>>(`/inventory/transfers?${queryPage(page, storeLocationId, perPage)}`)

export const createInventoryTransfer = (payload: {
  from_location_id: number
  to_location_id: number
  notes: string | null
  items: { product_id: number; product_variant_id?: number; quantity: string }[]
}) =>
  apiRequest<InventoryTransfer>('/inventory/transfers', { method: 'POST', body: JSON.stringify(payload) })

export const approveInventoryTransfer = (id: number) =>
  apiRequest<InventoryTransfer>(`/inventory/transfers/${id}/approve`, { method: 'POST', body: '{}' })

export const dispatchInventoryTransfer = (id: number, items: { inventory_transfer_item_id: number; quantity: string }[]) =>
  apiRequest<InventoryTransfer>(`/inventory/transfers/${id}/dispatch`, { method: 'POST', body: JSON.stringify({ items }) })

export const receiveInventoryTransfer = (
  id: number,
  items: { inventory_transfer_item_id: number; quantity: string; discrepancy_note?: string }[],
  finalize: boolean,
  discrepancyNotes?: string
) =>
  apiRequest<InventoryTransfer>(`/inventory/transfers/${id}/receive`, {
    method: 'POST',
    body: JSON.stringify({ items, finalize, discrepancy_notes: discrepancyNotes }),
  })

export const cancelInventoryTransfer = (id: number, reason: string) =>
  apiRequest<InventoryTransfer>(`/inventory/transfers/${id}/cancel`, { method: 'POST', body: JSON.stringify({ reason }) })

export const getStockCounts = (page = 1, storeLocationId?: number | '', perPage = 50) =>
  apiRequest<PaginatedData<StockCount>>(`/inventory/stock-counts?${queryPage(page, storeLocationId, perPage)}`)

export const createStockCount = (payload: {
  store_location_id: number
  notes: string | null
  items: { product_id: number; product_variant_id?: number }[]
}) =>
  apiRequest<StockCount>('/inventory/stock-counts', { method: 'POST', body: JSON.stringify(payload) })

export const getStockCount = (id: number) => apiRequest<StockCount>(`/inventory/stock-counts/${id}`)

export const startStockCount = (id: number) =>
  apiRequest<StockCount>(`/inventory/stock-counts/${id}/start`, { method: 'POST', body: '{}' })

export const updateStockCountItem = (countId: number, itemId: number, countedQuantity: string, note: string | null) =>
  apiRequest<StockCountItem>(`/inventory/stock-counts/${countId}/items/${itemId}`, {
    method: 'PATCH',
    body: JSON.stringify({ counted_quantity: countedQuantity, note }),
  })

export const submitStockCount = (id: number) =>
  apiRequest<StockCount>(`/inventory/stock-counts/${id}/submit`, { method: 'POST', body: '{}' })

export const approveStockCount = (id: number) =>
  apiRequest<StockCount>(`/inventory/stock-counts/${id}/approve`, { method: 'POST', body: '{}' })

export const cancelStockCount = (id: number, reason: string) =>
  apiRequest<StockCount>(`/inventory/stock-counts/${id}/cancel`, { method: 'POST', body: JSON.stringify({ reason }) })
