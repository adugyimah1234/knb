import * as React from 'react'

import { cn } from '@/lib/utils'

function Textarea({
  className,
  id,
  name,
  placeholder,
  'aria-label': ariaLabel,
  ...props
}: React.ComponentProps<'textarea'>) {
  const fieldName = (ariaLabel || name || id || '')
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/[_-]+/g, ' ')
    .replace(/\b(input|field)\b/gi, '')
    .replace(/\s+/g, ' ')
    .trim()

  return (
    <textarea
      id={id}
      name={name}
      aria-label={ariaLabel}
      placeholder={placeholder ?? (fieldName ? `Enter ${fieldName.toLowerCase()}` : 'Enter details')}
      data-slot='textarea'
      className={cn(
        'border-input placeholder:text-muted-foreground focus-visible:border-ring/60 focus-visible:ring-ring/30 aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:bg-input/30 dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40 flex field-sizing-content min-h-16 w-full rounded-md border bg-transparent px-2.5 py-2 text-base shadow-xs transition-[color,box-shadow] outline-none focus-visible:ring-1 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:ring-1 md:text-sm',
        className
      )}
      {...props}
    />
  )
}

export { Textarea }
