'use client'

import { useState, useSyncExternalStore, type FormEvent } from 'react'

import { LoaderCircle, Save } from 'lucide-react'
import { toast } from 'sonner'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  getStoredUserSnapshot,
  isAuthenticatedUser,
  subscribeToAuthChanges,
  updateAuthenticatedProfile
} from '@/lib/retail-api'

const readUserSnapshot = (snapshot: string) => {
  if (!snapshot) return null

  try {
    const user: unknown = JSON.parse(snapshot)

    return isAuthenticatedUser(user) ? user : null
  } catch {
    return null
  }
}

const PersonalInfo = () => {
  const snapshot = useSyncExternalStore(subscribeToAuthChanges, getStoredUserSnapshot, () => '')
  const user = readUserSnapshot(snapshot)
  const [name, setName] = useState<string | null>(null)
  const [phone, setPhone] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)
  const loading = !user

  const save = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    setSaving(true)

    try {
      const updatedUser = await updateAuthenticatedProfile({
        name: (name ?? user?.name ?? '').trim(),
        phone: (phone ?? user?.phone ?? '').trim() || null
      })

      setName(updatedUser.name)
      setPhone(updatedUser.phone ?? '')

      toast.success('Profile updated.')
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not update your profile.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <section className='grid grid-cols-1 gap-8 lg:grid-cols-3'>
      <div>
        <h2 className='text-base font-semibold'>Personal information</h2>
        <p className='text-muted-foreground text-sm'>Update the name and phone number on your staff account.</p>
      </div>
      <form className='space-y-5 lg:col-span-2' onSubmit={event => void save(event)}>
        <div className='space-y-2'>
          <Label htmlFor='account-name'>Name</Label>
          <Input
            id='account-name'
            value={name ?? user?.name ?? ''}
            onChange={event => setName(event.target.value)}
            required
            disabled={loading || saving}
          />
        </div>
        <div className='space-y-2'>
          <Label htmlFor='account-email'>Email</Label>
          <Input id='account-email' type='email' value={user?.email ?? ''} readOnly disabled={loading} />
          <p className='text-muted-foreground text-xs'>Email changes are managed by an administrator.</p>
        </div>
        <div className='space-y-2'>
          <Label htmlFor='account-phone'>Phone</Label>
          <Input
            id='account-phone'
            type='tel'
            value={phone ?? user?.phone ?? ''}
            onChange={event => setPhone(event.target.value)}
            disabled={loading || saving}
          />
        </div>
        <div className='flex justify-end'>
          <Button type='submit' disabled={loading || saving || !(name ?? user?.name ?? '').trim()}>
            {saving ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Save data-icon='inline-start' />}
            Save changes
          </Button>
        </div>
      </form>
    </section>
  )
}

export default PersonalInfo
