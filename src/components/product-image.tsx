import { Package } from 'lucide-react'

import { cn } from '@/lib/utils'

type ProductImageProps = {
  name: string
  src?: string | null
  alt?: string | null
  className?: string
  iconClassName?: string
}

const withCacheBust = (url: string) => {
  if (!url) return url
  const marker = url.includes('?') ? '&' : '?'
  return `${url}${marker}v=${encodeURIComponent(url.slice(url.lastIndexOf('/') + 1))}`
}

const ProductImage = ({ name, src, alt, className, iconClassName }: ProductImageProps) => (
  <div
    role='img'
    aria-label={`${name} product image`}
    className={cn(
      'relative isolate flex aspect-square shrink-0 items-center justify-center overflow-hidden rounded-md border border-primary/15 bg-gradient-to-br from-primary/10 via-muted to-primary/5 text-primary',
      className
    )}
  >
    <span aria-hidden='true' className='absolute -top-1/4 -right-1/4 size-3/4 rounded-full bg-primary/10 blur-2xl' />
    <span aria-hidden='true' className='absolute bottom-0 left-0 size-2/3 rounded-full bg-primary/10 blur-xl' />
    <span aria-hidden='true' className='absolute inset-2 rounded border border-primary/10' />
    <Package aria-hidden='true' strokeWidth={1.25} className={cn('relative size-9 text-primary/70', iconClassName)} />
    <span aria-hidden='true' className='absolute right-2 bottom-1.5 text-[9px] font-semibold tracking-[0.18em] text-primary/55'>
      RP
    </span>
    {src && (
      <img
        src={withCacheBust(src)}
        alt={alt ?? ''}
        aria-hidden='true'
        loading='lazy'
        decoding='async'
        onError={event => event.currentTarget.remove()}
        className='absolute inset-0 size-full object-cover'
      />
    )}
  </div>
)

export default ProductImage
