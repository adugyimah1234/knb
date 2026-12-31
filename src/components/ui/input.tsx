import * as React from 'react'

import { Input as InputPrimitive } from '@base-ui/react/input'

import { cn } from '@/lib/utils'

const inputTypesWithoutPlaceholder = new Set([
  'button',
  'checkbox',
  'color',
  'date',
  'datetime-local',
  'file',
  'hidden',
  'image',
  'month',
  'radio',
  'range',
  'reset',
  'submit',
  'time',
  'week',
])

const formatFieldName = (value: string) =>
  value
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/[_-]+/g, ' ')
    .replace(/\b(input|field)\b/gi, '')
    .replace(/\s+/g, ' ')
    .trim()

const getInputPlaceholder = (type: string | undefined, id?: string, name?: string, ariaLabel?: string) => {
  if (type && inputTypesWithoutPlaceholder.has(type)) return undefined

  const fieldName = formatFieldName(ariaLabel || name || id || '')

  if (type === 'search') {
    const subject = fieldName.replace(/^search\s*/i, '')

    return `Search ${subject || 'records'}`
  }

  if (type === 'email') return 'name@example.com'

  if (fieldName) return `Enter ${fieldName.toLowerCase()}`

  if (type === 'tel') return 'Enter phone number'
  if (type === 'url') return 'Enter website URL'
  if (type === 'password') return 'Enter password'

  return 'Enter value'
}

function Input({
  className,
  type,
  id,
  name,
  placeholder,
  'aria-label': ariaLabel,
  ...props
}: React.ComponentProps<'input'>) {
  return (
    <InputPrimitive
      type={type}
      id={id}
      name={name}
      placeholder={placeholder ?? getInputPlaceholder(type, id, name, ariaLabel)}
      data-slot='input'
      className={cn(
        'border-input file:text-foreground placeholder:text-muted-foreground focus-visible:border-ring/60 focus-visible:ring-ring/30 aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40 h-9 w-full min-w-0 rounded-md border bg-transparent px-2.5 py-1 text-base shadow-xs transition-[color,box-shadow] outline-none file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:ring-1 md:text-sm',
        className
      )}
      aria-label={ariaLabel}
      {...props}
    />
  )
}

export { Input }
