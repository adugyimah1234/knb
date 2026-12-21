'use client'

import { useCallback, useEffect, useState } from 'react'

import { Check, Star, X } from 'lucide-react'
import { toast } from 'sonner'

import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { getProductReviews, moderateProductReview, type ProductReview } from '@/lib/catalog-inventory-api'

type Props = {
  open: boolean
  onOpenChange: (open: boolean) => void
}

const ProductReviewManager = ({ open, onOpenChange }: Props) => {
  const [status, setStatus] = useState<'all' | ProductReview['status']>('pending')
  const [reviews, setReviews] = useState<ProductReview[]>([])
  const [loading, setLoading] = useState(false)
  const [savingId, setSavingId] = useState<number | null>(null)

  const load = useCallback(async () => {
    try {
      const result = await getProductReviews(status)

      setReviews(result.data)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not load product reviews.')
    } finally {
      setLoading(false)
    }
  }, [status])

  useEffect(() => {
    // Load the selected review queue when the dialog opens or filter changes.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (open) void load()
  }, [load, open])

  const moderate = async (review: ProductReview, nextStatus: 'approved' | 'rejected') => {
    setSavingId(review.id)

    try {
      await moderateProductReview(review.id, nextStatus)
      await load()
      toast.success(`Review ${nextStatus}.`)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update review.')
    } finally {
      setSavingId(null)
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
        <DialogHeader>
          <DialogTitle>Product reviews</DialogTitle>
          <DialogDescription>Approve or reject customer reviews before they appear on the storefront.</DialogDescription>
        </DialogHeader>
        <div className='flex justify-end'>
          <Select value={status} onValueChange={value => {
            setLoading(true)
            if (value) setStatus(value as typeof status)
          }}>
            <SelectTrigger className='w-44'><SelectValue /></SelectTrigger>
            <SelectContent><SelectGroup><SelectItem value='pending'>Pending review</SelectItem><SelectItem value='approved'>Approved</SelectItem><SelectItem value='rejected'>Rejected</SelectItem><SelectItem value='all'>All reviews</SelectItem></SelectGroup></SelectContent>
          </Select>
        </div>
        <div className='flex flex-col divide-y rounded-md border'>
          {loading && Array.from({ length: 3 }, (_, index) => <Skeleton key={index} className='m-3 h-24' />)}
          {!loading && reviews.map(review => (
            <article key={review.id} className='flex flex-col gap-3 p-4'>
              <div className='flex flex-wrap items-start justify-between gap-3'>
                <div>
                  <p className='font-medium'>{review.product?.name ?? 'Product'} <span className='text-muted-foreground'>· {review.product?.sku ?? '—'}</span></p>
                  <p className='text-sm text-muted-foreground'>{review.customer?.name ?? review.reviewer_name ?? 'Guest'} · {new Date(review.created_at).toLocaleDateString()}</p>
                </div>
                <div className='flex items-center gap-1'><Star />{review.rating}/5 <Badge variant={review.status === 'approved' ? 'default' : 'secondary'}>{review.status}</Badge></div>
              </div>
              {review.title && <p className='font-medium'>{review.title}</p>}
              {review.body && <p className='whitespace-pre-wrap text-sm'>{review.body}</p>}
              {review.status === 'pending' && <div className='flex justify-end gap-2'>
                <Button size='sm' variant='outline' disabled={savingId === review.id} onClick={() => void moderate(review, 'rejected')}><X data-icon='inline-start' />Reject</Button>
                <Button size='sm' disabled={savingId === review.id} onClick={() => void moderate(review, 'approved')}><Check data-icon='inline-start' />Approve</Button>
              </div>}
            </article>
          ))}
          {!loading && !reviews.length && <p className='p-8 text-center text-sm text-muted-foreground'>No reviews in this view.</p>}
        </div>
      </DialogContent>
    </Dialog>
  )
}

export default ProductReviewManager
