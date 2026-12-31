'use client'

// React Imports
import { useState } from 'react'

// Type Imports
import type { AppUser } from '@/types/apps/user-types'

// Component Imports
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Label } from '@/components/ui/label'
import { Switch } from '@/components/ui/switch'
import { DataTable } from '@/components/shared/data-table-shell'
import { PasswordInput } from '@/components/shared/password-input'

export interface SecurityTabProps {
  user: AppUser
}

export function SecurityTab({ user }: SecurityTabProps) {
  const [isTwoFactorEnabled, setIsTwoFactorEnabled] = useState(user.twoFactorEnabled ?? false)
  const recentDevices = user.recentDevices ?? []

  return (
    <div className='space-y-6'>
      <Card>
        <CardHeader>
          <CardTitle className='text-base'>Change Password</CardTitle>
        </CardHeader>
        <CardContent className='space-y-4'>
          <div className='grid gap-4 md:grid-cols-2'>
            <div className='space-y-2'>
              <Label htmlFor='current-password'>Current Password</Label>
              <PasswordInput id='current-password' visibilityLabel='current password' />
            </div>
            <div className='space-y-2'>
              <Label htmlFor='new-password'>New Password</Label>
              <PasswordInput id='new-password' visibilityLabel='new password' />
            </div>
          </div>
          <div className='space-y-2 md:max-w-md'>
            <Label htmlFor='confirm-password'>Confirm New Password</Label>
            <PasswordInput id='confirm-password' visibilityLabel='password confirmation' />
          </div>
          <ul className='text-muted-foreground list-inside list-disc space-y-1 text-sm'>
            <li>Minimum 8 characters long — the more, the better</li>
            <li>At least one lowercase & one uppercase character</li>
            <li>At least one number, symbol, or whitespace character</li>
          </ul>
          <Button>Save Changes</Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader className='flex flex-row items-center justify-between gap-4'>
          <div>
            <CardTitle className='text-base'>Two-steps verification</CardTitle>
            <p className='text-muted-foreground mt-1 text-sm'>Keep your account secure with authentication step.</p>
          </div>
          <Switch
            checked={isTwoFactorEnabled}
            onCheckedChange={setIsTwoFactorEnabled}
            aria-label='Two-step verification'
          />
        </CardHeader>
        <CardContent>
          <p className='text-muted-foreground text-sm'>
            {isTwoFactorEnabled
              ? 'Two-factor authentication is enabled for this account.'
              : 'Two-factor authentication is not enabled yet.'}
          </p>
        </CardContent>
      </Card>

      <Card className='gap-0 py-0'>
        <CardHeader className='border-b px-6 py-4'>
          <CardTitle className='text-base'>Recent Devices</CardTitle>
        </CardHeader>
        <CardContent className='p-0'>
          <DataTable
            data={recentDevices}
            columns={[
              { accessorKey: 'browser', header: 'Browser' },
              { accessorKey: 'device', header: 'Device' },
              { accessorKey: 'location', header: 'Location' },
              {
                accessorKey: 'lastActive',
                header: 'Recent Activity',
                cell: ({ row }) => (
                  <span className={row.original.isCurrentDevice ? 'text-sm font-medium text-primary' : 'text-sm text-muted-foreground'}>
                    {row.original.lastActive}
                  </span>
                )
              }
            ]}
            tableOptions={{ getRowId: device => String(device.id) }}
            enableRowSelection={false}
            emptyState='No recent devices found.'
            getHeaderCellProps={header => ({ className: header.column.id === 'lastActive' ? 'text-right' : undefined })}
            getBodyCellProps={cell => ({ className: cell.column.id === 'lastActive' ? 'text-right' : undefined })}
          />
        </CardContent>
      </Card>
    </div>
  )
}
