'use client'

import { useState, type FormEvent } from 'react'

import { ArrowRight, LoaderCircle } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { ApiError, requestPasswordReset } from '@/lib/retail-api'

const ForgotPasswordForm = () => {
  const [message, setMessage] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = event.currentTarget

    setError(null)
    setMessage(null)
    setIsSubmitting(true)
    const formData = new FormData(form)

    try {
      const result = await requestPasswordReset(String(formData.get('email') ?? '').trim())

      setMessage(result.message)
      form.reset()
    } catch (reason) {
      setError(reason instanceof ApiError ? reason.message : reason instanceof Error ? reason.message : 'Unable to send a reset link right now.')
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <form onSubmit={handleSubmit}>
      <FieldGroup className='gap-4'>
        <Field>
          <FieldLabel className='leading-5' htmlFor='userEmail'>
            Work email
          </FieldLabel>
          <Input
            type='email'
            id='userEmail'
            name='email'
            autoComplete='email'
            required
            placeholder='you@yourstore.com'
          />
        </Field>
        {error && (
          <Alert variant='destructive'>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        {message && (
          <Alert>
            <AlertDescription>{message}</AlertDescription>
          </Alert>
        )}
        <Field>
          <Button className='w-full' type='submit' disabled={isSubmitting}>
            {isSubmitting ? (
              <>
                <LoaderCircle className='animate-spin' data-icon='inline-start' />
                Sending link…
              </>
            ) : (
              <>
                Send reset link
                <ArrowRight data-icon='inline-end' />
              </>
            )}
          </Button>
        </Field>
      </FieldGroup>
    </form>
  )
}

export default ForgotPasswordForm
