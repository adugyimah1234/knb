'use client'

import { useState, type FormEvent } from 'react'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { Building2, LoaderCircle } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/shared/password-input'
import { supplierPortalLogin } from '@/lib/supplier-portal-api'

const SupplierPortalLogin = () => {
  const router = useRouter()
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError(null)
    setBusy(true)
    const form = new FormData(event.currentTarget)

    try {
      await supplierPortalLogin(String(form.get('email') ?? ''), String(form.get('password') ?? ''))
      router.replace('/supplier/dashboard')
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Sign-in failed. Please try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <main className='flex min-h-screen items-center justify-center bg-muted/30 px-4 py-10'>
      <Card className='w-full max-w-md'>
        <CardHeader>
          <div className='mb-2 grid size-12 place-items-center rounded-xl bg-primary/10 text-primary'><Building2 /></div>
          <CardTitle>Supplier portal</CardTitle>
          <CardDescription>View purchase orders and keep your product availability up to date.</CardDescription>
        </CardHeader>
        <CardContent>
          <form onSubmit={event => void submit(event)}>
            <FieldGroup className='gap-4'>
              <Field>
                <FieldLabel htmlFor='supplier-email'>Email</FieldLabel>
                <Input id='supplier-email' name='email' type='email' autoComplete='username' required />
              </Field>
              <Field>
                <FieldLabel htmlFor='supplier-password'>Password</FieldLabel>
                <PasswordInput
                  id='supplier-password'
                  name='password'
                  autoComplete='current-password'
                  required
                  visibilityLabel='supplier password'
                />
              </Field>
              {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
              <Button type='submit' className='w-full' disabled={busy}>
                {busy ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : null}
                {busy ? 'Signing in…' : 'Sign in'}
              </Button>
              <p className='text-center text-xs text-muted-foreground'>Portal access is available only through an invitation from your RetailPro contact.</p>
              <Link href='/pages/auth/login' className='text-center text-sm text-primary underline-offset-4 hover:underline'>Staff sign in</Link>
            </FieldGroup>
          </form>
        </CardContent>
      </Card>
    </main>
  )
}

export default SupplierPortalLogin
