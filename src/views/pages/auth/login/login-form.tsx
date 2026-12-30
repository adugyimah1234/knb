'use client'

import { useState, type FormEvent } from 'react'

import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { EyeIcon, EyeOffIcon, LoaderCircle } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { signIn } from '@/lib/retail-api'
import { getStaffLandingPath } from '@/lib/staff-access'

const LoginForm = () => {
  const [isVisible, setIsVisible] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const router = useRouter()

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError(null)
    setIsSubmitting(true)

    const formData = new FormData(event.currentTarget)
    const email = String(formData.get('email') ?? '')
    const password = String(formData.get('password') ?? '')

    try {
      const user = await signIn(email, password)

      router.replace(getStaffLandingPath(user))
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Sign-in failed. Please try again.')
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <form onSubmit={handleSubmit}>
      <FieldGroup className='gap-4'>
        <Field className='gap-2' data-invalid={Boolean(error)}>
          <FieldLabel htmlFor='userEmail' className='leading-5'>
            Work email
          </FieldLabel>
          <Input
            type='email'
            id='userEmail'
            name='email'
            autoComplete='username'
            required
            aria-invalid={Boolean(error)}
            placeholder='you@yourstore.com'
          />
        </Field>
        <Field className='w-full gap-2' data-invalid={Boolean(error)}>
          <FieldLabel htmlFor='password' className='leading-5'>
            Password
          </FieldLabel>
          <InputGroup>
            <InputGroupInput
              id='password'
              name='password'
              type={isVisible ? 'text' : 'password'}
              autoComplete='current-password'
              required
              aria-invalid={Boolean(error)}
              placeholder='Enter your password'
            />
            <InputGroupAddon align='inline-end' className='pr-1.5'>
              <Button
                type='button'
                variant='ghost'
                size='icon'
                onClick={() => setIsVisible(prevState => !prevState)}
                className='text-muted-foreground rounded-l-none hover:bg-transparent'
              >
                {isVisible ? <EyeOffIcon /> : <EyeIcon />}
                <span className='sr-only'>{isVisible ? 'Hide password' : 'Show password'}</span>
              </Button>
            </InputGroupAddon>
          </InputGroup>
        </Field>
        <div className='flex justify-end'>
          <Link
            href='/pages/auth/forgot-password'
            className='text-sm font-medium text-[#477553] underline-offset-4 hover:text-[#245b3a] hover:underline'
          >
            Forgot password?
          </Link>
        </div>
        {error && (
          <Alert variant='destructive'>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        <Field>
          <Button className='w-full' type='submit' disabled={isSubmitting}>
            {isSubmitting ? (
              <>
                <LoaderCircle className='animate-spin' data-icon='inline-start' />
                Signing in…
              </>
            ) : (
              'Sign in'
            )}
          </Button>
        </Field>
      </FieldGroup>
    </form>
  )
}

export default LoginForm
