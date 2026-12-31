'use client'

import { useState, type FormEvent } from 'react'

import { LoaderCircle, LockKeyhole } from 'lucide-react'
import { toast } from 'sonner'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { updateAuthenticatedPassword } from '@/lib/retail-api'

const EmailPass = () => {
  const [currentPassword, setCurrentPassword] = useState('')
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [saving, setSaving] = useState(false)

  const save = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaving(true)

    try {
      const result = await updateAuthenticatedPassword(currentPassword, password, confirmation)

      setCurrentPassword('')
      setPassword('')
      setConfirmation('')

      toast.success(result.message)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not change your password.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <section className='grid grid-cols-1 gap-8 lg:grid-cols-3'>
      <div>
        <h2 className='text-base font-semibold'>Password</h2>
        <p className='text-muted-foreground text-sm'>Use your current password to set a new one.</p>
      </div>
      <form className='space-y-5 lg:col-span-2' onSubmit={event => void save(event)}>
        <div className='space-y-2'>
          <Label htmlFor='current-password'>Current password</Label>
          <Input
            id='current-password'
            type='password'
            autoComplete='current-password'
            value={currentPassword}
            onChange={event => setCurrentPassword(event.target.value)}
            required
            disabled={saving}
          />
        </div>
        <div className='space-y-2'>
          <Label htmlFor='new-password'>New password</Label>
          <Input
            id='new-password'
            type='password'
            autoComplete='new-password'
            minLength={12}
            value={password}
            onChange={event => setPassword(event.target.value)}
            required
            disabled={saving}
          />
          <p className='text-muted-foreground text-xs'>Use at least 12 characters.</p>
        </div>
        <div className='space-y-2'>
          <Label htmlFor='confirm-password'>Confirm new password</Label>
          <Input
            id='confirm-password'
            type='password'
            autoComplete='new-password'
            minLength={12}
            value={confirmation}
            onChange={event => setConfirmation(event.target.value)}
            required
            disabled={saving}
          />
        </div>
        <div className='flex justify-end'>
          <Button type='submit' disabled={saving || !currentPassword || !password || password !== confirmation}>
            {saving ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <LockKeyhole data-icon='inline-start' />}
            Update password
          </Button>
        </div>
      </form>
    </section>
  )
}

export default EmailPass
