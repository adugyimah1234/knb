import { cn } from '@/lib/utils'

type CurrencyAmountProps = {
  amount: number | string
  currency: string
  className?: string
  locale?: string
}

const CurrencyAmount = ({ amount, currency, className, locale = 'en-GH' }: CurrencyAmountProps) => {
  if (currency === 'GHS') {
    const formattedAmount = new Intl.NumberFormat(locale, {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(Number(amount))

    return (
      <span className={cn('whitespace-nowrap tabular-nums', className)}>
        <span className='mr-0.5 text-[0.65em] font-normal'>₵</span>
        {formattedAmount}
      </span>
    )
  }

  const parts = (() => {
    try {
      return new Intl.NumberFormat(locale, {
        style: 'currency',
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      }).formatToParts(Number(amount))
    } catch {
      return null
    }
  })()

  if (!parts) {
    return (
      <span className={cn('whitespace-nowrap tabular-nums', className)}>
        <span className='text-[0.75em] font-normal'>{currency}</span>{' '}
        {Number(amount || 0).toFixed(2)}
      </span>
    )
  }

  return (
    <span className={cn('whitespace-nowrap tabular-nums', className)}>
      {parts.map((part, index) =>
        part.type === 'currency' ? (
          <span key={index} className='text-[0.75em] font-normal'>
            {part.value}
          </span>
        ) : (
          <span key={index}>{part.value}</span>
        )
      )}
    </span>
  )
}

export default CurrencyAmount
