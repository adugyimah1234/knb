'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, useReactTable } from '@tanstack/react-table'
import { Building2, Copy, FileText, Plus, RefreshCw, Search, Send, Truck } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import CurrencyAmount from '@/components/shared/currency-amount'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import ProductImage from '@/components/product-image'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldGroup, FieldLabel, FieldSet, FieldLegend } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { ApiError, clearAccessToken, getAccessToken } from '@/lib/retail-api'
import { getAllProducts, getProductVariants, type CatalogProduct, type ProductVariant } from '@/lib/catalog-inventory-api'
import { getAdminLocations, type StoreLocationRecord } from '@/lib/admin-settings-api'
import {
  createPurchaseOrder,
  createSupplier,
  getPurchaseOrder,
  getPurchaseOrders,
  getSuppliers,
  inviteSupplierPortal,
  receivePurchaseOrder,
  sendPurchaseOrder,
  updateSupplier,
  updateSupplierPortalAccess,
  type PurchaseOrderRecord,
  type PurchaseOrderItem,
  type PurchaseOrderStatus,
  type SupplierPortalInvitation,
  type SupplierPayload,
  type SupplierRecord,
} from '@/lib/purchasing-api'

type SupplierDraft = {
  name: string
  contact_name: string
  phone: string
  email: string
  address: string
  tax_id: string
}

type PurchaseLineDraft = {
  product_id: string
  product_variant_id: string
  quantity: string
  unit_cost: string
}

const blankSupplier = (): SupplierDraft => ({
  name: '',
  contact_name: '',
  phone: '',
  email: '',
  address: '',
  tax_id: '',
})

const blankLine = (): PurchaseLineDraft => ({
  product_id: '',
  product_variant_id: '',
  quantity: '',
  unit_cost: '',
})

const orderStatuses: { value: PurchaseOrderStatus | ''; label: string }[] = [
  { value: '', label: 'All statuses' },
  { value: 'draft', label: 'Draft' },
  { value: 'ordered', label: 'Ordered' },
  { value: 'partially_received', label: 'Partially received' },
  { value: 'received', label: 'Received' },
  { value: 'cancelled', label: 'Cancelled' },
]

const orderStatusName = (status: PurchaseOrderStatus) =>
  orderStatuses.find(option => option.value === status)?.label ?? status

const supplierResponseName = (status: PurchaseOrderRecord['supplier_response_status']) =>
  ({ pending: 'Awaiting supplier', accepted: 'Accepted', declined: 'Declined', shipped: 'Shipped' })[status]

const statusVariant = (status: PurchaseOrderStatus): 'default' | 'secondary' | 'outline' | 'destructive' => {
  if (status === 'received') return 'default'
  if (status === 'partially_received') return 'secondary'
  if (status === 'cancelled') return 'destructive'

  return 'outline'
}

const money = (value: string | number) => <CurrencyAmount amount={value} currency='GHS' />

const PurchasingPage = () => {
  const router = useRouter()
  const [tab, setTab] = useState('orders')
  const [suppliers, setSuppliers] = useState<SupplierRecord[]>([])
  const [supplierPage, setSupplierPage] = useState(1)
  const [supplierPerPage, setSupplierPerPage] = useState(50)
  const [supplierLastPage, setSupplierLastPage] = useState(1)
  const [supplierTotal, setSupplierTotal] = useState(0)
  const [supplierSearchInput, setSupplierSearchInput] = useState('')
  const [supplierSearch, setSupplierSearch] = useState('')
  const [supplierDialogOpen, setSupplierDialogOpen] = useState(false)
  const [invitationDialogOpen, setInvitationDialogOpen] = useState(false)
  const [invitation, setInvitation] = useState<SupplierPortalInvitation | null>(null)
  const [portalActionSupplierId, setPortalActionSupplierId] = useState<number | null>(null)
  const [editingSupplier, setEditingSupplier] = useState<SupplierRecord | null>(null)
  const [supplierDraft, setSupplierDraft] = useState<SupplierDraft>(blankSupplier())

  const [orders, setOrders] = useState<PurchaseOrderRecord[]>([])
  const [orderPage, setOrderPage] = useState(1)
  const [orderPerPage, setOrderPerPage] = useState(25)
  const [orderLastPage, setOrderLastPage] = useState(1)
  const [orderTotal, setOrderTotal] = useState(0)
  const [statusFilter, setStatusFilter] = useState<PurchaseOrderStatus | ''>('')
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [refresh, setRefresh] = useState(0)
  const [busy, setBusy] = useState(false)

  const [orderDialogOpen, setOrderDialogOpen] = useState(false)
  const [orderSupplierId, setOrderSupplierId] = useState('')
  const [orderLocationId, setOrderLocationId] = useState('')
  const [orderNotes, setOrderNotes] = useState('')
  const [orderLines, setOrderLines] = useState<PurchaseLineDraft[]>([blankLine()])

  const [selectedOrder, setSelectedOrder] = useState<PurchaseOrderRecord | null>(null)
  const [orderDetailOpen, setOrderDetailOpen] = useState(false)
  const [receiveQuantities, setReceiveQuantities] = useState<Record<number, string>>({})
  const [receiptNotes, setReceiptNotes] = useState('')

  const [supplierLoading, setSupplierLoading] = useState(false)
  const activeLocations = useMemo(() => locations.filter(location => location.is_active), [locations])

  const handleError = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) {
      clearAccessToken()
      router.replace('/pages/auth/login')

      return
    }

    toast.error(cause instanceof Error ? cause.message : 'The request could not be completed.')
  }, [router])

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSupplierSearch(supplierSearchInput.trim())
      setSupplierPage(1)
    }, 250)

    return () => window.clearTimeout(timer)
  }, [supplierSearchInput])

  useEffect(() => {
    let active = true

    const loadSetup = async () => {
      if (!getAccessToken()) {
        router.replace('/pages/auth/login')
        setLoading(false)

        return
      }

      try {
        const [productData, locationData] = await Promise.all([getAllProducts(true), getAdminLocations()])

        if (!active) return

        setProducts(productData)
        setLocations(locationData)

        const primary = locationData.find(location => location.is_active && location.is_primary)
          ?? locationData.find(location => location.is_active)

        if (primary) setOrderLocationId(current => current || String(primary.id))
      } catch (cause) {
        if (!active) return

        setError(cause instanceof Error ? cause.message : 'Could not load purchasing setup.')
        handleError(cause)
      }
    }

    void loadSetup()

    return () => {
      active = false
    }
  }, [handleError, refresh, router])

  useEffect(() => {
    let active = true

    const loadSuppliers = async () => {
      setSupplierLoading(true)

      try {
        const result = await getSuppliers(supplierPage, supplierSearch, supplierPerPage)

        if (!active) return

        setSuppliers(result.data)
        setSupplierLastPage(result.last_page)
        setSupplierTotal(result.total)
      } catch (cause) {
        if (active) handleError(cause)
      } finally {
        if (active) setSupplierLoading(false)
      }
    }

    void loadSuppliers()

    return () => {
      active = false
    }
  }, [handleError, refresh, supplierPage, supplierPerPage, supplierSearch])

  useEffect(() => {
    let active = true

    const loadOrders = async () => {
      setLoading(true)
      setError(null)

      try {
        const result = await getPurchaseOrders(orderPage, statusFilter, orderPerPage)

        if (!active) return

        setOrders(result.data)
        setOrderLastPage(result.last_page)
        setOrderTotal(result.total)
      } catch (cause) {
        if (!active) return

        setError(cause instanceof Error ? cause.message : 'Could not load purchase orders.')
        handleError(cause)
      } finally {
        if (active) setLoading(false)
      }
    }

    void loadOrders()

    return () => {
      active = false
    }
  }, [handleError, orderPage, orderPerPage, refresh, statusFilter])

  const resetSupplierDraft = () => {
    setEditingSupplier(null)
    setSupplierDraft(blankSupplier())
    setSupplierDialogOpen(true)
  }

  const editSupplier = useCallback((supplier: SupplierRecord) => {
    setEditingSupplier(supplier)
    setSupplierDraft({
      name: supplier.name,
      contact_name: supplier.contact_name ?? '',
      phone: supplier.phone ?? '',
      email: supplier.email ?? '',
      address: supplier.address ?? '',
      tax_id: supplier.tax_id ?? '',
    })
    setSupplierDialogOpen(true)
  }, [])

  const saveSupplier = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    const payload: SupplierPayload = {
      name: supplierDraft.name.trim(),
      contact_name: supplierDraft.contact_name.trim() || null,
      phone: supplierDraft.phone.trim() || null,
      email: supplierDraft.email.trim() || null,
      address: supplierDraft.address.trim() || null,
      tax_id: supplierDraft.tax_id.trim() || null,
    }

    try {
      if (editingSupplier) {
        await updateSupplier(editingSupplier.id, payload)
        toast.success('Supplier details updated.')
      } else {
        await createSupplier(payload)
        toast.success('Supplier added.')
      }

      setSupplierDialogOpen(false)
      setRefresh(current => current + 1)
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const invitePortalAccount = useCallback(async (supplier: SupplierRecord) => {
    setPortalActionSupplierId(supplier.id)

    try {
      const result = await inviteSupplierPortal(supplier.id)

      setInvitation(result)
      setInvitationDialogOpen(true)
      setRefresh(value => value + 1)
      toast.success('Supplier invitation link created. Send it to the supplier securely.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setPortalActionSupplierId(null)
    }

  }, [handleError])

  const togglePortalAccount = useCallback(async (supplier: SupplierRecord) => {
    if (!supplier.portal_account) return
    setPortalActionSupplierId(supplier.id)

    try {
      await updateSupplierPortalAccess(supplier.id, !supplier.portal_account.is_active)
      setRefresh(value => value + 1)
      toast.success(supplier.portal_account.is_active ? 'Supplier portal access disabled.' : 'Supplier portal access enabled.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setPortalActionSupplierId(null)
    }
  }, [handleError])

  const copyInvitationLink = async () => {
    if (!invitation || typeof window === 'undefined') return
    const link = `${window.location.origin}/supplier/activate?email=${encodeURIComponent(invitation.email)}&token=${encodeURIComponent(invitation.invitation_token)}`

    try {
      await navigator.clipboard.writeText(link)
      toast.success('Invitation link copied.')
    } catch {
      toast.error('Clipboard access is unavailable. Select and copy the invitation link manually.')
    }
  }

  const saveOrder = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    const enteredLines = orderLines.filter(line =>
      line.product_id || line.product_variant_id || line.quantity || line.unit_cost
    )

    if (enteredLines.some(line =>
      !line.product_id || Number(line.quantity) <= 0 || line.unit_cost.trim() === '' || Number(line.unit_cost) < 0
    )) {
      toast.error('Complete the product, quantity, and unit cost on every started order line.')

      return
    }

    const keys = enteredLines.map(line => `${line.product_id}:${line.product_variant_id || 'base'}`)

    if (new Set(keys).size !== keys.length) {
      toast.error('A product or variant can appear only once on a purchase order.')

      return
    }

    const items = enteredLines.map(line => ({
        product_id: Number(line.product_id),
        ...(line.product_variant_id ? { product_variant_id: Number(line.product_variant_id) } : {}),
        quantity: line.quantity,
        unit_cost: line.unit_cost,
      }))

    if (!orderSupplierId || !orderLocationId || !items.length) {
      toast.error('Choose a supplier, receiving location, and at least one valid product line.')

      return
    }

    setBusy(true)

    try {
      const order = await createPurchaseOrder({
        supplier_id: Number(orderSupplierId),
        store_location_id: Number(orderLocationId),
        notes: orderNotes.trim() || null,
        items,
      })

      toast.success(`Draft ${order.order_number} created.`)
      setOrderDialogOpen(false)
      setOrderLines([blankLine()])
      setOrderNotes('')
      setRefresh(current => current + 1)
      await openOrder(order)
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const openOrder = useCallback(async (order: PurchaseOrderRecord) => {
    setOrderDetailOpen(true)
    setSelectedOrder(null)
    setReceiveQuantities({})
    setReceiptNotes('')

    try {
      const detail = await getPurchaseOrder(order.id)

      setSelectedOrder(detail)
    } catch (cause) {
      handleError(cause)
    }
  }, [handleError])

  const refreshOrderDetail = async (id: number) => {
    const detail = await getPurchaseOrder(id)

    setSelectedOrder(detail)

    return detail
  }

  const sendOrder = async () => {
    if (!selectedOrder) return
    setBusy(true)

    try {
      const result = await sendPurchaseOrder(selectedOrder.id)

      await refreshOrderDetail(selectedOrder.id)

      if (result.supplier_notification?.sent) {
        toast.success('Purchase order marked as sent and emailed to the supplier.')
      } else if (result.supplier_notification?.message) {
        toast.warning(result.supplier_notification.message)
      } else {
        toast.success('Purchase order marked as sent. The supplier can review it in the portal.')
      }

      setRefresh(current => current + 1)
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const postReceipt = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedOrder?.items?.length) return

    const items = selectedOrder.items
      .filter(item => Number(receiveQuantities[item.id] ?? 0) > 0)
      .map(item => ({ purchase_order_item_id: item.id, quantity: receiveQuantities[item.id] }))

    if (!items.length) {
      toast.error('Enter a received quantity for at least one item.')

      return
    }

    const exceedsRemaining = selectedOrder.items.some(item =>
      Number(receiveQuantities[item.id] ?? 0) > Number(item.quantity_ordered) - Number(item.quantity_received)
    )

    if (exceedsRemaining) {
      toast.error('A received quantity cannot exceed the remaining amount on the order.')

      return
    }

    setBusy(true)

    try {
      await receivePurchaseOrder(selectedOrder.id, items, receiptNotes.trim() || null)
      const updated = await refreshOrderDetail(selectedOrder.id)

      setReceiveQuantities({})
      setReceiptNotes('')
      toast.success(`Goods receipt recorded. ${updated.order_number} is ${orderStatusName(updated.status).toLowerCase()}.`)
      setRefresh(current => current + 1)
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const orderColumns = useMemo<ColumnDef<PurchaseOrderRecord>[]>(
    () => [
      {
        accessorKey: 'order_number',
        header: 'Order',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex flex-col gap-1'>
            <span className='font-medium'>{row.original.order_number}</span>
            <span className='text-xs text-muted-foreground'>{new Date(row.original.created_at).toLocaleDateString('en-GH')}</span>
          </div>
        )
      },
      { accessorKey: 'supplier.name', id: 'supplier', header: 'Supplier', enableSorting: false, cell: ({ row }) => row.original.supplier?.name ?? '—' },
      { accessorKey: 'location.name', id: 'location', header: 'Receiving location', enableSorting: false, cell: ({ row }) => row.original.location?.name ?? '—' },
      { accessorKey: 'creator.name', id: 'creator', header: 'Created by', enableSorting: false, cell: ({ row }) => row.original.creator?.name ?? '—' },
      { accessorKey: 'total', header: 'Total', enableSorting: false, cell: ({ row }) => money(row.original.total) },
      {
        accessorKey: 'status',
        header: 'Status',
        enableSorting: false,
        cell: ({ row }) => <Badge variant={statusVariant(row.original.status)}>{orderStatusName(row.original.status)}</Badge>
      }
    ],
    []
  )

  const supplierColumns = useMemo<ColumnDef<SupplierRecord>[]>(
    () => [
      { accessorKey: 'name', header: 'Supplier', enableSorting: false, cell: ({ row }) => <span className='font-medium'>{row.original.name}</span> },
      { accessorKey: 'contact_name', header: 'Contact', enableSorting: false, cell: ({ row }) => row.original.contact_name || '—' },
      { accessorKey: 'phone', header: 'Phone', enableSorting: false, cell: ({ row }) => row.original.phone || '—' },
      {
        accessorKey: 'email',
        header: 'Email',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex flex-col gap-1'>
            <span>{row.original.email || '—'}</span>
            {row.original.portal_account && (
              <Badge variant={row.original.portal_account.is_active ? 'secondary' : 'outline'} className='w-fit'>
                {!row.original.portal_account.is_active ? 'Portal disabled' : row.original.portal_account.is_activated ? 'Portal active' : 'Invitation pending'}
              </Badge>
            )}
          </div>
        )
      },
      {
        id: 'supplies',
        header: 'Supplies',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex flex-col gap-1'>
            <span>{row.original.total_supplies_count ? `${row.original.available_supplies_count ?? 0}/${row.original.total_supplies_count} available` : 'No items linked'}</span>
            {row.original.latest_supply_update_at && <span className='text-xs text-muted-foreground'>Updated {new Date(row.original.latest_supply_update_at).toLocaleDateString('en-GH')}</span>}
          </div>
        )
      },
      { accessorKey: 'tax_id', header: 'Tax ID', enableSorting: false, cell: ({ row }) => row.original.tax_id || '—' },
      { accessorKey: 'address', header: 'Address', enableSorting: false, cell: ({ row }) => <span className='block max-w-56 truncate'>{row.original.address || '—'}</span> }
    ],
    []
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const orderTable = useReactTable({
    data: orders,
    columns: orderColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: order => String(order.id),
    manualPagination: true,
    pageCount: orderLastPage
  })

  const supplierTable = useReactTable({
    data: suppliers,
    columns: supplierColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: supplier => String(supplier.id),
    manualPagination: true,
    pageCount: supplierLastPage
  })

  const orderItemColumns = useMemo<ColumnDef<PurchaseOrderItem>[]>(
    () => [
      {
        accessorKey: 'product.name',
        id: 'product',
        header: 'Item',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex items-center gap-3'>
            <ProductImage name={row.original.product.name} src={row.original.product.media?.find(media => media.media_type === 'image')?.url} alt={row.original.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' />
            <div className='flex flex-col gap-1'>
              <span>{row.original.product.name}</span>
              <span className='text-xs text-muted-foreground'>{row.original.variant?.sku ?? row.original.product.sku}</span>
            </div>
          </div>
        )
      },
      { accessorKey: 'quantity_ordered', header: 'Ordered', enableSorting: false, cell: ({ row }) => `${row.original.quantity_ordered} ${row.original.product.unit ?? ''}` },
      { accessorKey: 'quantity_received', header: 'Received', enableSorting: false },
      { id: 'remaining', header: 'Remaining', enableSorting: false, cell: ({ row }) => Math.max(0, Number(row.original.quantity_ordered) - Number(row.original.quantity_received)).toFixed(3) },
      { accessorKey: 'unit_cost', header: 'Unit cost', enableSorting: false, cell: ({ row }) => money(row.original.unit_cost) },
      { accessorKey: 'line_total', header: 'Line total', enableSorting: false, cell: ({ row }) => money(row.original.line_total) }
    ],
    []
  )

  const orderItemsTable = useReactTable({
    data: selectedOrder?.items ?? [],
    columns: orderItemColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: item => String(item.id)
  })

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-col justify-between gap-4 sm:flex-row sm:items-end'>
        <div className='flex flex-col gap-1'>
          <div className='flex items-center gap-2 text-sm text-muted-foreground'><Truck /><span>Stock replenishment</span></div>
          <h1 className='text-2xl font-semibold tracking-tight' data-tour='purchasing-heading'>Purchasing</h1>
          <p className='text-sm text-muted-foreground'>Maintain supplier records, order stock, and receive goods directly into inventory.</p>
        </div>
        {tab === 'orders' ? (
          <Button disabled={!suppliers.length || !products.length || !activeLocations.length} onClick={() => {
            setOrderSupplierId('')
            setOrderLocationId(String(activeLocations.find(location => location.is_primary)?.id ?? activeLocations[0]?.id ?? ''))
            setOrderLines([blankLine()])
            setOrderDialogOpen(true)
          }}>
            <Plus data-icon='inline-start' />Create purchase order
          </Button>
        ) : (
          <Button onClick={resetSupplierDraft}><Plus data-icon='inline-start' />Add supplier</Button>
        )}
      </header>

      {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
      {tab === 'orders' && (!suppliers.length || !activeLocations.length) && !loading && (
        <Alert><AlertDescription>Add an active supplier and an active receiving location before creating a purchase order.</AlertDescription></Alert>
      )}

      <Tabs value={tab} onValueChange={setTab}>
        <TabsList data-tour='purchasing-tabs'>
          <TabsTrigger value='orders' data-tour='purchasing-orders-tab'><FileText data-icon='inline-start' />Purchase orders</TabsTrigger>
          <TabsTrigger value='suppliers' data-tour='purchasing-suppliers-tab'><Building2 data-icon='inline-start' />Suppliers</TabsTrigger>
        </TabsList>

        <TabsContent value='orders'>
          <Card data-tour='purchasing-orders'>
            <CardHeader className='gap-4 sm:flex-row sm:items-center sm:justify-between'>
              <div><CardTitle>Purchase order register</CardTitle><CardDescription>Draft, dispatch and receive supplier orders.</CardDescription></div>
              <div className='flex gap-2'>
                <Select value={statusFilter || 'all'} items={orderStatuses.map(status => ({ value: status.value || 'all', label: status.label }))} onValueChange={value => {
                  setStatusFilter(value === 'all' || !value ? '' : value as PurchaseOrderStatus)
                  setOrderPage(1)
                }}>
                  <SelectTrigger aria-label='Filter purchase orders by status' className='w-48'><SelectValue /></SelectTrigger>
                  <SelectContent><SelectGroup>{orderStatuses.map(status => <SelectItem key={status.value || 'all'} value={status.value || 'all'}>{status.label}</SelectItem>)}</SelectGroup></SelectContent>
                </Select>
                <Button aria-label='Refresh purchase orders' variant='outline' size='icon' onClick={() => setRefresh(value => value + 1)}><RefreshCw /></Button>
              </div>
            </CardHeader>
            <CardContent>
              <DataTableShell
                table={orderTable}
                loading={loading}
                rowCount={orderTotal}
                emptyState='No purchase orders match this status.'
                renderRowActions={row => (
                  <>
                    <DropdownMenuItem onClick={() => void openOrder(row.original)}>View purchase order</DropdownMenuItem>
                    {row.original.status === 'draft' && <DropdownMenuItem onClick={() => void openOrder(row.original)}>Review / send</DropdownMenuItem>}
                    {['ordered', 'partially_received'].includes(row.original.status) && <DropdownMenuItem onClick={() => void openOrder(row.original)}>Receive goods</DropdownMenuItem>}
                  </>
                )}
                pagination={{
                  pageIndex: orderPage - 1,
                  pageCount: orderLastPage,
                  pageSize: orderPerPage,
                  rowCount: orderTotal,
                  onPageChange: pageIndex => setOrderPage(pageIndex + 1),
                  onPageSizeChange: nextPageSize => {
                    setOrderPerPage(nextPageSize)
                    setOrderPage(1)
                  }
                }}
                pageSizeOptions={[10, 25, 50, 100]}
              />
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='suppliers'>
          <Card data-tour='purchasing-suppliers'>
            <CardHeader className='gap-4 sm:flex-row sm:items-center sm:justify-between'>
              <div><CardTitle>Supplier directory</CardTitle><CardDescription>Contact details, optional portal access, and supplier availability.</CardDescription></div>
              <div className='relative w-full sm:w-72'><Search className='absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground' /><Input className='pl-9' aria-label='Search suppliers' placeholder='Search suppliers' value={supplierSearchInput} onChange={event => setSupplierSearchInput(event.target.value)} /></div>
            </CardHeader>
            {!supplierLoading && suppliers.some(supplier => !supplier.email) && <Alert className='mx-6 mb-4'><AlertDescription>Suppliers need an email address before you can invite them to the optional portal. Edit a supplier record to add one.</AlertDescription></Alert>}
            <CardContent>
              <DataTableShell
                table={supplierTable}
                loading={supplierLoading}
                rowCount={supplierTotal}
                emptyState={supplierSearch ? 'No suppliers match this search.' : 'No suppliers have been added.'}
                renderRowActions={row => {
                  const supplier = row.original

                  return (
                    <>
                      <DropdownMenuItem onClick={() => editSupplier(supplier)}>Edit supplier</DropdownMenuItem>
                      {supplier.portal_account && (
                        <DropdownMenuItem disabled={portalActionSupplierId === supplier.id} onClick={() => void togglePortalAccount(supplier)}>
                          {supplier.portal_account.is_active ? 'Disable portal' : 'Enable portal'}
                        </DropdownMenuItem>
                      )}
                      <DropdownMenuItem
                        disabled={!supplier.email || portalActionSupplierId === supplier.id || supplier.portal_account?.is_active === false}
                        onClick={() => void invitePortalAccount(supplier)}
                      >
                        {supplier.portal_account ? 'Send new invite' : 'Invite to portal'}
                      </DropdownMenuItem>
                    </>
                  )
                }}
                pagination={{
                  pageIndex: supplierPage - 1,
                  pageCount: supplierLastPage,
                  pageSize: supplierPerPage,
                  rowCount: supplierTotal,
                  onPageChange: pageIndex => setSupplierPage(pageIndex + 1),
                  onPageSizeChange: nextPageSize => {
                    setSupplierPerPage(nextPageSize)
                    setSupplierPage(1)
                  }
                }}
                pageSizeOptions={[10, 25, 50, 100]}
              />
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={supplierDialogOpen} onOpenChange={setSupplierDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-xl'>
          <DialogHeader><DialogTitle>{editingSupplier ? 'Edit supplier' : 'Add supplier'}</DialogTitle><DialogDescription>Keep supplier contact and tax details accurate for purchase records.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveSupplier(event)}>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field><FieldLabel htmlFor='supplier-name'>Supplier name</FieldLabel><Input id='supplier-name' required maxLength={255} value={supplierDraft.name} onChange={event => setSupplierDraft({ ...supplierDraft, name: event.target.value })} /></Field>
              <Field><FieldLabel htmlFor='supplier-contact'>Contact person</FieldLabel><Input id='supplier-contact' maxLength={255} value={supplierDraft.contact_name} onChange={event => setSupplierDraft({ ...supplierDraft, contact_name: event.target.value })} /></Field>
              <Field><FieldLabel htmlFor='supplier-phone'>Phone</FieldLabel><Input id='supplier-phone' maxLength={32} value={supplierDraft.phone} onChange={event => setSupplierDraft({ ...supplierDraft, phone: event.target.value })} /></Field>
              <Field><FieldLabel htmlFor='supplier-email'>Email</FieldLabel><Input id='supplier-email' type='email' maxLength={255} value={supplierDraft.email} onChange={event => setSupplierDraft({ ...supplierDraft, email: event.target.value })} /></Field>
              <Field><FieldLabel htmlFor='supplier-tax-id'>Tax ID</FieldLabel><Input id='supplier-tax-id' maxLength={100} value={supplierDraft.tax_id} onChange={event => setSupplierDraft({ ...supplierDraft, tax_id: event.target.value })} /></Field>
              <Field className='sm:col-span-2'><FieldLabel htmlFor='supplier-address'>Address</FieldLabel><Textarea id='supplier-address' maxLength={2000} value={supplierDraft.address} onChange={event => setSupplierDraft({ ...supplierDraft, address: event.target.value })} /></Field>
            </FieldGroup>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setSupplierDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy}>{busy ? 'Saving…' : editingSupplier ? 'Save changes' : 'Add supplier'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={invitationDialogOpen} onOpenChange={setInvitationDialogOpen}>
        <DialogContent className='sm:max-w-xl'>
          <DialogHeader>
            <DialogTitle>Supplier portal invitation</DialogTitle>
            <DialogDescription>Share this one-time activation link with the supplier. It expires in seven days and can only be used once.</DialogDescription>
          </DialogHeader>
          {invitation && (
            <div className='flex flex-col gap-3'>
              <Field>
                <FieldLabel htmlFor='supplier-invitation-email'>Supplier email</FieldLabel>
                <Input id='supplier-invitation-email' value={invitation.email} readOnly />
              </Field>
              <Field>
                <FieldLabel htmlFor='supplier-invitation-link'>Activation link</FieldLabel>
                <Textarea
                  id='supplier-invitation-link'
                  readOnly
                  value={`/supplier/activate?email=${encodeURIComponent(invitation.email)}&token=${encodeURIComponent(invitation.invitation_token)}`}
                  className='min-h-24 break-all'
                />
              </Field>
            </div>
          )}
          <DialogFooter>
            <Button variant='outline' onClick={() => setInvitationDialogOpen(false)}>Close</Button>
            <Button onClick={() => void copyInvitationLink()}><Copy data-icon='inline-start' />Copy invitation link</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={orderDialogOpen} onOpenChange={setOrderDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
          <DialogHeader><DialogTitle>Create purchase order</DialogTitle><DialogDescription>Save as a draft, check the line costs, then mark it as sent to the supplier.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveOrder(event)}>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field><FieldLabel>Supplier</FieldLabel><Select value={orderSupplierId || 'none'} items={[{ value: 'none', label: 'Select supplier' }, ...suppliers.map(supplier => ({ value: String(supplier.id), label: supplier.name }))]} onValueChange={value => setOrderSupplierId(value && value !== 'none' ? value : '')}><SelectTrigger><SelectValue placeholder='Select supplier' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='none'>Select supplier</SelectItem>{suppliers.map(supplier => <SelectItem key={supplier.id} value={String(supplier.id)}>{supplier.name}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
              <Field><FieldLabel>Receive at</FieldLabel><Select value={orderLocationId || 'none'} items={[{ value: 'none', label: 'Select location' }, ...activeLocations.map(location => ({ value: String(location.id), label: location.name }))]} onValueChange={value => setOrderLocationId(value && value !== 'none' ? value : '')}><SelectTrigger><SelectValue placeholder='Select location' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='none'>Select location</SelectItem>{activeLocations.map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
            </FieldGroup>
            <FieldSet className='mt-5'><FieldLegend>Order lines</FieldLegend><FieldGroup className='gap-4'>
              {orderLines.map((line, index) => <OrderLineEditor
                key={index}
                line={line}
                products={products}
                onChange={next => setOrderLines(current => current.map((item, row) => row === index ? next : item))}
                onRemove={() => setOrderLines(current => current.filter((_, row) => row !== index))}
                canRemove={orderLines.length > 1}
              />)}
              <Button type='button' variant='outline' className='self-start' onClick={() => setOrderLines(current => [...current, blankLine()])}><Plus data-icon='inline-start' />Add line</Button>
            </FieldGroup></FieldSet>
            <Field className='mt-4'><FieldLabel htmlFor='purchase-notes'>Notes</FieldLabel><Textarea id='purchase-notes' maxLength={2000} value={orderNotes} onChange={event => setOrderNotes(event.target.value)} /></Field>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setOrderDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy}>{busy ? 'Creating…' : 'Create draft'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={orderDetailOpen} onOpenChange={setOrderDetailOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
          <DialogHeader><DialogTitle>{selectedOrder?.order_number ?? 'Purchase order'}</DialogTitle><DialogDescription>{selectedOrder ? `${selectedOrder.supplier?.name ?? 'Supplier'} · ${selectedOrder.location?.name ?? 'Location'} · ${orderStatusName(selectedOrder.status)}` : 'Loading order details…'}</DialogDescription></DialogHeader>
          {!selectedOrder ? <Skeleton className='h-40 w-full' /> : <>
            <div className='flex flex-wrap items-center justify-between gap-3 rounded-md border p-4'>
              <div className='flex flex-col gap-1'><span className='text-sm text-muted-foreground'>Order total</span><strong className='text-xl'>{money(selectedOrder.total)}</strong></div>
              <Badge variant={statusVariant(selectedOrder.status)}>{orderStatusName(selectedOrder.status)}</Badge>
              {selectedOrder.status === 'draft' && <Button disabled={busy} onClick={() => void sendOrder()}><Send data-icon='inline-start' />Mark sent to supplier</Button>}
            </div>
            {selectedOrder.status !== 'draft' && (
              <div className='flex flex-col gap-2 rounded-md border p-4'>
                <div className='flex flex-wrap items-center justify-between gap-2'>
                  <span className='text-sm font-medium'>Supplier update</span>
                  <Badge variant={selectedOrder.supplier_response_status === 'declined' ? 'destructive' : selectedOrder.supplier_response_status === 'accepted' || selectedOrder.supplier_response_status === 'shipped' ? 'default' : 'outline'}>
                    {supplierResponseName(selectedOrder.supplier_response_status)}
                  </Badge>
                </div>
                {selectedOrder.supplier_expected_at && <p className='text-sm text-muted-foreground'>Expected delivery: {selectedOrder.supplier_expected_at}</p>}
                {selectedOrder.supplier_tracking_reference && <p className='text-sm text-muted-foreground'>Tracking: {selectedOrder.supplier_tracking_reference}</p>}
                {selectedOrder.supplier_response_note && <p className='text-sm text-muted-foreground'>{selectedOrder.supplier_response_note}</p>}
              </div>
            )}
            <DataTableShell
              table={orderItemsTable}
              rowCount={selectedOrder.items?.length ?? 0}
              enableRowSelection={false}
              emptyState='This purchase order has no items.'
            />
            {['ordered', 'partially_received'].includes(selectedOrder.status) && (
              <form onSubmit={event => void postReceipt(event)}>
                <FieldSet><FieldLegend>Receive goods</FieldLegend><FieldGroup className='gap-3'>
                  {selectedOrder.items?.filter(item => Number(item.quantity_ordered) > Number(item.quantity_received)).map(item => <Field key={item.id}>
                    <FieldLabel htmlFor={`receive-${item.id}`}>{item.product.name} · Remaining {Math.max(0, Number(item.quantity_ordered) - Number(item.quantity_received)).toFixed(3)}</FieldLabel>
                    <Input id={`receive-${item.id}`} type='number' min='0' max={Math.max(0, Number(item.quantity_ordered) - Number(item.quantity_received))} step='0.001' value={receiveQuantities[item.id] ?? ''} onChange={event => setReceiveQuantities(current => ({ ...current, [item.id]: event.target.value }))} placeholder='Quantity received' />
                  </Field>)}
                  <Field><FieldLabel htmlFor='receipt-notes'>Receipt notes</FieldLabel><Textarea id='receipt-notes' maxLength={2000} value={receiptNotes} onChange={event => setReceiptNotes(event.target.value)} placeholder='Optional delivery or condition notes' /></Field>
                </FieldGroup></FieldSet>
                <DialogFooter className='mt-4'><Button type='submit' disabled={busy}>{busy ? 'Recording…' : 'Record goods received'}</Button></DialogFooter>
              </form>
            )}
            {Boolean(selectedOrder.receipts?.length) && <div className='flex flex-col gap-3 border-t pt-4'><h3 className='font-medium'>Receipt history</h3>{selectedOrder.receipts?.map(receipt => <div key={receipt.id} className='rounded-md border p-3'><div className='flex flex-wrap justify-between gap-2'><span className='font-medium'>{receipt.receipt_number}</span><span className='text-sm text-muted-foreground'>{new Date(receipt.received_at).toLocaleString('en-GH')}</span></div><p className='mt-1 text-sm text-muted-foreground'>{receipt.location?.name ?? selectedOrder.location?.name} · {receipt.receiver?.name ?? 'Receiver'}{receipt.notes ? ` · ${receipt.notes}` : ''}</p><div className='mt-2 flex flex-col gap-2'>{receipt.items.map(item => <span key={item.id} className='flex items-center gap-2 text-sm'><ProductImage name={item.product?.name ?? 'Product'} src={item.product?.media?.find(media => media.media_type === 'image')?.url} alt={item.product?.media?.find(media => media.media_type === 'image')?.alt_text} className='size-8 rounded' iconClassName='size-4' />{item.product?.name ?? 'Product'}: {item.quantity} received</span>)}</div></div>)}</div>}
            {selectedOrder.notes && <p className='text-sm text-muted-foreground'>Order notes: {selectedOrder.notes}</p>}
          </>}
        </DialogContent>
      </Dialog>
    </div>
  )
}

const OrderLineEditor = ({
  line,
  products,
  onChange,
  onRemove,
  canRemove,
}: {
  line: PurchaseLineDraft
  products: CatalogProduct[]
  onChange: (line: PurchaseLineDraft) => void
  onRemove: () => void
  canRemove: boolean
}) => {
  const [variantResult, setVariantResult] = useState<{ productId: string; values: ProductVariant[] }>({
    productId: '',
    values: [],
  })

  const variants = variantResult.productId === line.product_id ? variantResult.values : []

  useEffect(() => {
    let active = true

    if (!line.product_id) {
      return () => { active = false }
    }

    void getProductVariants(Number(line.product_id))
      .then(result => {
        if (active) setVariantResult({ productId: line.product_id, values: result.filter(variant => variant.is_active) })
      })
      .catch(error => toast.error(error instanceof Error ? error.message : 'Could not load product variants.'))

    return () => { active = false }
  }, [line.product_id])

  return (
    <div className='grid items-end gap-3 rounded-md border p-3 sm:grid-cols-[1.4fr_1.2fr_110px_130px_auto]'>
      <Field><FieldLabel>Product</FieldLabel><Select value={line.product_id || 'none'} items={[{ value: 'none', label: 'Select product' }, ...products.map(product => ({ value: String(product.id), label: `${product.name} · ${product.sku}` }))]} onValueChange={value => onChange({ ...line, product_id: value && value !== 'none' ? value : '', product_variant_id: '' })}><SelectTrigger><SelectValue placeholder='Select product' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='none'>Select product</SelectItem>{products.map(product => <SelectItem key={product.id} value={String(product.id)}>{product.name} · {product.sku}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
      <Field><FieldLabel>Variant</FieldLabel><Select value={line.product_variant_id || 'base'} items={[{ value: 'base', label: 'Base product' }, ...variants.map(variant => ({ value: String(variant.id), label: `${variant.sku}${variant.barcode ? ` · ${variant.barcode}` : ''}` }))]} disabled={!line.product_id} onValueChange={value => onChange({ ...line, product_variant_id: value && value !== 'base' ? value : '' })}><SelectTrigger><SelectValue placeholder='Base product' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='base'>Base product</SelectItem>{variants.map(variant => <SelectItem key={variant.id} value={String(variant.id)}>{variant.sku}{variant.barcode ? ` · ${variant.barcode}` : ''}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
      <Field><FieldLabel>Quantity</FieldLabel><Input required type='number' min='0.001' step='0.001' value={line.quantity} onChange={event => onChange({ ...line, quantity: event.target.value })} /></Field>
      <Field><FieldLabel>Unit cost (GHS)</FieldLabel><Input required type='number' min='0' step='0.01' value={line.unit_cost} onChange={event => onChange({ ...line, unit_cost: event.target.value })} /></Field>
      <Button type='button' variant='ghost' disabled={!canRemove} onClick={onRemove}>Remove</Button>
    </div>
  )
}

export default PurchasingPage
