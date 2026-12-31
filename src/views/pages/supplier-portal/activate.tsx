'use client'

import { Suspense, useState, type FormEvent } from 'react'

import Link from 'next/link'
import { useRouter, useSearchParams } from 'next/navigation'
import { Building2, LoaderCircle } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/shared/password-input'
import { activateSupplierPortalAccount } from '@/lib/supplier-portal-api'

const ActivationForm = () => {
  const router = useRouter()
  const searchParams = useSearchParams()
  const invitationEmail = searchParams.get('email') ?? ''
  const invitationToken = searchParams.get('token') ?? ''
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError(null)
    setBusy(true)
    const form = new FormData(event.currentTarget)
    const password = String(form.get('password') ?? '')

    try {
      await activateSupplierPortalAccount(
        invitationEmail,
        invitationToken,
        password,
        String(form.get('password_confirmation') ?? '')
      )
      router.replace('/supplier/dashboard')
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The invitation could not be activated.')
    } finally {
      setBusy(false)
    }
  }

  const validInvitation = Boolean(invitationEmail && invitationToken)

  return (
    <main className='flex min-h-screen items-center justify-center bg-muted/30 px-4 py-10'>
      <Card className='w-full max-w-md'>
        <CardHeader>
          <div className='mb-2 grid size-12 place-items-center rounded-xl bg-primary/10 text-primary'><Building2 /></div>
          <CardTitle>Set up supplier access</CardTitle>
          <CardDescription>Create a password to securely access your purchase orders and supplies.</CardDescription>
        </CardHeader>
        <CardContent>
          {!validInvitation ? (
            <Alert variant='destructive'><AlertDescription>This invitation link is incomplete. Ask your RetailPro contact for a new invitation.</AlertDescription></Alert>
          ) : (
            <form onSubmit={event => void submit(event)}>
              <FieldGroup className='gap-4'>
                <Field>
                  <FieldLabel htmlFor='supplier-invite-email'>Invited email</FieldLabel>
                  <Input id='supplier-invite-email' value={invitationEmail} readOnly />
                </Field>
                <Field>
                  <FieldLabel htmlFor='supplier-new-password'>Create password</FieldLabel>
                  <PasswordInput
                    id='supplier-new-password'
                    name='password'
                    autoComplete='new-password'
                    minLength={12}
                    required
                    visibilityLabel='new password'
                  />
                </Field>
                <Field>
                  <FieldLabel htmlFor='supplier-confirm-password'>Confirm password</FieldLabel>
                  <PasswordInput
                    id='supplier-confirm-password'
                    name='password_confirmation'
                    autoComplete='new-password'
                    minLength={12}
                    required
                    visibilityLabel='password confirmation'
                  />
                  <p className='text-xs text-muted-foreground'>Use at least 12 characters.</p>
                </Field>
                {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
                <Button type='submit' className='w-full' disabled={busy}>
                  {busy ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : null}
                  {busy ? 'Activating…' : 'Activate supplier account'}
                </Button>
              </FieldGroup>
            </form>
          )}
          <Link href='/supplier/login' className='mt-4 block text-center text-sm text-primary underline-offset-4 hover:underline'>Already activated? Sign in</Link>
        </CardContent>
      </Card>
    </main>
  )
}

const SupplierPortalActivate = () => (
  <Suspense fallback={<main className='min-h-screen bg-muted/30' />}>
    <ActivationForm />
  </Suspense>
)

export default SupplierPortalActivate
