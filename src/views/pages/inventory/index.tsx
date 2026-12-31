'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { ArrowDownUp, ClipboardCheck, Package, Plus, RefreshCw, Warehouse } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DataTableShell } from '@/components/shared/data-table-shell'
import ProductImage from '@/components/product-image'
import { Checkbox } from '@/components/ui/checkbox'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel, FieldLegend, FieldSet } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { ApiError, clearAccessToken, getAccessToken, getAuthenticatedUser } from '@/lib/retail-api'
import {
  approveInventoryTransfer,
  approveStockCount,
  cancelInventoryTransfer,
  cancelStockCount,
  createInventoryAdjustment,
  createInventoryTransfer,
  createStockCount,
  dispatchInventoryTransfer,
  getAllProducts,
  getInventoryMovements,
  getInventoryStock,
  getInventoryTransfers,
  getStockCount,
  getStockCounts,
  receiveInventoryTransfer,
  startStockCount,
  submitStockCount,
  updateStockCountItem,
  type CatalogProduct,
  type InventoryMovement,
  type InventoryStock,
  type InventoryTransfer,
  type StockCount,
} from '@/lib/catalog-inventory-api'
import { getAdminLocations, type StoreLocationRecord } from '@/lib/admin-settings-api'
import OfflineConflictsPanel from './offline-conflicts-panel'

type StockAdjustment = { row: InventoryStock; type: 'purchase' | 'adjustment' | 'return' | 'damage' | 'expiry' } | null
type CountLine = { id: number; product_id: number; product_variant_id?: number; product: { id: number; name: string; sku: string; unit: string; media?: { url: string; alt_text: string | null; media_type: string }[] }; variant?: { id: number; sku: string } | null; system_quantity: string; counted_quantity: string; difference: string; counted_at: string | null; note: string | null }

const transferLabels: Record<InventoryTransfer['status'], string> = { requested: 'Requested', approved: 'Approved', in_transit: 'In transit', received: 'Received', cancelled: 'Cancelled' }
const countLabels: Record<StockCount['status'], string> = { draft: 'Draft', counting: 'Counting', submitted: 'Awaiting approval', approved: 'Approved', cancelled: 'Cancelled' }

const badgeVariant = (status: string): 'default' | 'secondary' | 'outline' | 'destructive' =>
  ['received', 'approved'].includes(status) ? 'default' : ['in_transit', 'counting'].includes(status) ? 'secondary' : status === 'cancelled' ? 'destructive' : 'outline'

const qty = (value: string | number) => Number(value || 0).toLocaleString('en-GH', { maximumFractionDigits: 3 })

const InventoryPage = () => {
  const router = useRouter()
  const currentUserId = getAuthenticatedUser()?.id
  const [tab, setTab] = useState('stock')
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [locationId, setLocationId] = useState('')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(50)
  const [refresh, setRefresh] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [stock, setStock] = useState<InventoryStock[]>([])
  const [movements, setMovements] = useState<InventoryMovement[]>([])
  const [transfers, setTransfers] = useState<InventoryTransfer[]>([])
  const [counts, setCounts] = useState<StockCount[]>([])
  const [total, setTotal] = useState(0)
  const [lastPage, setLastPage] = useState(1)
  const [busy, setBusy] = useState(false)

  const [adjustment, setAdjustment] = useState<StockAdjustment>(null)
  const [adjustQuantity, setAdjustQuantity] = useState('')
  const [adjustNote, setAdjustNote] = useState('')

  const [transferCreate, setTransferCreate] = useState(false)
  const [fromLocation, setFromLocation] = useState('')
  const [toLocation, setToLocation] = useState('')
  const [transferNotes, setTransferNotes] = useState('')
  const [transferLines, setTransferLines] = useState([{ productId: '', quantity: '' }])
  const [selectedTransfer, setSelectedTransfer] = useState<InventoryTransfer | null>(null)
  const [transferMode, setTransferMode] = useState<'dispatch' | 'receive' | 'cancel' | null>(null)
  const [transferAmounts, setTransferAmounts] = useState<Record<number, string>>({})
  const [transferReason, setTransferReason] = useState('')
  const [finalize, setFinalize] = useState(false)

  const [countCreate, setCountCreate] = useState(false)
  const [countLocation, setCountLocation] = useState('')
  const [countNotes, setCountNotes] = useState('')
  const [countSearch, setCountSearch] = useState('')
  const [selectedProducts, setSelectedProducts] = useState<number[]>([])
  const [selectedCount, setSelectedCount] = useState<StockCount | null>(null)
  const [countDetailOpen, setCountDetailOpen] = useState(false)
  const [countLines, setCountLines] = useState<CountLine[]>([])
  const [countAmounts, setCountAmounts] = useState<Record<number, string>>({})
  const [countItemNotes, setCountItemNotes] = useState<Record<number, string>>({})
  const [countReasonOpen, setCountReasonOpen] = useState(false)
  const [countReason, setCountReason] = useState('')

  const activeLocations = useMemo(() => locations.filter(location => location.is_active), [locations])

  const matchingProducts = useMemo(() => {
    const term = countSearch.trim().toLowerCase()

    return products.filter(product => !term || `${product.name} ${product.sku} ${product.barcode ?? ''}`.toLowerCase().includes(term))
  }, [countSearch, products])

  const handleError = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) {
      clearAccessToken()
      router.replace('/pages/auth/login')

      return
    }

    toast.error(cause instanceof Error ? cause.message : 'The request could not be completed.')
  }, [router])

  useEffect(() => {
    let active = true

    const loadSetup = async () => {
      if (!getAccessToken()) {
        router.replace('/pages/auth/login')

        return
      }

      try {
        const [locationData, productData] = await Promise.all([getAdminLocations(), getAllProducts(true)])

        if (!active) return
        setLocations(locationData)
        setProducts(productData)
        const primary = locationData.find(item => item.is_primary && item.is_active) ?? locationData.find(item => item.is_active)

        if (primary) {
          setLocationId(value => value || String(primary.id))
          setCountLocation(value => value || String(primary.id))
          setFromLocation(value => value || String(primary.id))
          const other = locationData.find(item => item.is_active && item.id !== primary.id)

          if (other) setToLocation(value => value || String(other.id))
        }
      } catch (cause) {
        if (active) {
          setError(cause instanceof Error ? cause.message : 'Could not load inventory setup.')
          handleError(cause)
        }
      }
    }

    void loadSetup()

    return () => { active = false }
  }, [handleError, refresh, router])

  useEffect(() => {
    let active = true

    const load = async () => {
      if (tab === 'offline') {
        setLoading(false)

        return
      }

      setLoading(true)
      setError(null)

      try {
        const selectedLocation = locationId ? Number(locationId) : ''

        const result = tab === 'stock'
          ? await getInventoryStock(page, selectedLocation, perPage)
          : tab === 'movements'
            ? await getInventoryMovements(page, selectedLocation, perPage)
            : tab === 'transfers'
              ? await getInventoryTransfers(page, selectedLocation, perPage)
              : await getStockCounts(page, selectedLocation, perPage)

        if (!active) return
        setTotal(result.total)
        setLastPage(result.last_page)
        if (tab === 'stock') setStock(result.data as InventoryStock[])
        else if (tab === 'movements') setMovements(result.data as InventoryMovement[])
        else if (tab === 'transfers') setTransfers(result.data as InventoryTransfer[])
        else setCounts(result.data as StockCount[])
      } catch (cause) {
        if (!active) return
        setError(cause instanceof Error ? cause.message : 'Could not load inventory.')
        handleError(cause)
      } finally {
        if (active) setLoading(false)
      }
    }

    void load()

    return () => { active = false }
  }, [handleError, locationId, page, perPage, refresh, tab])

  const reload = () => setRefresh(value => value + 1)

  const perform = async (action: () => Promise<unknown>, message: string) => {
    setBusy(true)

    try {
      await action()
      toast.success(message)
      reload()

      return true
    } catch (cause) {
      handleError(cause)

      return false
    } finally { setBusy(false) }
  }

  const setTabValue = (value: string) => { setTab(value); setPage(1) }
  const pickLocation = (value: string | null) => { setLocationId(value === 'all' || !value ? '' : value); setPage(1) }

  const saveAdjustment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!adjustment) return
    const amount = Number(adjustQuantity)

    if (!amount || (['purchase', 'return'].includes(adjustment.type) && amount < 0) || (['damage', 'expiry'].includes(adjustment.type) && amount > 0)) {
      toast.error('Purchases and returns add stock; damage and expiry remove stock. General adjustment can be positive or negative.')

      return
    }

    const done = await perform(() => createInventoryAdjustment({
      product_id: adjustment.row.product_id,
      ...(adjustment.row.product_variant_id ? { product_variant_id: adjustment.row.product_variant_id } : {}),
      store_location_id: adjustment.row.store_location_id,
      quantity_change: String(amount),
      type: adjustment.type,
      note: adjustNote.trim(),
    }), 'Stock movement recorded.')

    if (done) setAdjustment(null)
  }

  const saveTransfer = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const items = transferLines.filter(line => line.productId && Number(line.quantity) > 0).map(line => ({ product_id: Number(line.productId), quantity: line.quantity }))

    if (!items.length || !fromLocation || !toLocation || fromLocation === toLocation) {
      toast.error('Choose different active locations and add at least one product.')

      return
    }

    const done = await perform(() => createInventoryTransfer({
      from_location_id: Number(fromLocation), to_location_id: Number(toLocation), notes: transferNotes.trim() || null, items,
    }), 'Transfer request created.')

    if (done) {
      setTransferCreate(false)
      setTransferLines([{ productId: '', quantity: '' }])
      setTransferNotes('')
    }
  }

  const startTransferAction = (transfer: InventoryTransfer, mode: 'dispatch' | 'receive' | 'cancel') => {
    setSelectedTransfer(transfer)
    setTransferMode(mode)
    setTransferReason('')
    setFinalize(false)
    setTransferAmounts(Object.fromEntries(transfer.items.map(item => [
      item.id,
      mode === 'dispatch' ? item.requested_quantity : String(Math.max(0, Number(item.dispatched_quantity) - Number(item.received_quantity))),
    ])))
  }

  const submitTransferAction = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedTransfer || !transferMode) return

    if (transferMode === 'cancel') {
      if (!transferReason.trim()) return
      const done = await perform(() => cancelInventoryTransfer(selectedTransfer.id, transferReason.trim()), 'Transfer cancelled.')

      if (done) { setTransferMode(null); setSelectedTransfer(null) }

      return
    }

    const items = selectedTransfer.items.map(item => ({
      inventory_transfer_item_id: item.id,
      quantity: transferAmounts[item.id] ?? '0',
    }))

    if (transferMode === 'dispatch' && items.some(item => Number(item.quantity) <= 0)) {
      toast.error('Enter a dispatched quantity greater than zero for every item.')

      return
    }

    const shortReceipt = transferMode === 'receive' && selectedTransfer.items.some(item =>
      Number(transferAmounts[item.id] ?? 0) < Number(item.dispatched_quantity) - Number(item.received_quantity)
    )

    if (finalize && shortReceipt && !transferReason.trim()) {
      toast.error('Explain the shortage before finalizing a short receipt.')

      return
    }

    const done = await perform(() => transferMode === 'dispatch'
      ? dispatchInventoryTransfer(selectedTransfer.id, items)
      : receiveInventoryTransfer(selectedTransfer.id, items.map(item => ({
          ...item,
          ...(transferReason.trim() ? { discrepancy_note: transferReason.trim() } : {}),
        })), finalize, transferReason.trim() || undefined),
    transferMode === 'dispatch' ? 'Transfer dispatched.' : 'Receipt recorded.')

    if (done) { setTransferMode(null); setSelectedTransfer(null) }
  }

  const newCount = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (!countLocation || selectedProducts.length === 0) {
      toast.error('Choose a location and at least one product for the count.')

      return
    }

    const done = await perform(() => createStockCount({
      store_location_id: Number(countLocation), notes: countNotes.trim() || null,
      items: selectedProducts.map(product_id => ({ product_id })),
    }), 'Stock count created.')

    if (done) { setCountCreate(false); setSelectedProducts([]); setCountNotes(''); setCountSearch('') }
  }

  const loadCount = async (count: StockCount) => {
    setSelectedCount(count)
    setCountLines([])
    setCountDetailOpen(true)

    try {
      const detail = await getStockCount(count.id)
      const lines = (detail.items ?? []) as CountLine[]

      setSelectedCount(detail)
      setCountLines(lines)
      setCountAmounts(Object.fromEntries(lines.map(line => [line.id, line.counted_at ? line.counted_quantity : ''])))
      setCountItemNotes(Object.fromEntries(lines.map(line => [line.id, line.note ?? ''])))
    } catch (cause) { handleError(cause) }
  }

  const refreshCountDetail = async (id: number) => {
    const detail = await getStockCount(id)
    const lines = (detail.items ?? []) as CountLine[]

    setSelectedCount(detail)
    setCountLines(lines)
    setCountAmounts(Object.fromEntries(lines.map(line => [line.id, line.counted_at ? line.counted_quantity : ''])))
    setCountItemNotes(Object.fromEntries(lines.map(line => [line.id, line.note ?? ''])))
  }

  const saveCountLines = async () => {
    if (!selectedCount || countLines.some(line => !countAmounts[line.id]?.trim())) {
      toast.error('Enter a physical count for every item.')

      return
    }

    setBusy(true)

    try {
      for (const line of countLines) {
        await updateStockCountItem(selectedCount.id, line.id, countAmounts[line.id], countItemNotes[line.id]?.trim() || null)
      }

      await refreshCountDetail(selectedCount.id)
      toast.success('Physical counts saved.')
      reload()
    } catch (cause) { handleError(cause) } finally { setBusy(false) }
  }

  const cancelCount = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedCount || !countReason.trim()) return
    const done = await perform(() => cancelStockCount(selectedCount.id, countReason.trim()), 'Stock count cancelled.')

    if (done) {
      await refreshCountDetail(selectedCount.id)
      setCountReasonOpen(false)
      setCountReason('')
    }
  }

  const stockColumns = useMemo<ColumnDef<InventoryStock>[]>(
    () => [
      {
        id: 'product',
        header: 'Product',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex items-center gap-3'>
            <ProductImage name={row.original.product.name} src={row.original.product.media?.find(media => media.media_type === 'image')?.url} alt={row.original.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' />
            <div className='flex flex-col gap-1'>
              <span className='font-medium'>{row.original.product.name}</span>
              <span className='text-xs text-muted-foreground'>{row.original.variant?.sku ?? row.original.product.sku} · {row.original.product.unit}</span>
            </div>
          </div>
        )
      },
      { id: 'location', header: 'Location', enableSorting: false, cell: ({ row }) => row.original.location.name },
      { accessorKey: 'stock', header: 'On hand', enableSorting: false, cell: ({ row }) => qty(row.original.stock) },
      { accessorKey: 'reserved_stock', header: 'Reserved', enableSorting: false, cell: ({ row }) => qty(row.original.reserved_stock) },
      {
        id: 'available',
        header: 'Available',
        enableSorting: false,
        cell: ({ row }) => {
          const available = Number(row.original.stock) - Number(row.original.reserved_stock)

          return <Badge variant={available <= 0 ? 'destructive' : 'secondary'}>{qty(available)}</Badge>
        }
      }
    ],
    []
  )

  const movementColumns = useMemo<ColumnDef<InventoryMovement>[]>(
    () => [
      { accessorKey: 'type', header: 'Movement', enableSorting: false, cell: ({ row }) => <Badge variant='outline'>{row.original.type.replaceAll('_', ' ')}</Badge> },
      {
        id: 'product',
        header: 'Product',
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
      { id: 'location', header: 'Location', enableSorting: false, cell: ({ row }) => row.original.location?.name ?? '—' },
      { accessorKey: 'quantity_change', header: 'Change', enableSorting: false, cell: ({ row }) => <span className={Number(row.original.quantity_change) < 0 ? 'text-destructive' : ''}>{Number(row.original.quantity_change) > 0 ? '+' : ''}{qty(row.original.quantity_change)}</span> },
      { accessorKey: 'running_balance', header: 'Balance after', enableSorting: false, cell: ({ row }) => qty(row.original.running_balance) },
      { id: 'reference', header: 'Reference / note', enableSorting: false, cell: ({ row }) => <div className='flex max-w-56 flex-col gap-1'><span>{row.original.reference ?? '—'}</span><span className='truncate text-xs text-muted-foreground'>{row.original.note ?? '—'}</span></div> },
      { accessorKey: 'created_at', header: 'Recorded', enableSorting: false, cell: ({ row }) => <div className='flex flex-col gap-1'><span>{new Date(row.original.created_at).toLocaleDateString('en-GH')}</span><span className='text-xs text-muted-foreground'>{row.original.user?.name ?? 'System'}</span></div> }
    ],
    []
  )

  const transferColumns = useMemo<ColumnDef<InventoryTransfer>[]>(
    () => [
      { accessorKey: 'transfer_number', header: 'Transfer', enableSorting: false, cell: ({ row }) => <div className='flex flex-col gap-1'><span className='font-medium'>{row.original.transfer_number}</span><span className='text-xs text-muted-foreground'>{new Date(row.original.created_at).toLocaleDateString('en-GH')}</span></div> },
      { id: 'route', header: 'Route', enableSorting: false, cell: ({ row }) => `${row.original.from_location?.name ?? '—'} → ${row.original.to_location?.name ?? '—'}` },
      { id: 'items', header: 'Items', enableSorting: false, cell: ({ row }) => <div className='flex flex-col gap-2'>{row.original.items.map(line => <span key={line.id} className='flex items-center gap-2 text-sm'><ProductImage name={line.product.name} src={line.product.media?.find(media => media.media_type === 'image')?.url} alt={line.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-8 rounded' iconClassName='size-4' />{line.product.name}: {qty(line.requested_quantity)}</span>)}</div> },
      { id: 'creator', header: 'Requested by', enableSorting: false, cell: ({ row }) => row.original.creator?.name ?? '—' },
      { accessorKey: 'status', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={badgeVariant(row.original.status)}>{transferLabels[row.original.status]}</Badge> }
    ],
    []
  )

  const countColumns = useMemo<ColumnDef<StockCount>[]>(
    () => [
      { accessorKey: 'count_number', header: 'Count', enableSorting: false, cell: ({ row }) => <span className='font-medium'>{row.original.count_number}</span> },
      { id: 'location', header: 'Location', enableSorting: false, cell: ({ row }) => row.original.location?.name ?? '—' },
      { accessorKey: 'items_count', header: 'Items', enableSorting: false, cell: ({ row }) => row.original.items_count ?? '—' },
      { id: 'creator', header: 'Started by', enableSorting: false, cell: ({ row }) => row.original.creator?.name ?? '—' },
      { id: 'approver', header: 'Approver', enableSorting: false, cell: ({ row }) => row.original.approver?.name ?? '—' },
      { accessorKey: 'status', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={badgeVariant(row.original.status)}>{countLabels[row.original.status]}</Badge> }
    ],
    []
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const stockTable = useReactTable({ data: stock, columns: stockColumns, getCoreRowModel: getCoreRowModel(), getRowId: row => String(row.id), manualPagination: true, pageCount: lastPage })

  const movementTable = useReactTable({ data: movements, columns: movementColumns, getCoreRowModel: getCoreRowModel(), getRowId: row => String(row.id), manualPagination: true, pageCount: lastPage })

  const transferTable = useReactTable({ data: transfers, columns: transferColumns, getCoreRowModel: getCoreRowModel(), getRowId: row => String(row.id), manualPagination: true, pageCount: lastPage })

  const countTable = useReactTable({ data: counts, columns: countColumns, getCoreRowModel: getCoreRowModel(), getRowId: row => String(row.id), manualPagination: true, pageCount: lastPage })

  const countEntryColumns = useMemo<ColumnDef<CountLine>[]>(
    () => [
      {
        id: 'product',
        header: 'Product',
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
      { accessorKey: 'system_quantity', header: 'System', enableSorting: false, cell: ({ row }) => `${qty(row.original.system_quantity)} ${row.original.product.unit}` },
      {
        id: 'physical_count',
        header: 'Physical count',
        enableSorting: false,
        cell: ({ row }) => <Input className='min-w-28' type='number' min='0' step='0.001' value={countAmounts[row.original.id] ?? ''} onChange={event => setCountAmounts(current => ({ ...current, [row.original.id]: event.target.value }))} />
      },
      {
        id: 'variance_note',
        header: 'Variance note',
        enableSorting: false,
        cell: ({ row }) => <Input className='min-w-36' value={countItemNotes[row.original.id] ?? ''} onChange={event => setCountItemNotes(current => ({ ...current, [row.original.id]: event.target.value }))} placeholder='Optional' />
      }
    ],
    [countAmounts, countItemNotes]
  )

  const countReviewColumns = useMemo<ColumnDef<CountLine>[]>(
    () => [
      {
        id: 'product',
        header: 'Product',
        enableSorting: false,
        cell: ({ row }) => <div className='flex items-center gap-3'><ProductImage name={row.original.product.name} src={row.original.product.media?.find(media => media.media_type === 'image')?.url} alt={row.original.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' />{row.original.product.name}</div>
      },
      { accessorKey: 'system_quantity', header: 'System', enableSorting: false, cell: ({ row }) => qty(row.original.system_quantity) },
      { accessorKey: 'counted_quantity', header: 'Counted', enableSorting: false, cell: ({ row }) => qty(row.original.counted_quantity) },
      { accessorKey: 'difference', header: 'Variance', enableSorting: false, cell: ({ row }) => `${Number(row.original.difference) > 0 ? '+' : ''}${qty(row.original.difference)}` },
      { accessorKey: 'note', header: 'Note', enableSorting: false, cell: ({ row }) => row.original.note || '—' }
    ],
    []
  )

  const countFinalColumns = useMemo<ColumnDef<CountLine>[]>(
    () => countReviewColumns.slice(0, 4),
    [countReviewColumns]
  )


  const countEntryTable = useReactTable({ data: countLines, columns: countEntryColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: line => String(line.id) })

  const countReviewTable = useReactTable({ data: countLines, columns: countReviewColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: line => String(line.id) })

  const countFinalTable = useReactTable({ data: countLines, columns: countFinalColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: line => String(line.id) })

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-col justify-between gap-4 sm:flex-row sm:items-end'>
        <div className='flex flex-col gap-1'><div className='flex items-center gap-2 text-sm text-muted-foreground'><Warehouse /><span>Stock control</span></div><h1 className='text-2xl font-semibold tracking-tight' data-tour='inventory-heading'>Inventory</h1><p className='text-sm text-muted-foreground'>Track balances, explain movements, and control inter-location transfers and counts.</p></div>
        <div className='flex gap-2'>
          {tab === 'transfers' && <Button disabled={activeLocations.length < 2} onClick={() => setTransferCreate(true)}><Plus data-icon='inline-start' />Request transfer</Button>}
          {tab === 'counts' && <Button disabled={!activeLocations.length || !products.length} onClick={() => setCountCreate(true)}><Plus data-icon='inline-start' />Start stock count</Button>}
          <Button variant='outline' size='icon' aria-label='Refresh inventory' onClick={reload}><RefreshCw /></Button>
        </div>
      </header>
      {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
      {!activeLocations.length && <Alert><AlertDescription>Add an active store or warehouse location in Settings to use inventory controls.</AlertDescription></Alert>}
      <Tabs value={tab} onValueChange={setTabValue}>
        <div className='flex flex-col justify-between gap-3 md:flex-row md:items-center'>
          <TabsList data-tour='inventory-tabs'><TabsTrigger value='stock' data-tour='inventory-stock-tab'><Package data-icon='inline-start' />Stock on hand</TabsTrigger><TabsTrigger value='movements'><ArrowDownUp data-icon='inline-start' />Movements</TabsTrigger><TabsTrigger value='transfers' data-tour='inventory-transfers-tab'><Warehouse data-icon='inline-start' />Transfers</TabsTrigger><TabsTrigger value='counts' data-tour='inventory-counts-tab'><ClipboardCheck data-icon='inline-start' />Stock counts</TabsTrigger><TabsTrigger value='offline'>Offline conflicts</TabsTrigger></TabsList>
          {tab !== 'offline' && <Select value={locationId || 'all'} onValueChange={pickLocation}><SelectTrigger className='w-full md:w-64' aria-label='Filter by location'><SelectValue placeholder='All locations' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='all'>All locations</SelectItem>{activeLocations.map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select>}
        </div>

        <TabsContent value='stock'><div data-tour='inventory-stock'><DataCard title='Stock on hand' description='Balances by location include reserved stock and product variants.'>
          <DataTableShell
            table={stockTable}
            loading={loading}
            rowCount={total}
            emptyState={activeLocations.length
              ? 'No stock balances yet. Add opening stock to a product or record a purchase to start tracking quantities.'
              : 'No active store location yet. You can upload products first; add a primary location in Settings before recording stock.'}
            renderRowActions={row => (
              <DropdownMenuItem onClick={() => { setAdjustment({ row: row.original, type: 'adjustment' }); setAdjustQuantity(''); setAdjustNote('') }}>
                Adjust stock
              </DropdownMenuItem>
            )}
            pagination={{
              pageIndex: page - 1,
              pageCount: lastPage,
              pageSize: perPage,
              rowCount: total,
              onPageChange: pageIndex => setPage(pageIndex + 1),
              onPageSizeChange: nextPageSize => {
                setPerPage(nextPageSize)
                setPage(1)
              }
            }}
            pageSizeOptions={[10, 25, 50, 100]}
          />
        </DataCard></div></TabsContent>

        <TabsContent value='movements'><DataCard title='Inventory movement ledger' description='Posted adjustments, sales, returns and transfers with references.'>
          <DataTableShell
            table={movementTable}
            loading={loading}
            rowCount={total}
            emptyState='No inventory movements recorded yet.'
            pagination={{
              pageIndex: page - 1,
              pageCount: lastPage,
              pageSize: perPage,
              rowCount: total,
              onPageChange: pageIndex => setPage(pageIndex + 1),
              onPageSizeChange: nextPageSize => {
                setPerPage(nextPageSize)
                setPage(1)
              }
            }}
            pageSizeOptions={[10, 25, 50, 100]}
          />
        </DataCard></TabsContent>

        <TabsContent value='transfers'><div data-tour='inventory-transfers'><DataCard title='Location transfers' description='Approve to reserve stock, then record dispatch and receipt quantities.'>
          <DataTableShell
            table={transferTable}
            loading={loading}
            rowCount={total}
            emptyState='No transfers found. Create a request to move stock.'
            renderRowActions={row => {
              const item = row.original

              return (
                <>
                  {item.status === 'requested' && <DropdownMenuItem disabled={busy} onClick={() => void perform(() => approveInventoryTransfer(item.id), 'Transfer approved and stock reserved.')}>Approve transfer</DropdownMenuItem>}
                  {item.status === 'approved' && <DropdownMenuItem onClick={() => startTransferAction(item, 'dispatch')}>Dispatch transfer</DropdownMenuItem>}
                  {item.status === 'in_transit' && <DropdownMenuItem onClick={() => startTransferAction(item, 'receive')}>Receive transfer</DropdownMenuItem>}
                  {['requested', 'approved'].includes(item.status) && <DropdownMenuItem onClick={() => startTransferAction(item, 'cancel')}>Cancel transfer</DropdownMenuItem>}
                </>
              )
            }}
            pagination={{
              pageIndex: page - 1,
              pageCount: lastPage,
              pageSize: perPage,
              rowCount: total,
              onPageChange: pageIndex => setPage(pageIndex + 1),
              onPageSizeChange: nextPageSize => {
                setPerPage(nextPageSize)
                setPage(1)
              }
            }}
            pageSizeOptions={[10, 25, 50, 100]}
          />
        </DataCard></div></TabsContent>

        <TabsContent value='counts'><div data-tour='inventory-counts'><DataCard title='Stock counts' description='Record a physical count, submit differences and require a second authorized user to approve.'>
          <DataTableShell
            table={countTable}
            loading={loading}
            rowCount={total}
            emptyState='No stock counts yet.'
            renderRowActions={row => <DropdownMenuItem onClick={() => void loadCount(row.original)}>Open count</DropdownMenuItem>}
            pagination={{
              pageIndex: page - 1,
              pageCount: lastPage,
              pageSize: perPage,
              rowCount: total,
              onPageChange: pageIndex => setPage(pageIndex + 1),
              onPageSizeChange: nextPageSize => {
                setPerPage(nextPageSize)
                setPage(1)
              }
            }}
            pageSizeOptions={[10, 25, 50, 100]}
          />
        </DataCard></div></TabsContent>

        <TabsContent value='offline'>
          <OfflineConflictsPanel onError={handleError} />
        </TabsContent>
      </Tabs>

      <Dialog open={Boolean(adjustment)} onOpenChange={open => { if (!open) setAdjustment(null) }}><DialogContent className='sm:max-w-lg'><DialogHeader><DialogTitle>Record stock movement</DialogTitle><DialogDescription>{adjustment ? `${adjustment.row.product.name} · ${adjustment.row.location.name}` : ''}</DialogDescription></DialogHeader>
        <form onSubmit={event => void saveAdjustment(event)}><FieldGroup>
          <Field><FieldLabel>Movement type</FieldLabel><Select value={adjustment?.type ?? 'adjustment'} onValueChange={value => { if (adjustment && value) setAdjustment({ ...adjustment, type: value as NonNullable<StockAdjustment>['type'] }) }}><SelectTrigger><SelectValue /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='purchase'>Purchase / received stock</SelectItem><SelectItem value='return'>Customer return</SelectItem><SelectItem value='adjustment'>General adjustment</SelectItem><SelectItem value='damage'>Damaged stock</SelectItem><SelectItem value='expiry'>Expired stock</SelectItem></SelectGroup></SelectContent></Select></Field>
          <Field><FieldLabel htmlFor='adjust-quantity'>Quantity change</FieldLabel><Input id='adjust-quantity' type='number' step='0.001' required value={adjustQuantity} onChange={event => setAdjustQuantity(event.target.value)} placeholder={['damage', 'expiry'].includes(adjustment?.type ?? '') ? '-1' : '1'} /><FieldDescription>Purchases/returns add stock. Damage/expiry remove stock. General adjustments allow either.</FieldDescription></Field>
          <Field><FieldLabel htmlFor='adjust-note'>Reason / reference</FieldLabel><Textarea id='adjust-note' required value={adjustNote} onChange={event => setAdjustNote(event.target.value)} /></Field>
        </FieldGroup><DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setAdjustment(null)}>Cancel</Button><Button type='submit' disabled={busy}>{busy ? 'Saving…' : 'Post movement'}</Button></DialogFooter></form>
      </DialogContent></Dialog>

      <Dialog open={transferCreate} onOpenChange={setTransferCreate}><DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'><DialogHeader><DialogTitle>Request stock transfer</DialogTitle><DialogDescription>Approval reserves stock at source. Dispatch and receiving quantities are recorded separately.</DialogDescription></DialogHeader>
        <form onSubmit={event => void saveTransfer(event)}><FieldGroup className='grid gap-4 sm:grid-cols-2'>
          <Field><FieldLabel>From location</FieldLabel><LocationSelect value={fromLocation} locations={activeLocations} onChange={setFromLocation} /></Field>
          <Field><FieldLabel>To location</FieldLabel><LocationSelect value={toLocation} locations={activeLocations.filter(location => String(location.id) !== fromLocation)} onChange={setToLocation} /></Field>
        </FieldGroup><FieldSet className='mt-5'><FieldLegend>Items</FieldLegend><FieldGroup className='gap-3'>
          {transferLines.map((line, index) => <div key={index} className='grid gap-3 sm:grid-cols-[1fr_150px_auto]'><Field><FieldLabel>Product</FieldLabel><ProductSelect value={line.productId} products={products} onChange={productId => setTransferLines(current => current.map((item, row) => row === index ? { ...item, productId } : item))} /></Field><Field><FieldLabel>Quantity</FieldLabel><Input type='number' min='0.001' step='0.001' required value={line.quantity} onChange={event => setTransferLines(current => current.map((item, row) => row === index ? { ...item, quantity: event.target.value } : item))} /></Field><Button type='button' variant='ghost' className='self-end' disabled={transferLines.length < 2} onClick={() => setTransferLines(current => current.filter((_, row) => row !== index))}>Remove</Button></div>)}
          <Button type='button' variant='outline' className='self-start' onClick={() => setTransferLines(current => [...current, { productId: '', quantity: '' }])}><Plus data-icon='inline-start' />Add item</Button>
        </FieldGroup></FieldSet><Field className='mt-4'><FieldLabel htmlFor='transfer-note'>Transfer notes</FieldLabel><Textarea id='transfer-note' value={transferNotes} onChange={event => setTransferNotes(event.target.value)} /></Field>
          <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setTransferCreate(false)}>Cancel</Button><Button type='submit' disabled={busy}>Create request</Button></DialogFooter>
        </form>
      </DialogContent></Dialog>

      <Dialog open={Boolean(transferMode)} onOpenChange={open => { if (!open) { setTransferMode(null); setSelectedTransfer(null) } }}><DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-xl'>
        <DialogHeader><DialogTitle>{transferMode === 'dispatch' ? 'Dispatch transfer' : transferMode === 'receive' ? 'Receive transfer' : 'Cancel transfer'}</DialogTitle><DialogDescription>{selectedTransfer?.transfer_number} · {transferMode === 'dispatch' ? 'Provide a quantity for every item.' : transferMode === 'receive' ? 'Short receipts need an explanation before finalization.' : 'Reserved stock will be released if already approved.'}</DialogDescription></DialogHeader>
        <form onSubmit={event => void submitTransferAction(event)}>
          {transferMode === 'cancel' ? <Field><FieldLabel htmlFor='transfer-cancel-reason'>Cancellation reason</FieldLabel><Textarea id='transfer-cancel-reason' required value={transferReason} onChange={event => setTransferReason(event.target.value)} /></Field> :
            <FieldGroup className='gap-4'>{selectedTransfer?.items.map(item => <Field key={item.id}><FieldLabel htmlFor={`transfer-${item.id}`}><span className='flex items-center gap-2'><ProductImage name={item.product.name} src={item.product.media?.find(media => media.media_type === 'image')?.url} alt={item.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-9 rounded' iconClassName='size-5' /><span>{item.product.name} · {item.variant?.sku ?? item.product.sku}<span className='block font-normal text-muted-foreground'>{transferMode === 'dispatch' ? `Requested ${qty(item.requested_quantity)}` : `Remaining ${qty(Number(item.dispatched_quantity) - Number(item.received_quantity))}`}</span></span></span></FieldLabel><Input id={`transfer-${item.id}`} type='number' min='0' step='0.001' required value={transferAmounts[item.id] ?? ''} onChange={event => setTransferAmounts(current => ({ ...current, [item.id]: event.target.value }))} /></Field>)}
              {transferMode === 'receive' && <><Field><FieldLabel htmlFor='transfer-reason'>Discrepancy explanation</FieldLabel><Textarea id='transfer-reason' value={transferReason} onChange={event => setTransferReason(event.target.value)} /></Field><label className='flex items-center gap-2 text-sm'><Checkbox checked={finalize} onCheckedChange={checked => setFinalize(checked === true)} />Finalize, including any remaining shortage</label></>}
            </FieldGroup>}
          <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setTransferMode(null)}>Cancel</Button><Button type='submit' disabled={busy}>{transferMode === 'dispatch' ? 'Confirm dispatch' : transferMode === 'receive' ? 'Record receipt' : 'Cancel transfer'}</Button></DialogFooter>
        </form>
      </DialogContent></Dialog>

      <Dialog open={countCreate} onOpenChange={setCountCreate}><DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'><DialogHeader><DialogTitle>Create stock count</DialogTitle><DialogDescription>Select the location and products to physically count.</DialogDescription></DialogHeader>
        <form onSubmit={event => void newCount(event)}><FieldGroup className='grid gap-4 sm:grid-cols-2'><Field><FieldLabel>Location</FieldLabel><LocationSelect value={countLocation} locations={activeLocations} onChange={setCountLocation} /></Field><Field><FieldLabel htmlFor='count-notes'>Notes</FieldLabel><Input id='count-notes' value={countNotes} onChange={event => setCountNotes(event.target.value)} placeholder='Optional' /></Field></FieldGroup>
          <FieldSet className='mt-5'><FieldLegend>Products · {selectedProducts.length} selected</FieldLegend><Input placeholder='Search products' value={countSearch} onChange={event => setCountSearch(event.target.value)} /><div className='max-h-64 overflow-y-auto rounded-md border'>{matchingProducts.map(product => <label key={product.id} className='flex items-center gap-3 border-b p-3 last:border-b-0'><Checkbox checked={selectedProducts.includes(product.id)} onCheckedChange={checked => setSelectedProducts(current => checked === true ? [...current, product.id] : current.filter(id => id !== product.id))} /><ProductImage name={product.name} src={product.media?.find(media => media.media_type === 'image')?.url} alt={product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' /><span className='flex flex-1 flex-col gap-0.5 text-sm'><span>{product.name}</span><span className='text-xs text-muted-foreground'>{product.sku} · Current total {qty(product.stock)} {product.unit}</span></span></label>)}</div></FieldSet>
          <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setCountCreate(false)}>Cancel</Button><Button type='submit' disabled={busy}>Create count</Button></DialogFooter>
        </form>
      </DialogContent></Dialog>

      <Dialog open={countDetailOpen} onOpenChange={setCountDetailOpen}><DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
        <DialogHeader><DialogTitle>{selectedCount?.count_number ?? 'Stock count'}</DialogTitle><DialogDescription>{selectedCount ? `${selectedCount.location?.name ?? 'Location'} · ${countLabels[selectedCount.status]} · Started by ${selectedCount.creator?.name ?? '—'}` : 'Loading count details…'}</DialogDescription></DialogHeader>
        {!selectedCount ? <Skeleton className='h-32 w-full' /> : <>
          {selectedCount.status === 'draft' && <div className='flex justify-end'><Button disabled={busy} onClick={() => void perform(async () => { await startStockCount(selectedCount.id); await refreshCountDetail(selectedCount.id) }, 'Physical count started.')}>Start physical count</Button></div>}
          {selectedCount.status === 'counting' && <>
            <Alert><AlertDescription>Enter the physical quantity observed for every item. The system quantity is shown for reference only.</AlertDescription></Alert>
            <DataTableShell table={countEntryTable} rowCount={countLines.length} enableRowSelection={false} emptyState='No count items are available.' pageSizeOptions={[10, 25, 50]} />
            <div className='flex flex-wrap justify-between gap-2'><Button variant='outline' disabled={busy} onClick={() => void saveCountLines()}>Save physical counts</Button><Button disabled={busy || countLines.some(line => !line.counted_at)} onClick={() => void perform(async () => { await submitStockCount(selectedCount.id); await refreshCountDetail(selectedCount.id) }, 'Count submitted for independent approval.')}>Submit for approval</Button></div>
          </>}
          {selectedCount.status === 'submitted' && <>
            <DataTableShell table={countReviewTable} rowCount={countLines.length} enableRowSelection={false} emptyState='No count items are available.' pageSizeOptions={[10, 25, 50]} />
            {selectedCount.creator?.id === currentUserId ? <Alert><AlertDescription>A different authorized user must approve a count you created.</AlertDescription></Alert> : <div className='flex justify-end'><Button disabled={busy} onClick={() => void perform(async () => { await approveStockCount(selectedCount.id); await refreshCountDetail(selectedCount.id) }, 'Stock count approved; variances posted.')}>Approve count</Button></div>}
          </>}
          {['approved', 'cancelled'].includes(selectedCount.status) && <DataTableShell table={countFinalTable} rowCount={countLines.length} enableRowSelection={false} emptyState='No count items are available.' pageSizeOptions={[10, 25, 50]} />}
          {['draft', 'counting', 'submitted'].includes(selectedCount.status) && <div className='flex justify-end border-t pt-4'><Button variant='ghost' onClick={() => { setCountReason(''); setCountReasonOpen(true) }}>Cancel count</Button></div>}
        </>}
      </DialogContent></Dialog>

      <Dialog open={countReasonOpen} onOpenChange={setCountReasonOpen}><DialogContent className='sm:max-w-lg'><DialogHeader><DialogTitle>Cancel stock count</DialogTitle><DialogDescription>Cancelled counts remain in the audit history.</DialogDescription></DialogHeader>      <form onSubmit={event => void cancelCount(event)}><Field><FieldLabel htmlFor='count-cancel-reason'>Reason</FieldLabel><Textarea id='count-cancel-reason' required value={countReason} onChange={event => setCountReason(event.target.value)} /></Field><DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setCountReasonOpen(false)}>Keep count</Button><Button type='submit' variant='destructive' disabled={busy}>Cancel count</Button></DialogFooter></form></DialogContent></Dialog>
    </div>
  )
}

const DataCard = ({ title, description, children }: { title: string; description: string; children: ReactNode }) => <Card><CardHeader><CardTitle>{title}</CardTitle><CardDescription>{description}</CardDescription></CardHeader><CardContent><div className='overflow-x-auto'>{children}</div></CardContent></Card>
const LocationSelect = ({ value, locations, onChange }: { value: string; locations: StoreLocationRecord[]; onChange: (value: string) => void }) => <Select value={value || 'none'} onValueChange={next => onChange(next && next !== 'none' ? next : '')}><SelectTrigger><SelectValue placeholder='Select location' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='none'>Select location</SelectItem>{locations.map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select>
const ProductSelect = ({ value, products, onChange }: { value: string; products: CatalogProduct[]; onChange: (value: string) => void }) => <Select value={value || 'none'} onValueChange={next => onChange(next && next !== 'none' ? next : '')}><SelectTrigger><SelectValue placeholder='Select product' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='none'>Select product</SelectItem>{products.map(product => <SelectItem key={product.id} value={String(product.id)}>{product.name} · {product.sku}</SelectItem>)}</SelectGroup></SelectContent></Select>

export default InventoryPage
