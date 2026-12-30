'use client'

import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react'

import {
  ArrowDown,
  ArrowRight,
  Check,
  CircleDollarSign,
  Clock3,
  LoaderCircle,
  PackageCheck,
  RefreshCw,
  Search,
  Truck
} from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import CurrencyAmount from '@/components/shared/currency-amount'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle
} from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel, FieldSet, FieldLegend } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import {
  ApiError,
  cancelSale,
  clearAccessToken,
  completeSaleRefund,
  createSaleReturn,
  getAccessToken,
  getDeliveryRiders,
  getSale,
  getSales,
  markSalePaid,
  updateSaleDelivery,
  type DeliveryRider,
  type DeliveryStatus,
  type PosPaymentMethod,
  type SaleRecord,
  type SaleRefund,
  type SaleSource,
  type SaleStatus
} from '@/lib/retail-api'

type SalesFilters = {
  query: string
  status: SaleStatus | ''
  source: SaleSource | ''
  deliveryStatus: DeliveryStatus | ''
  from: string
  to: string
}

type ReturnLineDraft = {
  quantity: string
  restock: boolean
}

const sourceOptions: { value: SaleSource; label: string }[] = [
  { value: 'marketplace', label: 'Website' },
  { value: 'channel', label: 'Storefront' },
  { value: 'pos', label: 'POS' },
  { value: 'offline_pos', label: 'Offline POS' }
]

const statusOptions: { value: SaleStatus; label: string }[] = [
  { value: 'pending', label: 'Pending payment' },
  { value: 'paid', label: 'Paid' },
  { value: 'partially_refunded', label: 'Partially refunded' },
  { value: 'refunded', label: 'Refunded' },
  { value: 'cancelled', label: 'Cancelled' }
]

const deliveryOptions: { value: DeliveryStatus; label: string }[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'packed', label: 'Packed' },
  { value: 'out_for_delivery', label: 'Out for delivery' },
  { value: 'delivered', label: 'Delivered' }
]

const isSaleStatus = (value: string): value is SaleStatus => statusOptions.some(option => option.value === value)

const isSaleSource = (value: string): value is SaleSource => sourceOptions.some(option => option.value === value)

const isDeliveryStatus = (value: string): value is DeliveryStatus =>
  deliveryOptions.some(option => option.value === value)

const riderLabel = (value: string | null, riders: DeliveryRider[]) => {
  if (!value || value === 'none') return 'Unassigned'

  return riders.find(rider => String(rider.id) === value)?.name ?? `Rider #${value}`
}

const returnReasons = [
  { value: 'damaged', label: 'Damaged item' },
  { value: 'wrong_item', label: 'Wrong item' },
  { value: 'expired', label: 'Expired item' },
  { value: 'quality_issue', label: 'Quality issue' },
  { value: 'customer_changed_mind', label: 'Customer changed mind' },
  { value: 'other', label: 'Other' }
]

const nextDeliveryStatus: Record<DeliveryStatus, DeliveryStatus | null> = {
  pending: 'packed',
  packed: 'out_for_delivery',
  out_for_delivery: 'delivered',
  delivered: null
}

const sourceLabel = (source: SaleSource) => sourceOptions.find(option => option.value === source)?.label ?? source

const isInStoreSale = (source: SaleSource) => source === 'pos' || source === 'offline_pos'

const statusLabel = (status: SaleStatus) => statusOptions.find(option => option.value === status)?.label ?? status

const deliveryLabel = (status: DeliveryStatus | null) =>
  status ? (deliveryOptions.find(option => option.value === status)?.label ?? status) : 'Not a delivery order'

const statusVariant = (status: SaleStatus): 'default' | 'secondary' | 'outline' | 'destructive' => {
  if (status === 'paid') return 'default'
  if (status === 'pending') return 'outline'
  if (status === 'partially_refunded') return 'secondary'
  if (status === 'refunded' || status === 'cancelled') return 'destructive'

  return 'outline'
}

const formatMoney = (amount: string | number, currency: string) => {
  return <CurrencyAmount amount={amount} currency={currency} />
}

const formatDate = (value: string) => {
  const date = new Date(value)

  return Number.isNaN(date.getTime())
    ? 'Unknown date'
    : new Intl.DateTimeFormat('en-GH', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit'
      }).format(date)
}

const SalesPage = () => {
  const router = useRouter()
  const detailRequestId = useRef(0)

  const [filters, setFilters] = useState<SalesFilters>({
    query: '',
    status: '',
    source: '',
    deliveryStatus: '',
    from: '',
    to: ''
  })

  const [page, setPage] = useState(1)
  const [reloadKey, setReloadKey] = useState(0)
  const [sales, setSales] = useState<SaleRecord[]>([])
  const [totalSales, setTotalSales] = useState(0)
  const [lastPage, setLastPage] = useState(1)
  const [isLoading, setIsLoading] = useState(true)
  const [listError, setListError] = useState<string | null>(null)

  const [selectedSaleId, setSelectedSaleId] = useState<number | null>(null)
  const [selectedSale, setSelectedSale] = useState<SaleRecord | null>(null)
  const [isDetailLoading, setIsDetailLoading] = useState(false)
  const [detailError, setDetailError] = useState<string | null>(null)
  const [actionInProgress, setActionInProgress] = useState<string | null>(null)
  const [riders, setRiders] = useState<DeliveryRider[]>([])
  const [riderError, setRiderError] = useState<string | null>(null)

  const [deliveryRiderId, setDeliveryRiderId] = useState('none')
  const [carrierName, setCarrierName] = useState('')
  const [trackingNumber, setTrackingNumber] = useState('')

  const [isPaymentDialogOpen, setIsPaymentDialogOpen] = useState(false)
  const [paymentMethod, setPaymentMethod] = useState<PosPaymentMethod>('cash')
  const [paymentReference, setPaymentReference] = useState('')
  const [isCancelDialogOpen, setIsCancelDialogOpen] = useState(false)

  const [isReturnDialogOpen, setIsReturnDialogOpen] = useState(false)
  const [returnReason, setReturnReason] = useState('damaged')
  const [returnNotes, setReturnNotes] = useState('')
  const [refundMethod, setRefundMethod] = useState<PosPaymentMethod>('cash')
  const [returnLines, setReturnLines] = useState<Record<number, ReturnLineDraft>>({})

  const [refundToComplete, setRefundToComplete] = useState<SaleRefund | null>(null)
  const [refundReference, setRefundReference] = useState('')
  const [refundReferenceError, setRefundReferenceError] = useState<string | null>(null)

  const handleError = useCallback(
    (error: unknown) => {
      if (error instanceof ApiError && error.status === 401) {
        clearAccessToken()
        router.replace('/pages/auth/login')

        return
      }

      toast.error(error instanceof Error ? error.message : 'The request could not be completed.')
    },
    [router]
  )

  useEffect(() => {
    let active = true

    const timer = window.setTimeout(
      () => {
        if (!getAccessToken()) {
          router.replace('/pages/auth/login')
          setIsLoading(false)

          return
        }

        setIsLoading(true)
        setListError(null)
        getSales({ ...filters, page })
          .then(result => {
            if (!active) return
            setSales(result.data)
            setTotalSales(result.total)
            setLastPage(result.last_page)
          })
          .catch(error => {
            if (!active) return

            if (error instanceof ApiError && error.status === 401) {
              clearAccessToken()
              router.replace('/pages/auth/login')

              return
            }

            setListError(error instanceof Error ? error.message : 'Unable to load sales.')
          })
          .finally(() => {
            if (active) setIsLoading(false)
          })
      },
      filters.query.trim() ? 300 : 0
    )

    return () => {
      active = false
      window.clearTimeout(timer)
    }
  }, [filters, page, reloadKey, router])

  useEffect(() => {
    const interval = window.setInterval(() => {
      setReloadKey(current => current + 1)
    }, 15000)

    return () => window.clearInterval(interval)
  }, [])

  useEffect(() => {
    if (!selectedSaleId) return

    const interval = window.setInterval(() => {
      void getSale(selectedSaleId)
        .then(detail => {
          setSelectedSale(detail)
        })
        .catch(() => {})
    }, 12000)

    return () => window.clearInterval(interval)
  }, [selectedSaleId])

  const updateFilter = <K extends keyof SalesFilters>(key: K, value: SalesFilters[K]) => {
    setFilters(current => ({ ...current, [key]: value }))
    setPage(1)
  }

  const syncDeliveryDrafts = (sale: SaleRecord) => {
    setDeliveryRiderId(sale.rider_id ? String(sale.rider_id) : 'none')
    setCarrierName(sale.carrier_name ?? '')
    setTrackingNumber(sale.carrier_tracking_number ?? '')
  }

  const clearFilters = () => {
    setFilters({ query: '', status: '', source: '', deliveryStatus: '', from: '', to: '' })
    setPage(1)
  }

  const openSale = async (sale: SaleRecord) => {
    detailRequestId.current += 1
    const requestId = detailRequestId.current

    setSelectedSaleId(sale.id)
    setSelectedSale(sale)
    syncDeliveryDrafts(sale)
    setIsDetailLoading(true)
    setDetailError(null)
    setRiderError(null)

    try {
      const detail = await getSale(sale.id)

      if (requestId !== detailRequestId.current) return
      setSelectedSale(detail)
      syncDeliveryDrafts(detail)

      if (detail.delivery_status) {
        getDeliveryRiders()
          .then(setRiders)
          .catch(error => {
            if (requestId === detailRequestId.current) {
              setRiderError(error instanceof Error ? error.message : 'Unable to load active riders.')
            }
          })
      }
    } catch (error) {
      if (requestId !== detailRequestId.current) return
      setDetailError(error instanceof Error ? error.message : 'Unable to load order details.')
      handleError(error)
    } finally {
      if (requestId === detailRequestId.current) setIsDetailLoading(false)
    }
  }

  const closeDetails = (open: boolean) => {
    if (open) return
    detailRequestId.current += 1
    setSelectedSaleId(null)
    setSelectedSale(null)
    setDetailError(null)
  }

  const refreshSelectedSale = async () => {
    if (!selectedSaleId) return
    const detail = await getSale(selectedSaleId)

    setSelectedSale(detail)
    syncDeliveryDrafts(detail)
    setReloadKey(current => current + 1)
  }

  const runSaleAction = async (key: string, operation: () => Promise<unknown>, message: string) => {
    setActionInProgress(key)

    try {
      await operation()
      toast.success(message)

      try {
        await refreshSelectedSale()
      } catch (error) {
        handleError(error)
      }

      return true
    } catch (error) {
      handleError(error)

      return false
    } finally {
      setActionInProgress(null)
    }
  }

  const openReturnDialog = () => {
    if (!selectedSale?.items) return

    const drafts = Object.fromEntries(
      selectedSale.items.map(item => [item.id, { quantity: '0', restock: true } satisfies ReturnLineDraft])
    )

    setReturnLines(drafts)
    setReturnReason('damaged')
    setReturnNotes('')
    setRefundMethod(selectedSale.payment_method === 'online' ? 'card' : 'cash')
    setIsReturnDialogOpen(true)
  }

  const availableReturnQuantity = (sale: SaleRecord, saleItemId: number, sold: string) => {
    const alreadyReturned =
      sale.returns?.reduce(
        (total, saleReturn) =>
          total +
          saleReturn.items.reduce(
            (returned, item) => returned + (item.sale_item_id === saleItemId ? Number(item.quantity) : 0),
            0
          ),
        0
      ) ?? 0

    return Math.max(0, Number(sold) - alreadyReturned)
  }

  const submitReturn = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedSale?.items) return

    const items = selectedSale.items
      .map(item => ({
        sale_item_id: item.id,
        quantity: returnLines[item.id]?.quantity ?? '0',
        restock: returnLines[item.id]?.restock ?? false
      }))
      .filter(item => Number(item.quantity) > 0)

    if (items.length === 0) {
      toast.error('Enter a return quantity for at least one item.')

      return
    }

    const exceedsAvailable = items.find(item => {
      const saleItem = selectedSale.items?.find(current => current.id === item.sale_item_id)

      return saleItem && Number(item.quantity) > availableReturnQuantity(selectedSale, saleItem.id, saleItem.quantity)
    })

    if (exceedsAvailable) {
      toast.error('A return quantity exceeds the amount still available for that item.')

      return
    }

    setActionInProgress('create-return')

    try {
      await createSaleReturn(selectedSale.id, {
        reason: returnReason,
        notes: returnNotes.trim() || undefined,
        refund_method: refundMethod,
        items
      })
      toast.success('Return recorded. Review its refund below.')
      setIsReturnDialogOpen(false)

      try {
        await refreshSelectedSale()
      } catch (error) {
        handleError(error)
      }
    } catch (error) {
      handleError(error)
    } finally {
      setActionInProgress(null)
    }
  }

  const submitPayment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedSale) return

    const succeeded = await runSaleAction(
      'mark-paid',
      () =>
        markSalePaid(selectedSale.id, {
          payment_method: paymentMethod,
          reference: paymentReference.trim() || undefined
        }),
      'Order marked as paid.'
    )

    if (succeeded) {
      setIsPaymentDialogOpen(false)
      setPaymentReference('')
    }
  }

  const submitDelivery = async (status: DeliveryStatus) => {
    if (!selectedSale) return

    if (status === 'out_for_delivery' && (!carrierName.trim() || !trackingNumber.trim())) {
      toast.error('Enter a carrier and tracking number before dispatching this order.')

      return
    }

    if (status === 'out_for_delivery' && deliveryRiderId === 'none') {
      toast.error('Assign a rider or delivery person before dispatch.')

      return
    }

    const riderId = deliveryRiderId === 'none' ? null : Number(deliveryRiderId)

    await runSaleAction(
      `delivery-${status}`,
      () =>
        updateSaleDelivery(selectedSale.id, {
          delivery_status: status,
          rider_id: riderId,
          carrier_name: carrierName.trim() || undefined,
          carrier_tracking_number: trackingNumber.trim() || undefined
        }),
      status === selectedSale.delivery_status
        ? 'Delivery assignment saved.'
        : `Order marked ${deliveryLabel(status).toLowerCase()}.`
    )
  }

  const submitRefundCompletion = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedSale || !refundToComplete) return

    const needsReference =
      selectedSale.payment_method !== 'online' &&
      refundToComplete.method !== 'cash' &&
      refundToComplete.method !== 'loyalty_points'

    if (needsReference && !refundReference.trim()) {
      setRefundReferenceError('Enter the transfer or transaction reference.')

      return
    }

    setRefundReferenceError(null)

    const succeeded = await runSaleAction(
      `refund-${refundToComplete.id}`,
      () => completeSaleRefund(refundToComplete.id, refundReference.trim() || undefined),
      selectedSale.payment_method === 'online'
        ? 'Refund request submitted. Check its status below.'
        : 'Refund marked as completed.'
    )

    if (succeeded) {
      setRefundToComplete(null)
      setRefundReference('')
    }
  }

  const hasFilters = useMemo(() => Object.values(filters).some(value => value !== ''), [filters])

  const displayedStart = totalSales === 0 ? 0 : (page - 1) * 25 + 1
  const displayedEnd = Math.min(page * 25, totalSales)
  const currentDelivery = selectedSale?.delivery_status ?? null
  const nextStatus = currentDelivery ? nextDeliveryStatus[currentDelivery] : null
  const pendingRefunds = selectedSale?.returns?.flatMap(saleReturn => saleReturn.refunds) ?? []

  const orderPaid = selectedSale
    ? selectedSale.status === 'paid' ||
      selectedSale.status === 'partially_refunded' ||
      selectedSale.status === 'refunded'
    : false

  const fulfillmentStepIndex = !selectedSale?.delivery_status
    ? orderPaid
      ? 1
      : 0
    : selectedSale.delivery_status === 'pending'
      ? orderPaid
        ? 2
        : 1
      : selectedSale.delivery_status === 'packed'
        ? 3
        : selectedSale.delivery_status === 'out_for_delivery'
          ? 4
          : 5

  return (
    <div className='mx-auto flex w-full max-w-screen-2xl flex-col gap-6'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div className='flex flex-col gap-2'>
          <div className='text-muted-foreground flex items-center gap-2 text-sm'>
            <PackageCheck data-icon='inline-start' />
            Sales operations
          </div>
          <h1 className='text-3xl font-semibold tracking-tight' data-tour='sales-heading'>
            Sales & fulfillment
          </h1>
          <p className='text-muted-foreground max-w-2xl text-sm'>
            Track POS and website orders, progress deliveries, and manage returns and refunds.
          </p>
        </div>
        <Button variant='outline' onClick={() => setReloadKey(current => current + 1)} disabled={isLoading}>
          {isLoading ? (
            <LoaderCircle className='animate-spin' data-icon='inline-start' />
          ) : (
            <RefreshCw data-icon='inline-start' />
          )}
          Refresh
        </Button>
      </div>

      {listError && (
        <Alert variant='destructive'>
          <AlertTitle>Sales could not be loaded</AlertTitle>
          <AlertDescription>{listError}</AlertDescription>
        </Alert>
      )}

      <Card data-tour='sales-order-register'>
        <CardHeader>
          <div className='flex items-start justify-between gap-3'>
            <div>
              <CardTitle>Order register</CardTitle>
              <CardDescription>
                Search by order number, website reference, or customer. POS sales are in-store; fulfillment tracking is
                for delivery orders.
              </CardDescription>
            </div>
            {!isLoading && (
              <Badge variant='outline' className='shrink-0'>
                {totalSales} {totalSales === 1 ? 'order' : 'orders'}
              </Badge>
            )}
          </div>
        </CardHeader>
        <CardContent className='flex flex-col gap-5'>
          <FieldGroup className='grid gap-3 md:grid-cols-2 xl:grid-cols-6' data-tour='sales-filters'>
            <Field className='xl:col-span-2'>
              <FieldLabel htmlFor='sales-search'>Search</FieldLabel>
              <div className='relative'>
                <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 -translate-y-1/2' />
                <Input
                  id='sales-search'
                  className='pl-9'
                  placeholder='Order, customer, phone…'
                  value={filters.query}
                  onChange={event => updateFilter('query', event.target.value)}
                />
              </div>
            </Field>
            <Field>
              <FieldLabel htmlFor='sales-status'>Payment status</FieldLabel>
              <Select
                value={filters.status || 'all'}
                onValueChange={value => {
                  const selected = value ?? ''

                  updateFilter('status', isSaleStatus(selected) ? selected : '')
                }}
              >
                <SelectTrigger id='sales-status' className='w-full'>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    <SelectItem value='all'>All statuses</SelectItem>
                    {statusOptions.map(option => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel htmlFor='sales-source'>Channel</FieldLabel>
              <Select
                value={filters.source || 'all'}
                onValueChange={value => {
                  const selected = value ?? ''

                  updateFilter('source', isSaleSource(selected) ? selected : '')
                }}
              >
                <SelectTrigger id='sales-source' className='w-full'>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    <SelectItem value='all'>All channels</SelectItem>
                    {sourceOptions.map(option => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel htmlFor='sales-delivery'>Delivery</FieldLabel>
              <Select
                value={filters.deliveryStatus || 'all'}
                onValueChange={value => {
                  const selected = value ?? ''

                  updateFilter('deliveryStatus', isDeliveryStatus(selected) ? selected : '')
                }}
              >
                <SelectTrigger id='sales-delivery' className='w-full'>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    <SelectItem value='all'>All delivery states</SelectItem>
                    {deliveryOptions.map(option => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel htmlFor='sales-from'>From</FieldLabel>
              <Input
                id='sales-from'
                type='date'
                max={filters.to || undefined}
                value={filters.from}
                onChange={event => updateFilter('from', event.target.value)}
              />
            </Field>
            <Field>
              <FieldLabel htmlFor='sales-to'>To</FieldLabel>
              <Input
                id='sales-to'
                type='date'
                min={filters.from || undefined}
                value={filters.to}
                onChange={event => updateFilter('to', event.target.value)}
              />
            </Field>
            {hasFilters && (
              <div className='flex items-end'>
                <Button className='w-full' variant='ghost' onClick={clearFilters}>
                  Clear filters
                </Button>
              </div>
            )}
          </FieldGroup>

          <div className='overflow-hidden rounded-lg border'>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Order</TableHead>
                  <TableHead>Customer</TableHead>
                  <TableHead>Channel</TableHead>
                  <TableHead>Payment</TableHead>
                  <TableHead>Fulfillment</TableHead>
                  <TableHead className='text-right'>Total</TableHead>
                  <TableHead>Placed</TableHead>
                  <TableHead className='text-right'> </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {isLoading ? (
                  Array.from({ length: 5 }, (_, index) => (
                    <TableRow key={index}>
                      {Array.from({ length: 8 }, (_, cell) => (
                        <TableCell key={cell}>
                          <Skeleton className='h-4 w-20' />
                        </TableCell>
                      ))}
                    </TableRow>
                  ))
                ) : sales.length > 0 ? (
                  sales.map(sale => (
                    <TableRow key={sale.id}>
                      <TableCell>
                        <div className='flex flex-col gap-1'>
                          <span className='font-medium'>{sale.sale_number}</span>
                          {sale.external_order_id && (
                            <span className='text-muted-foreground text-xs'>Ref {sale.external_order_id}</span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell>
                        <div className='flex flex-col gap-1'>
                          <span>{sale.customer?.name ?? sale.customer_name ?? 'Walk-in customer'}</span>
                          {(sale.customer?.phone ?? sale.customer_phone) && (
                            <span className='text-muted-foreground text-xs'>
                              {sale.customer?.phone ?? sale.customer_phone}
                            </span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell>
                        <Badge variant='outline'>{sourceLabel(sale.source)}</Badge>
                      </TableCell>
                      <TableCell>
                        <Badge variant={statusVariant(sale.status)}>{statusLabel(sale.status)}</Badge>
                      </TableCell>
                      <TableCell>
                        {sale.delivery_status ? (
                          <Badge variant={sale.delivery_status === 'delivered' ? 'secondary' : 'outline'}>
                            {deliveryLabel(sale.delivery_status)}
                          </Badge>
                        ) : isInStoreSale(sale.source) ? (
                          <Badge variant='secondary'>In-store</Badge>
                        ) : (
                          <span className='text-muted-foreground text-sm'>Not set</span>
                        )}
                      </TableCell>
                      <TableCell className='text-right font-medium'>{formatMoney(sale.total, sale.currency)}</TableCell>
                      <TableCell className='text-muted-foreground'>{formatDate(sale.created_at)}</TableCell>
                      <TableCell className='text-right'>
                        <Button variant='ghost' size='sm' onClick={() => void openSale(sale)}>
                          Details <ArrowRight data-icon='inline-end' />
                        </Button>
                      </TableCell>
                    </TableRow>
                  ))
                ) : (
                  <TableRow>
                    <TableCell colSpan={8} className='text-muted-foreground h-32 text-center'>
                      {listError ? 'Check the API connection and try again.' : 'No orders match these filters.'}
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </div>

          <div className='flex flex-wrap items-center justify-between gap-3'>
            <p className='text-muted-foreground text-sm'>
              {totalSales === 0 ? 'No orders' : `Showing ${displayedStart}–${displayedEnd} of ${totalSales}`}
            </p>
            <div className='flex items-center gap-2'>
              <Button
                variant='outline'
                size='sm'
                onClick={() => setPage(current => Math.max(1, current - 1))}
                disabled={page <= 1 || isLoading}
              >
                Previous
              </Button>
              <span className='text-muted-foreground min-w-20 text-center text-sm'>
                Page {page} of {lastPage}
              </span>
              <Button
                variant='outline'
                size='sm'
                onClick={() => setPage(current => Math.min(lastPage, current + 1))}
                disabled={page >= lastPage || isLoading}
              >
                Next
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      <Sheet open={selectedSaleId !== null} onOpenChange={closeDetails}>
        <SheetContent
          side='right'
          className='w-full max-w-none overflow-y-auto sm:w-[46vw] sm:max-w-[42rem]'
          style={{ width: 'min(42rem, 40vw)' }}
        >
          <SheetHeader className='bg-picky top-0 z-20 border-b px-5 py-4'>
            <SheetTitle>{selectedSale ? selectedSale.sale_number : 'Order details'}</SheetTitle>
            <SheetDescription>
              {selectedSale
                ? `${sourceLabel(selectedSale.source)} order · ${formatDate(selectedSale.created_at)}`
                : 'Loading order information'}
            </SheetDescription>
          </SheetHeader>
          <div className='flex flex-col gap-5 px-5 pb-8'>
            {isDetailLoading && !selectedSale?.items ? (
              <div className='flex flex-col gap-4'>
                <Skeleton className='h-28 w-full' />
                <Skeleton className='h-52 w-full' />
              </div>
            ) : detailError ? (
              <Alert variant='destructive'>
                <AlertTitle>Order details unavailable</AlertTitle>
                <AlertDescription>{detailError}</AlertDescription>
              </Alert>
            ) : selectedSale ? (
              <>
                <div className='flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2'>
                  <div className='flex flex-wrap gap-2'>
                    <Badge variant={statusVariant(selectedSale.status)}>{statusLabel(selectedSale.status)}</Badge>
                    {selectedSale.delivery_status && (
                      <Badge variant='outline'>{deliveryLabel(selectedSale.delivery_status)}</Badge>
                    )}
                    {!selectedSale.delivery_status && isInStoreSale(selectedSale.source) && (
                      <Badge variant='secondary'>In-store · no delivery required</Badge>
                    )}
                  </div>
                  <Button
                    variant='outline'
                    size='sm'
                    onClick={() => void refreshSelectedSale().catch(handleError)}
                    disabled={isDetailLoading || actionInProgress !== null}
                  >
                    <RefreshCw data-icon='inline-start' /> Refresh order
                  </Button>
                </div>

                <div className='grid gap-4 sm:grid-cols-2'>
                  <section className='rounded-lg border p-4'>
                    <p className='text-muted-foreground text-xs font-medium tracking-wide uppercase'>Customer</p>
                    <p className='mt-2 text-base font-semibold'>
                      {selectedSale.customer?.name ?? selectedSale.customer_name ?? 'Walk-in customer'}
                    </p>
                    <div className='mt-3 grid gap-2 text-sm'>
                      <div className='flex items-start justify-between gap-3'>
                        <span className='text-muted-foreground'>Phone</span>
                        <span className='text-right break-all'>
                          {selectedSale.customer?.phone ?? selectedSale.customer_phone ?? 'Not provided'}
                        </span>
                      </div>
                      <div className='flex items-start justify-between gap-3'>
                        <span className='text-muted-foreground shrink-0'>Email</span>
                        <span className='min-w-0 text-right break-all'>
                          {selectedSale.customer_email ?? 'Not provided'}
                        </span>
                      </div>
                    </div>
                  </section>
                  <section className='rounded-lg border p-4'>
                    <div className='flex items-baseline justify-between gap-3'>
                      <p className='text-muted-foreground text-xs font-medium tracking-wide uppercase'>
                        Payment summary
                      </p>
                      <p className='text-base font-semibold'>
                        {formatMoney(selectedSale.total, selectedSale.currency)}
                      </p>
                    </div>
                    <dl className='mt-3 grid grid-cols-[1fr_minmax(7rem,auto)] gap-x-5 gap-y-1.5 text-sm'>
                      <dt className='text-muted-foreground'>Subtotal</dt>
                      <dd className='text-right'>{formatMoney(selectedSale.subtotal, selectedSale.currency)}</dd>
                      <dt className='text-muted-foreground'>Tax</dt>
                      <dd className='text-right'>{formatMoney(selectedSale.tax_total, selectedSale.currency)}</dd>
                      <dt className='text-muted-foreground'>Paid</dt>
                      <dd className='text-right'>{formatMoney(selectedSale.amount_paid, selectedSale.currency)}</dd>
                      <dt className='font-medium'>Balance</dt>
                      <dd className='text-right font-medium'>
                        {formatMoney(selectedSale.balance_due, selectedSale.currency)}
                      </dd>
                    </dl>
                  </section>
                </div>

                <section className='rounded-lg border'>
                  <header className='flex items-center justify-between gap-3 border-b px-4 py-3'>
                    <div>
                      <h3 className='text-base font-semibold'>Items</h3>
                      <p className='text-muted-foreground mt-1 text-xs'>
                        {selectedSale.items?.length ?? 0} line items on this order
                      </p>
                    </div>
                  </header>
                  <div className='p-4'>
                    <div className='overflow-x-auto'>
                      <Table>
                        <TableHeader>
                          <TableRow>
                            <TableHead>Item</TableHead>
                            <TableHead className='text-right'>Qty</TableHead>
                            <TableHead className='text-right'>Price</TableHead>
                            <TableHead className='text-right'>Line total</TableHead>
                          </TableRow>
                        </TableHeader>
                        <TableBody>
                          {(selectedSale.items ?? []).map(item => (
                            <TableRow key={item.id}>
                              <TableCell>
                                <div className='flex flex-col gap-1'>
                                  <span className='font-medium'>{item.product_name}</span>
                                </div>
                              </TableCell>
                              <TableCell className='text-right'>
                                {Number(item.quantity).toLocaleString('en-GH')}
                              </TableCell>
                              <TableCell className='text-right'>
                                {formatMoney(item.unit_price, selectedSale.currency)}
                              </TableCell>
                              <TableCell className='text-right font-medium'>
                                {formatMoney(item.line_total, selectedSale.currency)}
                              </TableCell>
                            </TableRow>
                          ))}
                        </TableBody>
                      </Table>
                    </div>
                    {selectedSale.payments && selectedSale.payments.length > 0 && (
                      <div className='mt-4 flex flex-col gap-2'>
                        <p className='text-sm font-medium'>Payment tenders</p>
                        {selectedSale.payments.map(payment => (
                          <div key={payment.id} className='flex flex-wrap items-center justify-between gap-2 text-sm'>
                            <span className='capitalize'>{payment.method.replaceAll('_', ' ')}</span>
                            <span className='text-muted-foreground'>
                              {formatMoney(payment.amount, payment.currency_code)}
                              {payment.reference ? ` · Ref ${payment.reference}` : ''}
                            </span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </section>

                {selectedSale.source === 'marketplace' && (
                  <Card className='shadow-none'>
                    <CardHeader className='flex flex-row items-start justify-between gap-4 border-b'>
                      <div>
                        <CardTitle className='flex items-center gap-2 text-base'>
                          <CircleDollarSign /> Payment confirmation
                        </CardTitle>
                        <CardDescription className='mt-1'>
                          Verify the payment before the order moves into fulfillment.
                        </CardDescription>
                      </div>
                      <Badge variant={orderPaid ? 'secondary' : 'outline'}>
                        {orderPaid ? 'Confirmed' : 'Awaiting payment'}
                      </Badge>
                    </CardHeader>
                    <CardContent className='flex flex-wrap items-center justify-between gap-4 p-5'>
                      <div>
                        <p className='text-sm font-medium'>{formatMoney(selectedSale.total, selectedSale.currency)}</p>
                        <p className='text-muted-foreground mt-1 text-xs'>
                          {orderPaid
                            ? 'Payment is confirmed and the fulfillment workflow is available.'
                            : 'Payment remains unpaid until it is verified or recorded by staff.'}
                        </p>
                      </div>
                      {selectedSale.status === 'pending' && (
                        <Button
                          onClick={() => {
                            setPaymentMethod('cash')
                            setPaymentReference('')
                            setIsPaymentDialogOpen(true)
                          }}
                          disabled={actionInProgress !== null}
                        >
                          <CircleDollarSign data-icon='inline-start' /> Confirm payment
                        </Button>
                      )}
                    </CardContent>
                  </Card>
                )}

                {selectedSale.delivery_status && (
                  <Card className='overflow-hidden shadow-none'>
                    <CardHeader className='border-b'>
                      <div className='flex items-start justify-between gap-4'>
                        <div>
                          <CardTitle className='flex items-center gap-2 text-base'>
                            <Truck /> Fulfillment workflow
                          </CardTitle>
                          <CardDescription className='mt-1'>
                            Progress the order in sequence. Storefront customers see updates immediately.
                          </CardDescription>
                        </div>
                        <Badge variant={currentDelivery === 'delivered' ? 'secondary' : 'outline'}>
                          {deliveryLabel(currentDelivery)}
                        </Badge>
                      </div>
                    </CardHeader>
                    <CardContent className='grid gap-5 p-5'>
                      <div>
                        <ol className='grid grid-cols-3 gap-x-3 gap-y-4 sm:grid-cols-6'>
                          {[
                            { label: 'Order received', index: 0 },
                            { label: 'Payment', index: 1 },
                            { label: 'Preparing', index: 2 },
                            { label: 'Assigned', index: 3 },
                            { label: 'Out for delivery', index: 4 },
                            { label: 'Delivered', index: 5 }
                          ].map(step => {
                            const complete = step.index < fulfillmentStepIndex
                            const current = step.index === fulfillmentStepIndex

                            return (
                              <li key={step.label} className='flex items-center gap-2 sm:block'>
                                <div
                                  className={`flex size-8 shrink-0 items-center justify-center rounded-full border text-xs font-semibold ${
                                    complete
                                      ? 'border-primary bg-primary text-primary-foreground'
                                      : current
                                        ? 'border-primary bg-primary/10 text-primary'
                                        : 'border-border bg-muted/40 text-muted-foreground'
                                  }`}
                                >
                                  {complete ? <Check className='size-4' /> : step.index + 1}
                                </div>
                                <div className='sm:mt-2'>
                                  <p
                                    className={`text-xs font-semibold ${current ? 'text-primary' : complete ? 'text-foreground' : 'text-muted-foreground'}`}
                                  >
                                    {step.label}
                                  </p>
                                  {current && <p className='text-primary mt-1 text-[10px]'>Current step</p>}
                                </div>
                              </li>
                            )
                          })}
                        </ol>

                        {riderError && (
                          <Alert variant='destructive' className='mt-5'>
                            <AlertTitle>Rider list unavailable</AlertTitle>
                            <AlertDescription>{riderError}</AlertDescription>
                          </Alert>
                        )}

                        <FieldGroup className='mt-5 grid gap-3 sm:grid-cols-2'>
                          <Field>
                            <FieldLabel htmlFor='delivery-rider'>Assigned rider</FieldLabel>
                            <Select
                              value={deliveryRiderId}
                              onValueChange={value => setDeliveryRiderId(value ?? 'none')}
                            >
                              <SelectTrigger id='delivery-rider' className='w-full'>
                                <SelectValue placeholder='Unassigned'>{value => riderLabel(value, riders)}</SelectValue>
                              </SelectTrigger>
                              <SelectContent>
                                <SelectGroup>
                                  <SelectItem value='none'>Unassigned</SelectItem>
                                  {riders.map(rider => (
                                    <SelectItem key={rider.id} value={String(rider.id)}>
                                      {rider.name}
                                    </SelectItem>
                                  ))}
                                </SelectGroup>
                              </SelectContent>
                            </Select>
                          </Field>
                          <Field>
                            <FieldLabel htmlFor='delivery-carrier'>Carrier</FieldLabel>
                            <Input
                              id='delivery-carrier'
                              value={carrierName}
                              onChange={event => setCarrierName(event.target.value)}
                              placeholder='Courier or delivery service'
                            />
                          </Field>
                          <Field className='sm:col-span-2'>
                            <FieldLabel htmlFor='delivery-tracking'>Tracking number</FieldLabel>
                            <Input
                              id='delivery-tracking'
                              value={trackingNumber}
                              onChange={event => setTrackingNumber(event.target.value)}
                              placeholder='Shipment tracking reference'
                            />
                            {nextStatus === 'out_for_delivery' && (
                              <FieldDescription>
                                Carrier and tracking number are required before dispatch.
                              </FieldDescription>
                            )}
                          </Field>
                        </FieldGroup>
                      </div>

                      <aside className='bg-muted/20 rounded-xl border p-4'>
                        <p className='text-muted-foreground text-xs font-semibold tracking-wide uppercase'>
                          Next action
                        </p>
                        {currentDelivery === 'delivered' ? (
                          <div className='mt-3'>
                            <div className='bg-primary text-primary-foreground flex size-10 items-center justify-center rounded-full'>
                              <Check className='size-5' />
                            </div>
                            <p className='mt-3 font-semibold'>Delivery complete</p>
                            <p className='text-muted-foreground mt-1 text-xs leading-5'>
                              No further fulfillment actions are required.
                            </p>
                          </div>
                        ) : nextStatus ? (
                          <div className='mt-3'>
                            <p className='font-semibold'>Mark {deliveryLabel(nextStatus).toLowerCase()}</p>
                            <p className='text-muted-foreground mt-1 text-xs leading-5'>
                              {nextStatus === 'packed'
                                ? 'Confirm that the customer’s items are packed and ready.'
                                : nextStatus === 'out_for_delivery'
                                  ? 'Assign a rider and add the courier tracking details.'
                                  : 'Confirm that the rider completed the delivery.'}
                            </p>
                            <Button
                              className='mt-4 w-full'
                              onClick={() => void submitDelivery(nextStatus)}
                              disabled={actionInProgress !== null}
                            >
                              {actionInProgress === `delivery-${nextStatus}` ? (
                                <LoaderCircle className='animate-spin' data-icon='inline-start' />
                              ) : (
                                <ArrowRight data-icon='inline-start' />
                              )}
                              Advance to {deliveryLabel(nextStatus).toLowerCase()}
                            </Button>
                          </div>
                        ) : null}

                        {currentDelivery && (
                          <Button
                            variant='outline'
                            className='mt-3 w-full'
                            onClick={() => void submitDelivery(currentDelivery)}
                            disabled={actionInProgress !== null}
                          >
                            {actionInProgress === `delivery-${currentDelivery}` ? (
                              <LoaderCircle className='animate-spin' data-icon='inline-start' />
                            ) : (
                              <Check data-icon='inline-start' />
                            )}
                            Save assignment
                          </Button>
                        )}
                      </aside>
                    </CardContent>
                  </Card>
                )}

                <Card className='shadow-none'>
                  <CardHeader className='flex flex-row items-start justify-between gap-4'>
                    <div className='flex flex-col gap-1.5'>
                      <CardTitle className='text-base'>Returns & refunds</CardTitle>
                      <CardDescription>Returned quantities are reserved when the return is created.</CardDescription>
                    </div>
                    {(selectedSale.status === 'paid' || selectedSale.status === 'partially_refunded') && (
                      <Button
                        variant='outline'
                        size='sm'
                        onClick={openReturnDialog}
                        disabled={actionInProgress !== null}
                      >
                        <ArrowDown data-icon='inline-start' /> Start return
                      </Button>
                    )}
                  </CardHeader>
                  <CardContent className='flex flex-col gap-4'>
                    {(selectedSale.returns ?? []).length === 0 ? (
                      <p className='text-muted-foreground text-sm'>No returns recorded for this order.</p>
                    ) : (
                      selectedSale.returns?.map(saleReturn => (
                        <div key={saleReturn.id} className='rounded-lg border p-3'>
                          <div className='flex flex-wrap items-start justify-between gap-3'>
                            <div className='flex flex-col gap-1'>
                              <span className='font-medium'>{saleReturn.return_number}</span>
                              <span className='text-muted-foreground text-sm'>
                                {saleReturn.reason.replaceAll('_', ' ')} · {formatDate(saleReturn.created_at)}
                              </span>
                            </div>
                            <div className='flex items-center gap-2'>
                              <Badge variant={saleReturn.status === 'completed' ? 'secondary' : 'outline'}>
                                {saleReturn.status}
                              </Badge>
                              <span className='font-medium'>
                                {formatMoney(saleReturn.total, selectedSale.currency)}
                              </span>
                            </div>
                          </div>
                          <div className='mt-3 flex flex-col gap-2'>
                            {saleReturn.refunds.map(refund => (
                              <div
                                key={refund.id}
                                className='flex flex-wrap items-center justify-between gap-2 border-t pt-2 text-sm'
                              >
                                <div className='flex flex-col gap-1'>
                                  <span>
                                    {refund.refund_number} · {refund.method.replaceAll('_', ' ')}
                                  </span>
                                  <span className='text-muted-foreground text-xs'>
                                    {refund.reference ? `Reference ${refund.reference} · ` : ''}
                                    {refund.status}
                                  </span>
                                </div>
                                <div className='flex items-center gap-2'>
                                  <span>{formatMoney(refund.amount, selectedSale.currency)}</span>
                                  {refund.status === 'pending' && (
                                    <Button
                                      size='sm'
                                      variant='outline'
                                      onClick={() => {
                                        setRefundToComplete(refund)
                                        setRefundReference('')
                                        setRefundReferenceError(null)
                                      }}
                                      disabled={actionInProgress !== null}
                                    >
                                      Complete
                                    </Button>
                                  )}
                                </div>
                              </div>
                            ))}
                          </div>
                        </div>
                      ))
                    )}
                    {pendingRefunds.length > 0 && (
                      <p className='text-muted-foreground text-xs'>
                        Complete each pending refund only after the cash or provider transfer has been processed.
                      </p>
                    )}
                  </CardContent>
                </Card>

                <div className='bg-popover sticky bottom-0 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t px-4 py-3'>
                  {selectedSale.source === 'marketplace' && selectedSale.status === 'pending' && (
                    <>
                      <Button
                        onClick={() => {
                          setPaymentMethod('cash')
                          setPaymentReference('')
                          setIsPaymentDialogOpen(true)
                        }}
                        disabled={actionInProgress !== null}
                      >
                        <CircleDollarSign data-icon='inline-start' /> Mark paid
                      </Button>
                      <Button
                        variant='destructive'
                        onClick={() => setIsCancelDialogOpen(true)}
                        disabled={actionInProgress !== null}
                      >
                        Cancel website order
                      </Button>
                    </>
                  )}
                  {selectedSale.cashier && (
                    <span className='text-muted-foreground flex items-center gap-2 text-sm'>
                      <Clock3 /> Processed by {selectedSale.cashier.name}
                    </span>
                  )}
                </div>
              </>
            ) : (
              <p className='text-muted-foreground text-sm'>Select an order to view its details.</p>
            )}
          </div>
        </SheetContent>
      </Sheet>

      <Dialog open={isPaymentDialogOpen} onOpenChange={setIsPaymentDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Record payment</DialogTitle>
            <DialogDescription>
              Confirm the verified payment method for this website order. This records the full outstanding order total
              as paid.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={event => void submitPayment(event)} className='flex flex-col gap-5'>
            <FieldGroup>
              <Field>
                <FieldLabel htmlFor='mark-paid-method'>Payment method</FieldLabel>
                <Select
                  value={paymentMethod}
                  onValueChange={value => {
                    if (value === 'cash' || value === 'mobile_money' || value === 'card') setPaymentMethod(value)
                  }}
                >
                  <SelectTrigger id='mark-paid-method' className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      <SelectItem value='cash'>Cash</SelectItem>
                      <SelectItem value='mobile_money'>Mobile money</SelectItem>
                      <SelectItem value='card'>Card</SelectItem>
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='mark-paid-reference'>Payment reference</FieldLabel>
                <Input
                  id='mark-paid-reference'
                  value={paymentReference}
                  onChange={event => setPaymentReference(event.target.value)}
                  placeholder='Optional transaction reference'
                />
              </Field>
            </FieldGroup>
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setIsPaymentDialogOpen(false)}>
                Back
              </Button>
              <Button type='submit' disabled={actionInProgress !== null}>
                {actionInProgress === 'mark-paid' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                Confirm payment
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={isCancelDialogOpen} onOpenChange={setIsCancelDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Cancel this website order?</DialogTitle>
            <DialogDescription>
              The order will be cancelled and reserved stock restored. This cannot be undone from this screen.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant='outline' onClick={() => setIsCancelDialogOpen(false)}>
              Keep order
            </Button>
            <Button
              variant='destructive'
              disabled={!selectedSale || actionInProgress !== null}
              onClick={() => {
                if (!selectedSale) return
                void runSaleAction('cancel', () => cancelSale(selectedSale.id), 'Website order cancelled.').then(
                  succeeded => {
                    if (succeeded) setIsCancelDialogOpen(false)
                  }
                )
              }}
            >
              {actionInProgress === 'cancel' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
              Confirm cancellation
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={isReturnDialogOpen} onOpenChange={setIsReturnDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>Start a return</DialogTitle>
            <DialogDescription>
              Select the item quantities and whether each item can be returned to available stock.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={event => void submitReturn(event)} className='flex flex-col gap-5'>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field>
                <FieldLabel htmlFor='return-reason'>Reason</FieldLabel>
                <Select
                  value={returnReason}
                  onValueChange={value => {
                    if (value) setReturnReason(value)
                  }}
                >
                  <SelectTrigger id='return-reason' className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {returnReasons.map(reason => (
                        <SelectItem key={reason.value} value={reason.value}>
                          {reason.label}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='return-method'>Refund method</FieldLabel>
                <Select
                  value={refundMethod}
                  onValueChange={value => {
                    if (value === 'cash' || value === 'mobile_money' || value === 'card') setRefundMethod(value)
                  }}
                >
                  <SelectTrigger id='return-method' className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {selectedSale?.payment_method !== 'online' && <SelectItem value='cash'>Cash</SelectItem>}
                      <SelectItem value='mobile_money'>Mobile money</SelectItem>
                      <SelectItem value='card'>Card</SelectItem>
                    </SelectGroup>
                  </SelectContent>
                </Select>
                {selectedSale?.payment_method === 'online' && (
                  <FieldDescription>Cash refunds are not allowed for online payments.</FieldDescription>
                )}
              </Field>
            </FieldGroup>
            <Field>
              <FieldLabel htmlFor='return-notes'>Notes</FieldLabel>
              <Textarea
                id='return-notes'
                value={returnNotes}
                onChange={event => setReturnNotes(event.target.value)}
                maxLength={2000}
                placeholder='Add inspection details or customer comments'
              />
            </Field>
            <FieldSet className='gap-3'>
              <FieldLegend variant='label'>Items to return</FieldLegend>
              <div className='flex flex-col gap-3'>
                {(selectedSale?.items ?? []).map(item => {
                  const available = selectedSale ? availableReturnQuantity(selectedSale, item.id, item.quantity) : 0
                  const draft = returnLines[item.id] ?? { quantity: '0', restock: true }

                  return (
                    <div
                      key={item.id}
                      className='grid gap-3 rounded-lg border p-3 sm:grid-cols-[minmax(0,1fr)_112px_auto] sm:items-center'
                    >
                      <div className='flex min-w-0 flex-col gap-1'>
                        <span className='truncate font-medium'>{item.product_name}</span>
                        <span className='text-muted-foreground text-xs'>
                          {available.toLocaleString('en-GH')} available to return ·{' '}
                          {formatMoney(item.unit_price, selectedSale?.currency ?? 'GHS')} each
                        </span>
                      </div>
                      <Field>
                        <FieldLabel htmlFor={`return-quantity-${item.id}`} className='text-xs'>
                          Quantity
                        </FieldLabel>
                        <Input
                          id={`return-quantity-${item.id}`}
                          type='number'
                          min='0'
                          max={available}
                          step='0.001'
                          value={draft.quantity}
                          disabled={available === 0}
                          onChange={event =>
                            setReturnLines(current => ({
                              ...current,
                              [item.id]: { ...draft, quantity: event.target.value }
                            }))
                          }
                        />
                      </Field>
                      <Field orientation='horizontal' className='items-center sm:pt-5'>
                        <Checkbox
                          id={`return-restock-${item.id}`}
                          checked={draft.restock}
                          onCheckedChange={checked =>
                            setReturnLines(current => ({
                              ...current,
                              [item.id]: { ...draft, restock: checked === true }
                            }))
                          }
                        />
                        <FieldLabel htmlFor={`return-restock-${item.id}`}>Restock</FieldLabel>
                      </Field>
                    </div>
                  )
                })}
              </div>
            </FieldSet>
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setIsReturnDialogOpen(false)}>
                Back
              </Button>
              <Button type='submit' disabled={actionInProgress !== null}>
                {actionInProgress === 'create-return' && (
                  <LoaderCircle className='animate-spin' data-icon='inline-start' />
                )}
                Record return
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={refundToComplete !== null}
        onOpenChange={open => {
          if (!open) {
            setRefundToComplete(null)
            setRefundReference('')
            setRefundReferenceError(null)
          }
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Complete refund</DialogTitle>
            <DialogDescription>
              {selectedSale?.payment_method === 'online'
                ? 'This asks the configured payment provider to process or retry the refund.'
                : refundToComplete?.method === 'cash'
                  ? 'Confirm that the cash refund has been handed to the customer.'
                  : 'Confirm that the external transfer has been processed and record its reference.'}
            </DialogDescription>
          </DialogHeader>
          {refundToComplete && (
            <form onSubmit={event => void submitRefundCompletion(event)} className='flex flex-col gap-5'>
              <div className='bg-muted/30 rounded-lg border p-3 text-sm'>
                <div className='flex items-center justify-between gap-2'>
                  <span>{refundToComplete.refund_number}</span>
                  <span className='font-medium'>
                    {formatMoney(refundToComplete.amount, selectedSale?.currency ?? 'GHS')}
                  </span>
                </div>
                <p className='text-muted-foreground mt-1'>{refundToComplete.method.replaceAll('_', ' ')}</p>
              </div>
              {selectedSale?.payment_method !== 'online' &&
                refundToComplete.method !== 'cash' &&
                refundToComplete.method !== 'loyalty_points' && (
                  <Field>
                    <FieldLabel htmlFor='refund-reference'>Transfer reference</FieldLabel>
                    <Input
                      id='refund-reference'
                      value={refundReference}
                      aria-invalid={Boolean(refundReferenceError)}
                      onChange={event => {
                        setRefundReference(event.target.value)
                        setRefundReferenceError(null)
                      }}
                      placeholder='Provider transaction or receipt reference'
                    />
                    {refundReferenceError && (
                      <FieldDescription className='text-destructive'>{refundReferenceError}</FieldDescription>
                    )}
                  </Field>
                )}
              <DialogFooter>
                <Button type='button' variant='outline' onClick={() => setRefundToComplete(null)}>
                  Back
                </Button>
                <Button type='submit' disabled={actionInProgress !== null}>
                  {actionInProgress === `refund-${refundToComplete.id}` && (
                    <LoaderCircle className='animate-spin' data-icon='inline-start' />
                  )}
                  Confirm refund
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </div>
  )
}

export default SalesPage
