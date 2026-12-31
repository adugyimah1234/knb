'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'

import { toast } from 'sonner'
import { getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import ProductImage from '@/components/product-image'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { getOfflineStockConflicts, resolveOfflineStockConflict, type OfflineStockConflict } from '@/lib/offline-conflicts-api'

type Props = {
  onError: (error: unknown) => void
}

const quantity = (value: string) =>
  Number(value).toLocaleString('en-GH', { maximumFractionDigits: 3 })

const OfflineConflictsPanel = ({ onError }: Props) => {
  const [status, setStatus] = useState<OfflineStockConflict['status']>('open')
  const [conflicts, setConflicts] = useState<OfflineStockConflict[]>([])
  const [notes, setNotes] = useState<Record<number, string>>({})
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [loading, setLoading] = useState(true)
  const [savingId, setSavingId] = useState<number | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)

  const loadConflicts = useCallback(async () => {
    setLoading(true)
    setError(null)

    try {
      const response = await getOfflineStockConflicts(status, page)

      setConflicts(response.data)
      setLastPage(response.last_page)
      setTotal(response.total)
    } catch (requestError) {
      onError(requestError)
      setError(requestError instanceof Error ? requestError.message : 'Offline stock conflicts could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [onError, page, status])

  useEffect(() => {
    void Promise.resolve().then(loadConflicts)
  }, [loadConflicts, reloadKey])

  const resolveConflict = useCallback(async (conflict: OfflineStockConflict) => {
    const note = notes[conflict.id]?.trim()

    if (!note) {
      setError('Add a resolution note explaining the review before resolving this conflict.')

      return
    }

    setSavingId(conflict.id)
    setError(null)

    try {
      await resolveOfflineStockConflict(conflict.id, note)
      toast.success(`Stock conflict for ${conflict.product?.name ?? 'product'} marked reviewed.`)
      setNotes(current => {
        const next = { ...current }

        delete next[conflict.id]

        return next
      })
      setReloadKey(current => current + 1)
    } catch (requestError) {
      onError(requestError)
      setError(requestError instanceof Error ? requestError.message : 'The stock conflict could not be resolved.')
    } finally {
      setSavingId(null)
    }
  }, [notes, onError])

  const columns = useMemo<ColumnDef<OfflineStockConflict>[]>(() => [
    {
      accessorKey: 'sale.sale_number',
      header: 'Sale',
      cell: ({ row }) => (
        <div>
          <p className='font-medium'>{row.original.sale?.sale_number ?? `Sale ${row.original.sale_id}`}</p>
          <p className='text-muted-foreground text-xs'>{row.original.sale?.client_completed_at?.slice(0, 10) ?? 'Date unavailable'}</p>
        </div>
      )
    },
    {
      id: 'product',
      header: 'Product',
      cell: ({ row }) => (
        <div className='flex items-center gap-3'>
          <ProductImage
            name={row.original.product?.name ?? `Product ${row.original.product_id}`}
            src={row.original.product?.media?.find(media => media.media_type === 'image')?.url}
            alt={row.original.product?.media?.find(media => media.media_type === 'image')?.alt_text}
            className='size-10 rounded'
            iconClassName='size-5'
          />
          <div>
            <p>{row.original.product?.name ?? `Product ${row.original.product_id}`}</p>
            <p className='text-muted-foreground text-xs'>{row.original.variant?.sku ?? row.original.product?.sku ?? ''}</p>
          </div>
        </div>
      )
    },
    {
      id: 'location',
      header: 'Location',
      accessorFn: conflict => conflict.location?.name ?? `Location ${conflict.store_location_id}`
    },
    {
      accessorKey: 'quantity_sold',
      header: 'Sold',
      cell: ({ row }) => <span className='font-mono tabular-nums'>{quantity(row.original.quantity_sold)}</span>
    },
    {
      accessorKey: 'available_before',
      header: 'Available',
      cell: ({ row }) => <span className='font-mono tabular-nums'>{quantity(row.original.available_before)}</span>
    },
    {
      accessorKey: 'shortfall',
      header: 'Shortfall',
      cell: ({ row }) => <Badge variant='destructive'>{quantity(row.original.shortfall)}</Badge>
    },
    {
      id: 'resolution',
      header: 'Review note / action',
      cell: ({ row }) => {
        const conflict = row.original

        return conflict.status === 'open' ? (
          <div className='flex min-w-64 items-center gap-2'>
            <Input
              aria-label={`Resolution note for ${conflict.product?.name ?? 'stock conflict'}`}
              placeholder='Document review'
              value={notes[conflict.id] ?? ''}
              maxLength={2000}
              onChange={event => setNotes(current => ({ ...current, [conflict.id]: event.target.value }))}
            />
            <Button
              size='sm'
              onClick={() => void resolveConflict(conflict)}
              disabled={savingId === conflict.id || !notes[conflict.id]?.trim()}
            >
              {savingId === conflict.id ? 'Saving…' : 'Resolve'}
            </Button>
          </div>
        ) : (
          <div className='min-w-64'>
            <Badge variant='secondary'>Resolved</Badge>
            <p className='mt-1 text-xs'>{conflict.resolution_note ?? 'No note'}</p>
            <p className='text-muted-foreground text-xs'>
              {conflict.resolver?.name ? `By ${conflict.resolver.name}` : ''}
              {conflict.resolved_at ? ` · ${conflict.resolved_at.slice(0, 10)}` : ''}
            </p>
          </div>
        )
      }
    }
  ], [notes, resolveConflict, savingId])

  const table = useReactTable({
    data: conflicts,
    columns,
    getRowId: conflict => String(conflict.id),
    getCoreRowModel: getCoreRowModel(),
    manualPagination: true,
    pageCount: lastPage,
    enableSorting: false,
    state: { pagination: { pageIndex: page - 1, pageSize: 50 } }
  })

  return (
    <Card>
      <CardHeader>
        <CardTitle>Offline-sale stock conflicts</CardTitle>
        <CardDescription>
          Offline orders are recorded using their saved catalog snapshot even when stock is insufficient. Review each quantity variance and document your decision.
        </CardDescription>
      </CardHeader>
      <CardContent className='flex flex-col gap-4'>
        <Alert>
          <AlertTitle>Resolving records the review only</AlertTitle>
          <AlertDescription>
            This action does not change stock. Make any required adjustment or transfer through the normal inventory workflow.
          </AlertDescription>
        </Alert>
        {error && (
          <Alert variant='destructive'>
            <AlertTitle>Conflict review needs attention</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        <div className='flex flex-wrap items-end justify-between gap-3'>
          <div className='w-full sm:max-w-56'>
            <label htmlFor='offline-conflict-status' className='mb-2 block text-sm font-medium'>Review status</label>
            <Select
              value={status}
              onValueChange={value => {
                if (value === 'open' || value === 'resolved') {
                  setPage(1)
                  setStatus(value)
                }
              }}
            >
              <SelectTrigger id='offline-conflict-status' className='w-full'>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectGroup>
                  <SelectItem value='open'>Needs review</SelectItem>
                  <SelectItem value='resolved'>Resolved history</SelectItem>
                </SelectGroup>
              </SelectContent>
            </Select>
          </div>
          <p className='text-muted-foreground text-sm'>{total.toLocaleString()} {status} record{total === 1 ? '' : 's'}</p>
        </div>
        <DataTableShell
          table={table}
          loading={loading}
          rowCount={total}
          enableRowSelection={false}
          emptyState={status === 'open' ? 'No stock conflicts need review.' : 'No resolved conflicts in this page.'}
          pagination={{
            pageIndex: page - 1,
            pageCount: lastPage,
            pageSize: 50,
            rowCount: total,
            onPageChange: pageIndex => setPage(pageIndex + 1)
          }}
          getHeaderCellProps={header => ({
            className: ['quantity_sold', 'available_before', 'shortfall'].includes(header.column.id) ? 'text-right' : undefined
          })}
          getBodyCellProps={cell => ({
            className: ['quantity_sold', 'available_before', 'shortfall'].includes(cell.column.id) ? 'text-right' : undefined
          })}
        />
      </CardContent>
    </Card>
  )
}

export default OfflineConflictsPanel
