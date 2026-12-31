'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import { useRouter } from 'next/navigation'
import { Building2, Check, ClipboardList, Clock3, LogOut, PackageCheck, RefreshCw, Truck } from 'lucide-react'
import { toast } from 'sonner'
import { getCoreRowModel, getPaginationRowModel, getSortedRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table'

import ProductImage from '@/components/product-image'
import CurrencyAmount from '@/components/shared/currency-amount'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { Toaster } from '@/components/ui/sonner'
import {
  clearSupplierPortalSession,
  getSupplierPortalAccount,
  getSupplierPortalOrders,
  getSupplierPortalSupplies,
  respondToSupplierOrder,
  signOutSupplierPortal,
  SupplierPortalApiError,
  updateSupplierOrderShipment,
  updateSupplierSupply,
  type SupplierPortalAccount,
  type SupplierPortalOrder,
  type SupplierPortalSupply,
} from '@/lib/supplier-portal-api'

const responseLabels: Record<SupplierPortalOrder['supplier_response_status'], string> = {
  pending: 'Awaiting response',
  accepted: 'Accepted',
  declined: 'Declined',
  shipped: 'Shipped',
}

const responseVariant = (status: SupplierPortalOrder['supplier_response_status']): 'default' | 'secondary' | 'outline' | 'destructive' =>
  status === 'declined' ? 'destructive' : status === 'accepted' || status === 'shipped' ? 'default' : 'outline'

const orderStatusLabels: Record<SupplierPortalOrder['status'], string> = {
  draft: 'Draft',
  ordered: 'Sent',
  partially_received: 'Partially received',
  received: 'Received',
  cancelled: 'Cancelled',
}

const currency = (value: string | number, code: string) => <CurrencyAmount amount={value} currency={code} />

const SupplierPortalDashboard = () => {
  const router = useRouter()
  const [account, setAccount] = useState<SupplierPortalAccount | null>(null)
  const [orders, setOrders] = useState<SupplierPortalOrder[]>([])
  const [supplies, setSupplies] = useState<SupplierPortalSupply[]>([])
  const [selectedOrder, setSelectedOrder] = useState<SupplierPortalOrder | null>(null)
  const [detailOpen, setDetailOpen] = useState(false)
  const [expectedAt, setExpectedAt] = useState('')
  const [note, setNote] = useState('')
  const [trackingReference, setTrackingReference] = useState('')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [refresh, setRefresh] = useState(0)

  const load = useCallback(async () => {
    if (!window.sessionStorage.getItem('retailpro.supplier-portal-token')) {
      router.replace('/supplier/login')
      setLoading(false)

      return
    }

    try {
      const [accountData, orderData, supplyData] = await Promise.all([
        getSupplierPortalAccount(),
        getSupplierPortalOrders(),
        getSupplierPortalSupplies(),
      ])

      setAccount(accountData)
      setOrders(orderData)
      setSupplies(supplyData)
    } catch (cause) {
      if (cause instanceof SupplierPortalApiError && cause.status === 401) {
        clearSupplierPortalSession()
        router.replace('/supplier/login')

        return
      }

      toast.error(cause instanceof Error ? cause.message : 'Supplier information could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [router])

  useEffect(() => {
    // The portal loads its authenticated snapshot after mount and redirects when the session is missing.
    void load()
  }, [load, refresh])

  const activeOrders = useMemo(() => orders.filter(order => ['ordered', 'partially_received'].includes(order.status)), [orders])
  const pendingOrders = useMemo(() => activeOrders.filter(order => order.supplier_response_status === 'pending'), [activeOrders])

  const openOrder = useCallback((order: SupplierPortalOrder) => {
    setSelectedOrder(order)
    setExpectedAt(order.supplier_expected_at ?? '')
    setNote(order.supplier_response_note ?? '')
    setTrackingReference(order.supplier_tracking_reference ?? '')
    setDetailOpen(true)
  }, [])

  const replaceOrder = (order: SupplierPortalOrder) => {
    setOrders(current => current.map(item => item.id === order.id ? order : item))
    setSelectedOrder(order)
  }

  const submitResponse = async (response: 'accepted' | 'declined') => {
    if (!selectedOrder) return
    setBusy(true)

    try {
      const updated = await respondToSupplierOrder(selectedOrder.id, response, expectedAt, note)

      replaceOrder(updated)
      toast.success(response === 'accepted' ? 'Purchase order accepted.' : 'Purchase order declined.')
      setRefresh(value => value + 1)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'The response could not be saved.')
    } finally {
      setBusy(false)
    }
  }

  const submitShipment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedOrder) return
    setBusy(true)

    try {
      const updated = await updateSupplierOrderShipment(selectedOrder.id, trackingReference, expectedAt, note)

      replaceOrder(updated)
      toast.success('Shipment update sent to the store.')
      setRefresh(value => value + 1)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'The shipment update could not be saved.')
    } finally {
      setBusy(false)
    }
  }

  const handleSignOut = async () => {
    try {
      await signOutSupplierPortal()
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not sign out cleanly.')
    } finally {
      router.replace('/supplier/login')
    }
  }

  const saveSupply = async (supply: SupplierPortalSupply, leadTimeDays: number | null, supplierSku: string, unitCost: string) => {
    try {
      const updated = await updateSupplierSupply(supply.id, supply.is_active, leadTimeDays, supplierSku, unitCost)

      setSupplies(current => current.map(item => item.id === supply.id ? updated : item))
      toast.success('Supply details updated.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Supply details could not be updated.')
    }
  }

  const toggleAvailability = async (supply: SupplierPortalSupply) => {
    try {
      const updated = await updateSupplierSupply(
        supply.id,
        !supply.is_active,
        supply.lead_time_days,
        supply.supplier_sku ?? '',
        supply.unit_cost
      )

      setSupplies(current => current.map(item => item.id === supply.id ? updated : item))
      toast.success(updated.is_active ? 'Item marked available.' : 'Item marked unavailable.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Availability could not be updated.')
    }
  }

  const orderColumns = useMemo<ColumnDef<SupplierPortalOrder>[]>(() => [
    {
      accessorKey: 'order_number',
      header: 'Order',
      cell: ({ row }) => (
        <div className='flex flex-col gap-1'>
          <span className='font-medium'>{row.original.order_number}</span>
          <span className='text-xs text-muted-foreground'>
            {row.original.ordered_at ? new Date(row.original.ordered_at).toLocaleDateString('en-GH') : 'Not sent'}
          </span>
        </div>
      )
    },
    {
      id: 'items',
      header: 'Items',
      accessorFn: order => order.items.length,
      cell: ({ row }) => `${row.original.items.length} item${row.original.items.length === 1 ? '' : 's'}`
    },
    {
      accessorKey: 'status',
      header: 'Order status',
      cell: ({ row }) => <Badge variant='outline'>{orderStatusLabels[row.original.status]}</Badge>
    },
    {
      accessorKey: 'supplier_response_status',
      header: 'Your update',
      cell: ({ row }) => (
        <Badge variant={responseVariant(row.original.supplier_response_status)}>
          {responseLabels[row.original.supplier_response_status]}
        </Badge>
      )
    },
    {
      accessorKey: 'supplier_expected_at',
      header: 'Expected delivery',
      cell: ({ row }) => row.original.supplier_expected_at ?? '—'
    },
    {
      accessorKey: 'total',
      header: 'Total',
      cell: ({ row }) => currency(row.original.total, row.original.currency)
    },
    {
      id: 'actions',
      header: '',
      enableHiding: false,
      cell: ({ row }) => (
        <Button size='sm' variant='outline' onClick={() => openOrder(row.original)}>Review</Button>
      )
    }
  ], [openOrder])

  const orderTable = useReactTable({
    data: orders,
    columns: orderColumns,
    getRowId: order => String(order.id),
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    initialState: { pagination: { pageSize: 10 } }
  })

  const detailColumns = useMemo<ColumnDef<SupplierPortalOrder['items'][number]>[]>(() => [
    {
      id: 'product',
      header: 'Product',
      cell: ({ row }) => (
        <div className='flex items-center gap-2'>
          <ProductImage
            name={row.original.product.name}
            src={row.original.product.media?.find(media => media.media_type === 'image')?.url}
            alt={row.original.product.media?.find(media => media.media_type === 'image')?.alt_text}
            className='size-9 rounded'
            iconClassName='size-4'
          />
          {row.original.product.name}
        </div>
      )
    },
    {
      id: 'sku',
      header: 'SKU',
      accessorFn: item => item.variant?.sku ?? item.product.sku
    },
    {
      accessorKey: 'quantity_ordered',
      header: 'Ordered',
      cell: ({ row }) => `${row.original.quantity_ordered} ${row.original.product.unit}`
    },
    {
      accessorKey: 'quantity_received',
      header: 'Received'
    },
    {
      accessorKey: 'unit_cost',
      header: 'Unit cost',
      cell: ({ row }) => currency(row.original.unit_cost, selectedOrder?.currency ?? 'GHS')
    },
    {
      accessorKey: 'line_total',
      header: 'Amount',
      cell: ({ row }) => currency(row.original.line_total, selectedOrder?.currency ?? 'GHS')
    }
  ], [selectedOrder?.currency])

  const detailTable = useReactTable({
    data: selectedOrder?.items ?? [],
    columns: detailColumns,
    getRowId: item => String(item.id),
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    initialState: { pagination: { pageSize: 10 } }
  })

  if (loading) {
    return <main className='mx-auto flex min-h-screen w-full max-w-6xl flex-col gap-5 px-4 py-8'><Skeleton className='h-20' /><div className='grid gap-4 md:grid-cols-3'><Skeleton className='h-28' /><Skeleton className='h-28' /><Skeleton className='h-28' /></div><Skeleton className='h-96' /></main>
  }

  return (
    <main className='mx-auto flex min-h-screen w-full max-w-6xl flex-col gap-6 px-4 py-8'>
      <Toaster />
      <header className='flex flex-wrap items-center justify-between gap-4 border-b pb-5'>
        <div className='flex items-center gap-3'>
          <span className='grid size-11 place-items-center rounded-xl bg-primary/10 text-primary'><Building2 /></span>
          <div>
            <p className='text-xs font-medium uppercase tracking-[0.16em] text-muted-foreground'>Supplier portal</p>
            <h1 className='text-2xl font-semibold'>{account?.supplier.name ?? 'Your account'}</h1>
            <p className='text-sm text-muted-foreground'>{account?.name} · {account?.email}</p>
          </div>
        </div>
        <div className='flex gap-2'>
          <Button variant='outline' onClick={() => setRefresh(value => value + 1)}><RefreshCw data-icon='inline-start' />Refresh</Button>
          <Button variant='ghost' onClick={() => void handleSignOut()}><LogOut data-icon='inline-start' />Sign out</Button>
        </div>
      </header>

      <section className='grid gap-4 sm:grid-cols-3'>
        <Card><CardContent className='flex items-center gap-3 p-5'><span className='grid size-10 place-items-center rounded-lg bg-primary/10 text-primary'><ClipboardList /></span><div><p className='text-sm text-muted-foreground'>Open orders</p><p className='text-2xl font-semibold'>{activeOrders.length}</p></div></CardContent></Card>
        <Card><CardContent className='flex items-center gap-3 p-5'><span className='grid size-10 place-items-center rounded-lg bg-amber-500/10 text-amber-600'><Clock3 /></span><div><p className='text-sm text-muted-foreground'>Need your response</p><p className='text-2xl font-semibold'>{pendingOrders.length}</p></div></CardContent></Card>
        <Card><CardContent className='flex items-center gap-3 p-5'><span className='grid size-10 place-items-center rounded-lg bg-emerald-500/10 text-emerald-600'><PackageCheck /></span><div><p className='text-sm text-muted-foreground'>Supply items</p><p className='text-2xl font-semibold'>{supplies.length}</p></div></CardContent></Card>
      </section>

      <Tabs defaultValue='orders'>
        <TabsList><TabsTrigger value='orders'><Truck data-icon='inline-start' />Purchase orders</TabsTrigger><TabsTrigger value='supplies'><PackageCheck data-icon='inline-start' />My supplies</TabsTrigger></TabsList>
        <TabsContent value='orders' className='mt-4'>
          <Card>
            <CardHeader><CardTitle>Purchase orders</CardTitle><CardDescription>Review requests, confirm availability, and send shipment updates to the store.</CardDescription></CardHeader>
            <CardContent>
              <DataTableShell
                table={orderTable}
                loading={loading}
                enableRowSelection={false}
                emptyState='No purchase orders yet. Orders sent by the store will appear here.'
                tableClassName='min-w-[760px]'
                getHeaderCellProps={header => ({ className: header.column.id === 'total' ? 'text-right' : undefined })}
                getBodyCellProps={cell => ({ className: cell.column.id === 'total' ? 'text-right' : undefined })}
              />
            </CardContent>
          </Card>
        </TabsContent>
        <TabsContent value='supplies' className='mt-4'>
          <Card>
            <CardHeader><CardTitle>Products you supply</CardTitle><CardDescription>Keep availability and lead times current so store staff can plan replenishment.</CardDescription></CardHeader>
            <CardContent className='grid gap-3 md:grid-cols-2'>
              {supplies.map(supply => <SupplierSupplyCard key={supply.id} supply={supply} onSave={saveSupply} onToggle={toggleAvailability} />)}
              {!supplies.length && <Alert className='md:col-span-2'><AlertDescription>Supply items are added when the store places a purchase order for a product. Contact the store to add other products to your supply list.</AlertDescription></Alert>}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={detailOpen} onOpenChange={setDetailOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
          <DialogHeader>
            <DialogTitle>{selectedOrder?.order_number ?? 'Purchase order'}</DialogTitle>
            <DialogDescription>{selectedOrder?.location ? `Deliver to ${selectedOrder.location.name}` : 'Review the requested products and quantities.'}</DialogDescription>
          </DialogHeader>
          {selectedOrder && (
            <div className='flex flex-col gap-5'>
              <div className='flex flex-wrap items-center justify-between gap-3 rounded-md border p-4'>
                <div><p className='text-sm text-muted-foreground'>Order total</p><p className='text-xl font-semibold'>{currency(selectedOrder.total, selectedOrder.currency)}</p></div>
                <div className='flex gap-2'><Badge variant='outline'>{orderStatusLabels[selectedOrder.status]}</Badge><Badge variant={responseVariant(selectedOrder.supplier_response_status)}>{responseLabels[selectedOrder.supplier_response_status]}</Badge></div>
              </div>
              <DataTableShell
                table={detailTable}
                enableRowSelection={false}
                emptyState='No products are attached to this order.'
                tableClassName='min-w-[640px]'
              />
              {selectedOrder.notes && <div className='rounded-md bg-muted/50 p-3 text-sm'><span className='font-medium'>Store note: </span>{selectedOrder.notes}</div>}
              {selectedOrder.supplier_response_status === 'pending' && (
                <FieldGroup className='gap-3 rounded-md border p-4'>
                  <p className='font-medium'>Respond to this order</p>
                  <Field><FieldLabel htmlFor='supplier-expected-date'>Expected delivery date (optional)</FieldLabel><Input id='supplier-expected-date' type='date' min={new Date().toISOString().slice(0, 10)} value={expectedAt} onChange={event => setExpectedAt(event.target.value)} /></Field>
                  <Field><FieldLabel htmlFor='supplier-response-note'>Note to store</FieldLabel><Textarea id='supplier-response-note' value={note} onChange={event => setNote(event.target.value)} placeholder='Availability, substitutions, or questions' maxLength={2000} /></Field>
                  <DialogFooter><Button variant='outline' disabled={busy} onClick={() => void submitResponse('declined')}>Decline order</Button><Button disabled={busy} onClick={() => void submitResponse('accepted')}><Check data-icon='inline-start' />Accept order</Button></DialogFooter>
                </FieldGroup>
              )}
              {selectedOrder.supplier_response_status === 'accepted' && (
                <form onSubmit={event => void submitShipment(event)} className='rounded-md border p-4'>
                  <FieldGroup className='gap-3'>
                    <p className='font-medium'>Send shipment update</p>
                    <Field><FieldLabel htmlFor='supplier-tracking'>Tracking reference (optional)</FieldLabel><Input id='supplier-tracking' value={trackingReference} onChange={event => setTrackingReference(event.target.value)} maxLength={128} /></Field>
                    <Field><FieldLabel htmlFor='supplier-shipment-date'>Expected delivery date</FieldLabel><Input id='supplier-shipment-date' type='date' min={new Date().toISOString().slice(0, 10)} value={expectedAt} onChange={event => setExpectedAt(event.target.value)} /></Field>
                    <Field><FieldLabel htmlFor='supplier-shipment-note'>Shipment note (optional)</FieldLabel><Textarea id='supplier-shipment-note' value={note} onChange={event => setNote(event.target.value)} maxLength={2000} /></Field>
                    <DialogFooter><Button type='submit' disabled={busy}>Mark as shipped</Button></DialogFooter>
                  </FieldGroup>
                </form>
              )}
              {selectedOrder.supplier_response_status === 'shipped' && (
                <div className='rounded-md border p-4 text-sm'>
                  <p className='font-medium'>Shipment reported</p>
                  <p className='mt-1 text-muted-foreground'>{selectedOrder.supplier_tracking_reference ? `Tracking: ${selectedOrder.supplier_tracking_reference}` : 'No tracking reference provided.'}</p>
                  {selectedOrder.supplier_expected_at && <p className='text-muted-foreground'>Expected delivery: {selectedOrder.supplier_expected_at}</p>}
                  {selectedOrder.supplier_response_note && <p className='mt-1'>{selectedOrder.supplier_response_note}</p>}
                </div>
              )}
              {selectedOrder.supplier_response_status === 'declined' && <Alert variant='destructive'><AlertDescription>You declined this order. Contact the store directly if you need to discuss a change.</AlertDescription></Alert>}
            </div>
          )}
          <DialogFooter><Button type='button' variant='outline' onClick={() => setDetailOpen(false)}>Close</Button></DialogFooter>
        </DialogContent>
      </Dialog>
    </main>
  )
}

const SupplierSupplyCard = ({
  supply,
  onSave,
  onToggle,
}: {
  supply: SupplierPortalSupply
  onSave: (supply: SupplierPortalSupply, leadTimeDays: number | null, supplierSku: string, unitCost: string) => Promise<void>
  onToggle: (supply: SupplierPortalSupply) => Promise<void>
}) => {
  const [leadTime, setLeadTime] = useState(supply.lead_time_days === null ? '' : String(supply.lead_time_days))
  const [supplierSku, setSupplierSku] = useState(supply.supplier_sku ?? '')
  const [unitCost, setUnitCost] = useState(supply.unit_cost)
  const [busy, setBusy] = useState(false)

  const save = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      await onSave(supply, leadTime === '' ? null : Number(leadTime), supplierSku.trim(), unitCost)
    } finally {
      setBusy(false)
    }
  }

  const toggle = async () => {
    setBusy(true)

    try {
      await onToggle(supply)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card>
      <CardContent className='flex flex-col gap-3 p-4'>
        <div className='flex items-center gap-3'>
          <ProductImage name={supply.product.name} src={supply.product.media?.find(media => media.media_type === 'image')?.url} alt={supply.product.media?.find(media => media.media_type === 'image')?.alt_text} className='size-12 rounded' iconClassName='size-6' />
          <div className='min-w-0 flex-1'><p className='truncate font-medium'>{supply.product.name}</p><p className='text-xs text-muted-foreground'>{supply.variant?.sku ?? supply.product.sku}</p></div>
          <Badge variant={supply.is_active ? 'default' : 'secondary'}>{supply.is_active ? 'Available' : 'Unavailable'}</Badge>
        </div>
        <p className='text-xs text-muted-foreground'>Your listed unit price: {Number(supply.unit_cost).toLocaleString('en-GH', { maximumFractionDigits: 2 })}</p>
        <form onSubmit={event => void save(event)} className='grid gap-3 sm:grid-cols-2'>
          <Field><FieldLabel htmlFor={`supplier-sku-${supply.id}`}>Your item code</FieldLabel><Input id={`supplier-sku-${supply.id}`} value={supplierSku} onChange={event => setSupplierSku(event.target.value)} maxLength={255} /></Field>
          <Field><FieldLabel htmlFor={`supplier-lead-${supply.id}`}>Lead time (days)</FieldLabel><Input id={`supplier-lead-${supply.id}`} type='number' min='0' max='365' value={leadTime} onChange={event => setLeadTime(event.target.value)} /></Field>
          <Field><FieldLabel htmlFor={`supplier-cost-${supply.id}`}>Unit price</FieldLabel><Input id={`supplier-cost-${supply.id}`} type='number' min='0' step='0.01' required value={unitCost} onChange={event => setUnitCost(event.target.value)} /></Field>
          <div className='flex flex-wrap gap-2 sm:col-span-2'>
            <Button type='submit' size='sm' variant='outline' disabled={busy}>Save supply details</Button>
            <Button type='button' size='sm' variant={supply.is_active ? 'ghost' : 'secondary'} disabled={busy} onClick={() => void toggle()}>{supply.is_active ? 'Mark unavailable' : 'Mark available'}</Button>
          </div>
        </form>
      </CardContent>
    </Card>
  )
}

export default SupplierPortalDashboard
