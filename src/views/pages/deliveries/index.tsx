'use client'

import { useEffect, useState } from 'react'

import {
  AlertCircle,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock3,
  LoaderCircle,
  MapPin,
  PackageCheck,
  Phone,
  RefreshCw,
  Truck,
} from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import {
  ApiError,
  clearAccessToken,
  getAccessToken,
  getAuthenticatedUser,
  getDeliveryShipments,
  updateSaleDelivery,
  type DeliveryStatus,
  type SaleRecord,
} from '@/lib/retail-api'

const nextStatus: Record<DeliveryStatus, DeliveryStatus | null> = {
  pending: 'packed',
  packed: 'out_for_delivery',
  out_for_delivery: 'delivered',
  delivered: null,
}

const statusLabel: Record<DeliveryStatus, string> = {
  pending: 'Ready to prepare',
  packed: 'Packed',
  out_for_delivery: 'Out for delivery',
  delivered: 'Delivered',
}

const actionLabel: Record<Exclude<DeliveryStatus, 'delivered'>, string> = {
  pending: 'Mark as packed',
  packed: 'Dispatch order',
  out_for_delivery: 'Confirm delivery',
}

type DeliveryDraft = { carrier: string; tracking: string }

const formatDate = (value: string) =>
  new Intl.DateTimeFormat('en-GH', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(value))

const getAddress = (sale: SaleRecord) => {
  const address = sale.addresses?.find(item => item.address_type === 'shipping' || item.address_type === 'delivery')
    ?? sale.addresses?.[0]

  if (!address) return null

  return [
    address.address_line_1,
    address.address_line_2,
    address.city,
    address.state,
    address.postcode,
    address.country,
  ].filter(Boolean).join(', ')
}

const DeliveriesPage = () => {
  const router = useRouter()
  const user = getAuthenticatedUser()
  const isRider = user?.role === 'rider'
  const [shipments, setShipments] = useState<SaleRecord[]>([])
  const [page, setPage] = useState(1)
  const [refreshKey, setRefreshKey] = useState(0)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [drafts, setDrafts] = useState<Record<number, DeliveryDraft>>({})
  const [updatingId, setUpdatingId] = useState<number | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  useEffect(() => {
    let active = true

    if (!getAccessToken()) {
      router.replace('/pages/auth/login')

      return () => {
        active = false
      }
    }

    getDeliveryShipments(page)
      .then(result => {
        if (!active) return

        setShipments(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLoadError(null)
        setDrafts(current => {
        const next = { ...current }

        for (const sale of result.data) {
          next[sale.id] ??= {
            carrier: sale.carrier_name ?? '',
            tracking: sale.carrier_tracking_number ?? '',
          }
        }

        return next
      })
      })
      .catch(error => {
        if (!active) return

        if (error instanceof ApiError && error.status === 401) {
          clearAccessToken()
          router.replace('/pages/auth/login')

          return
        }

        setLoadError(error instanceof Error ? error.message : 'Unable to load delivery assignments.')
      })
      .finally(() => {
        if (active) setIsLoading(false)
      })

    return () => {
      active = false
    }
  }, [page, refreshKey, router])

  const refreshShipments = () => {
    setIsLoading(true)
    setRefreshKey(value => value + 1)
  }

  const updateStatus = async (sale: SaleRecord) => {
    if (!sale.delivery_status) return

    const status = nextStatus[sale.delivery_status]

    if (!status) return

    const draft = drafts[sale.id] ?? { carrier: sale.carrier_name ?? '', tracking: sale.carrier_tracking_number ?? '' }

    if (status === 'out_for_delivery' && (!draft.carrier.trim() || !draft.tracking.trim())) {
      toast.error('Enter a carrier and tracking number before dispatch.')

      return
    }

    setUpdatingId(sale.id)

    try {
      const updated = await updateSaleDelivery(sale.id, {
        delivery_status: status,
        ...(status === 'out_for_delivery'
          ? {
              carrier_name: draft.carrier.trim(),
              carrier_tracking_number: draft.tracking.trim(),
            }
          : {}),
      })

      setShipments(current => current.map(item => item.id === updated.id ? updated : item))
      toast.success(`Order ${sale.sale_number} updated: ${statusLabel[status]}.`)
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        clearAccessToken()
        router.replace('/pages/auth/login')

        return
      }

      toast.error(error instanceof Error ? error.message : 'The delivery status could not be updated.')
    } finally {
      setUpdatingId(null)
    }
  }

  const heading = isRider ? 'My deliveries' : 'Delivery operations'

  const description = isRider
    ? 'Your assigned orders, delivery details, and the next action for each shipment.'
    : 'Track and update shipments assigned to the delivery team.'

  return (
    <div className='flex flex-col gap-6 pb-10'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <p className='mb-2 flex items-center gap-2 text-xs font-medium text-muted-foreground'>
            <span className='size-2 rounded-full bg-primary' />
            Store operations <span aria-hidden='true'>/</span> Delivery
          </p>
          <h1 className='font-heading text-3xl font-semibold tracking-tight sm:text-4xl'>{heading}</h1>
          <p className='mt-1.5 text-sm text-muted-foreground'>{description}</p>
        </div>
        <Button variant='outline' onClick={refreshShipments} disabled={isLoading}>
          {isLoading ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
          Refresh
        </Button>
      </div>

      {loadError && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Could not load deliveries</AlertTitle>
          <AlertDescription>{loadError}</AlertDescription>
        </Alert>
      )}

      {isLoading && shipments.length === 0 ? (
        <div className='grid gap-4 lg:grid-cols-2'>
          {[0, 1, 2, 3].map(item => (
            <Card key={item}>
              <CardHeader>
                <Skeleton className='h-5 w-40' />
                <Skeleton className='h-4 w-56' />
              </CardHeader>
              <CardContent className='flex flex-col gap-3'>
                <Skeleton className='h-12 w-full' />
                <Skeleton className='h-10 w-full' />
              </CardContent>
            </Card>
          ))}
        </div>
      ) : shipments.length === 0 ? (
        <Card>
          <CardContent className='flex min-h-72 flex-col items-center justify-center gap-2 text-center'>
            <PackageCheck aria-hidden='true' className='size-8 text-muted-foreground' />
            <p className='font-medium'>No deliveries assigned</p>
            <p className='max-w-md text-sm text-muted-foreground'>
              {isRider
                ? 'New shipments will appear here when a manager assigns them to you.'
                : 'Delivery orders will appear here when they are ready to be fulfilled.'}
            </p>
          </CardContent>
        </Card>
      ) : (
        <>
          <div className='grid gap-4 lg:grid-cols-2'>
            {shipments.map(sale => {
              const status = sale.delivery_status
              const next = status ? nextStatus[status] : null
              const draft = drafts[sale.id] ?? { carrier: sale.carrier_name ?? '', tracking: sale.carrier_tracking_number ?? '' }
              const address = getAddress(sale)
              const addressPhone = sale.addresses?.find(item => item.address_type === 'shipping' || item.address_type === 'delivery')?.phone

              return (
                <Card key={sale.id} className='h-full'>
                  <CardHeader className='border-b'>
                    <div className='flex flex-wrap items-start justify-between gap-3'>
                      <div className='min-w-0'>
                        <CardTitle className='truncate'>{sale.sale_number}</CardTitle>
                        <CardDescription className='mt-1 flex items-center gap-1.5'>
                          <Clock3 aria-hidden='true' className='size-3.5 shrink-0' />
                          {formatDate(sale.created_at)}
                        </CardDescription>
                      </div>
                      {status && <Badge variant={status === 'delivered' ? 'default' : 'outline'}>{statusLabel[status]}</Badge>}
                    </div>
                  </CardHeader>
                  <CardContent className='flex flex-col gap-4'>
                    <div>
                      <p className='font-medium'>{sale.customer_name || sale.customer?.name || 'Storefront customer'}</p>
                      {(addressPhone || sale.customer_phone || sale.customer?.phone) && (
                        <a
                          href={`tel:${addressPhone || sale.customer_phone || sale.customer?.phone}`}
                          className='mt-1 inline-flex items-center gap-1.5 text-sm text-primary hover:underline'
                        >
                          <Phone aria-hidden='true' className='size-3.5' />
                          {addressPhone || sale.customer_phone || sale.customer?.phone}
                        </a>
                      )}
                    </div>

                    {address && (
                      <div className='flex items-start gap-2 rounded-lg bg-muted/60 p-3 text-sm'>
                        <MapPin aria-hidden='true' className='mt-0.5 size-4 shrink-0 text-muted-foreground' />
                        <span>{address}</span>
                      </div>
                    )}

                    {(sale.carrier_name || sale.carrier_tracking_number) && (
                      <div className='flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground'>
                        {sale.carrier_name && <span className='inline-flex items-center gap-1.5'><Truck className='size-3.5' />{sale.carrier_name}</span>}
                        {sale.carrier_tracking_number && <span>Tracking: <span className='font-medium text-foreground'>{sale.carrier_tracking_number}</span></span>}
                      </div>
                    )}

                    {status === 'packed' && (
                      <div className='grid gap-3 sm:grid-cols-2'>
                        <label className='grid gap-1.5 text-xs font-medium text-muted-foreground' htmlFor={`carrier-${sale.id}`}>
                          Carrier
                          <Input
                            id={`carrier-${sale.id}`}
                            value={draft.carrier}
                            onChange={event => setDrafts(current => ({
                              ...current,
                              [sale.id]: { ...draft, carrier: event.target.value },
                            }))}
                            placeholder='Courier or delivery service'
                          />
                        </label>
                        <label className='grid gap-1.5 text-xs font-medium text-muted-foreground' htmlFor={`tracking-${sale.id}`}>
                          Tracking number
                          <Input
                            id={`tracking-${sale.id}`}
                            value={draft.tracking}
                            onChange={event => setDrafts(current => ({
                              ...current,
                              [sale.id]: { ...draft, tracking: event.target.value },
                            }))}
                            placeholder='Shipment reference'
                          />
                        </label>
                      </div>
                    )}

                    <div className='flex flex-wrap items-center justify-between gap-3 border-t pt-4'>
                      <span className='text-sm text-muted-foreground'>
                        {next ? `Next: ${statusLabel[next]}` : 'Delivery complete'}
                      </span>
                      {next ? (
                        <Button
                          size='sm'
                          onClick={() => void updateStatus(sale)}
                          disabled={updatingId === sale.id}
                        >
                          {updatingId === sale.id
                            ? <LoaderCircle className='animate-spin' data-icon='inline-start' />
                            : next === 'delivered'
                              ? <CheckCircle2 data-icon='inline-start' />
                              : <PackageCheck data-icon='inline-start' />}
                          {actionLabel[status as Exclude<DeliveryStatus, 'delivered'>]}
                        </Button>
                      ) : (
                        <Badge variant='secondary'>Completed</Badge>
                      )}
                    </div>
                  </CardContent>
                </Card>
              )
            })}
          </div>

          <div className='flex items-center justify-between gap-3 border-t pt-4'>
            <p className='text-sm text-muted-foreground'>
              Showing {Math.min((page - 1) * 25 + 1, total)}–{Math.min(page * 25, total)} of {total} shipments
            </p>
            <div className='flex gap-2'>
              <Button variant='outline' size='sm' disabled={page <= 1 || isLoading} onClick={() => {
                setIsLoading(true)
                setPage(value => value - 1)
              }}>
                <ChevronLeft data-icon='inline-start' />
                Previous
              </Button>
              <Button variant='outline' size='sm' disabled={page >= lastPage || isLoading} onClick={() => {
                setIsLoading(true)
                setPage(value => value + 1)
              }}>
                Next
                <ChevronRight data-icon='inline-end' />
              </Button>
            </div>
          </div>
        </>
      )}
    </div>
  )
}

export default DeliveriesPage
