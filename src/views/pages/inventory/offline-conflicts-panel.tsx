'use client'

import { useCallback, useEffect, useState } from 'react'

import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import ProductImage from '@/components/product-image'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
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

  const resolveConflict = async (conflict: OfflineStockConflict) => {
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
  }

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
        <div className='overflow-x-auto'>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Sale</TableHead>
                <TableHead>Product</TableHead>
                <TableHead>Location</TableHead>
                <TableHead className='text-right'>Sold</TableHead>
                <TableHead className='text-right'>Available</TableHead>
                <TableHead className='text-right'>Shortfall</TableHead>
                <TableHead>Review note / action</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {conflicts.map(conflict => (
                <TableRow key={conflict.id}>
                  <TableCell>
                    <p className='font-medium'>{conflict.sale?.sale_number ?? `Sale ${conflict.sale_id}`}</p>
                    <p className='text-muted-foreground text-xs'>{conflict.sale?.client_completed_at?.slice(0, 10) ?? 'Date unavailable'}</p>
                  </TableCell>
                  <TableCell>
                    <div className='flex items-center gap-3'>
                      <ProductImage
                        name={conflict.product?.name ?? `Product ${conflict.product_id}`}
                        src={conflict.product?.media?.find(media => media.media_type === 'image')?.url}
                        alt={conflict.product?.media?.find(media => media.media_type === 'image')?.alt_text}
                        className='size-10 rounded'
                        iconClassName='size-5'
                      />
                      <div>
                        <p>{conflict.product?.name ?? `Product ${conflict.product_id}`}</p>
                        <p className='text-muted-foreground text-xs'>
                          {conflict.variant?.sku ?? conflict.product?.sku ?? ''}
                        </p>
                      </div>
                    </div>
                  </TableCell>
                  <TableCell>{conflict.location?.name ?? `Location ${conflict.store_location_id}`}</TableCell>
                  <TableCell className='text-right font-mono tabular-nums'>{quantity(conflict.quantity_sold)}</TableCell>
                  <TableCell className='text-right font-mono tabular-nums'>{quantity(conflict.available_before)}</TableCell>
                  <TableCell className='text-right'><Badge variant='destructive'>{quantity(conflict.shortfall)}</Badge></TableCell>
                  <TableCell className='min-w-64'>
                    {conflict.status === 'open' ? (
                      <div className='flex items-center gap-2'>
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
                      <div>
                        <Badge variant='secondary'>Resolved</Badge>
                        <p className='mt-1 text-xs'>{conflict.resolution_note ?? 'No note'}</p>
                        <p className='text-muted-foreground text-xs'>
                          {conflict.resolver?.name ? `By ${conflict.resolver.name}` : ''}
                          {conflict.resolved_at ? ` · ${conflict.resolved_at.slice(0, 10)}` : ''}
                        </p>
                      </div>
                    )}
                  </TableCell>
                </TableRow>
              ))}
              {!conflicts.length && (
                <TableRow>
                  <TableCell colSpan={7} className='text-muted-foreground h-20 text-center'>
                    {loading ? <Skeleton className='mx-auto h-5 w-44' /> : status === 'open' ? 'No stock conflicts need review.' : 'No resolved conflicts in this page.'}
                  </TableCell>
                </TableRow>
              )}
            </TableBody>
          </Table>
        </div>
        {lastPage > 1 && (
          <div className='flex items-center justify-between'>
            <p className='text-muted-foreground text-sm'>Page {page} of {lastPage}</p>
            <div className='flex gap-2'>
              <Button variant='outline' size='sm' disabled={page <= 1 || loading} onClick={() => setPage(current => current - 1)}>Previous</Button>
              <Button variant='outline' size='sm' disabled={page >= lastPage || loading} onClick={() => setPage(current => current + 1)}>Next</Button>
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  )
}

export default OfflineConflictsPanel
