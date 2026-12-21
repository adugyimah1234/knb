'use client'

import { useState, type FormEvent } from 'react'

import { ArrowRight, EyeIcon, EyeOffIcon, LoaderCircle } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { ApiError, resetPassword } from '@/lib/retail-api'

type ResetPasswordFormProps = {
  email: string
  token: string
}

const ResetPasswordForm = ({ email, token }: ResetPasswordFormProps) => {
  const [isPasswordVisible, setIsPasswordVisible] = useState(false)
  const [isConfirmPasswordVisible, setIsConfirmPasswordVisible] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [isComplete, setIsComplete] = useState(false)

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError(null)
    setIsSubmitting(true)
    const formData = new FormData(event.currentTarget)

    try {
      const result = await resetPassword(
        email,
        token,
        String(formData.get('password') ?? ''),
        String(formData.get('password_confirmation') ?? '')
      )

      setIsComplete(true)
      setError(result.message)
    } catch (reason) {
      setError(reason instanceof ApiError ? reason.message : reason instanceof Error ? reason.message : 'Unable to reset your password right now.')
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <form onSubmit={handleSubmit}>
      <FieldGroup className='gap-4'>
        {!email || !token ? (
          <Alert variant='destructive'>
            <AlertDescription>This reset link is incomplete. Request a new password reset link.</AlertDescription>
          </Alert>
        ) : null}
        <Field>
          <FieldLabel className='leading-5' htmlFor='password'>
            New password
          </FieldLabel>
          <InputGroup>
            <InputGroupInput
              id='password'
              name='password'
              type={isPasswordVisible ? 'text' : 'password'}
              autoComplete='new-password'
              minLength={12}
              required
              disabled={isComplete || !email || !token}
              placeholder='At least 12 characters'
            />
            <InputGroupAddon align='inline-end' className='pr-1.5'>
              <Button
                type='button'
                variant='ghost'
                size='icon'
                onClick={() => setIsPasswordVisible(prevState => !prevState)}
                className='text-muted-foreground rounded-l-none hover:bg-transparent'
              >
                {isPasswordVisible ? <EyeOffIcon /> : <EyeIcon />}
                <span className='sr-only'>{isPasswordVisible ? 'Hide password' : 'Show password'}</span>
              </Button>
            </InputGroupAddon>
          </InputGroup>
          <FieldDescription>Use at least 12 characters for your new password.</FieldDescription>
        </Field>

        <Field>
          <FieldLabel className='leading-5' htmlFor='confirmPassword'>
            Confirm new password
          </FieldLabel>
          <InputGroup>
            <InputGroupInput
              id='confirmPassword'
              name='password_confirmation'
              type={isConfirmPasswordVisible ? 'text' : 'password'}
              autoComplete='new-password'
              minLength={12}
              required
              disabled={isComplete || !email || !token}
              placeholder='Re-enter your new password'
            />
            <InputGroupAddon align='inline-end' className='pr-1.5'>
              <Button
                type='button'
                variant='ghost'
                size='icon'
                onClick={() => setIsConfirmPasswordVisible(prevState => !prevState)}
                className='text-muted-foreground rounded-l-none hover:bg-transparent'
              >
                {isConfirmPasswordVisible ? <EyeOffIcon /> : <EyeIcon />}
                <span className='sr-only'>{isConfirmPasswordVisible ? 'Hide password' : 'Show password'}</span>
              </Button>
            </InputGroupAddon>
          </InputGroup>
        </Field>

        {error && (
          <Alert variant={isComplete ? 'default' : 'destructive'}>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        <Field>
          <Button className='w-full' type='submit' disabled={isSubmitting || isComplete || !email || !token}>
            {isSubmitting ? (
              <>
                <LoaderCircle className='animate-spin' data-icon='inline-start' />
                Updating password…
              </>
            ) : (
              <>
                Set new password
                <ArrowRight data-icon='inline-end' />
              </>
            )}
          </Button>
        </Field>
      </FieldGroup>
    </form>
  )
}

export default ResetPasswordForm
