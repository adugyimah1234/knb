'use client'

import { useState } from 'react'

import { Eye, EyeOff } from 'lucide-react'

import { Button } from '@/components/ui/button'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'

type PasswordInputProps = Omit<React.ComponentProps<'input'>, 'type'> & {
  visibilityLabel?: string
}

const PasswordInput = ({ visibilityLabel = 'password', disabled, ...props }: PasswordInputProps) => {
  const [visible, setVisible] = useState(false)
  const actionLabel = `${visible ? 'Hide' : 'Show'} ${visibilityLabel}`

  return (
    <InputGroup>
      <InputGroupInput {...props} disabled={disabled} type={visible ? 'text' : 'password'} />
      <InputGroupAddon align='inline-end' className='pr-1'>
        <Button
          type='button'
          variant='ghost'
          size='icon'
          disabled={disabled}
          aria-label={actionLabel}
          aria-pressed={visible}
          onClick={() => setVisible(current => !current)}
          className='text-muted-foreground rounded-l-none hover:bg-transparent'
        >
          {visible ? <EyeOff aria-hidden='true' /> : <Eye aria-hidden='true' />}
        </Button>
      </InputGroupAddon>
    </InputGroup>
  )
}

export { PasswordInput }
