'use client'

// React Imports
import { useState } from 'react'

// Third-party Imports
import { MailIcon, MonitorIcon, SmartphoneIcon } from 'lucide-react'

// Type Imports
import type { AppUser, UserNotificationSetting } from '@/types/apps/user-types'

// Component Imports
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Switch } from '@/components/ui/switch'
import { DataTable } from '@/components/shared/data-table-shell'

type NotificationChannel = keyof Pick<UserNotificationSetting, 'email' | 'browser' | 'app'>

export interface NotificationsTabProps {
  user: AppUser
}

export function NotificationsTab({ user }: NotificationsTabProps) {
  const [settings, setSettings] = useState<UserNotificationSetting[]>(user.notificationSettings ?? [])

  const handleToggle = (id: string, channel: NotificationChannel, value: boolean) => {
    setSettings(prev => prev.map(setting => (setting.id === id ? { ...setting, [channel]: value } : setting)))
  }

  return (
    <Card className='gap-0 py-0'>
      <CardHeader className='border-b px-6 py-4'>
        <CardTitle className='text-base'>Notifications</CardTitle>
        <p className='text-muted-foreground text-sm'>
          Choose how {user.name} receives notifications for account activity.
        </p>
      </CardHeader>
      <CardContent className='px-0 pb-0'>
        <DataTable
          data={settings}
          columns={[
            {
              accessorKey: 'title',
              header: 'Type',
              cell: ({ row }) => (
                <div>
                  <p className='font-medium'>{row.original.title}</p>
                  <p className='text-sm text-muted-foreground'>{row.original.description}</p>
                </div>
              )
            },
            {
              accessorKey: 'email',
              header: () => <div className='flex items-center justify-center gap-1.5'><MailIcon className='size-4' />Email</div>,
              cell: ({ row }) => (
                <Switch
                  checked={row.original.email}
                  onCheckedChange={value => handleToggle(row.original.id, 'email', value)}
                  aria-label={`${row.original.title} email notifications`}
                />
              )
            },
            {
              accessorKey: 'browser',
              header: () => <div className='flex items-center justify-center gap-1.5'><MonitorIcon className='size-4' />Browser</div>,
              cell: ({ row }) => (
                <Switch
                  checked={row.original.browser}
                  onCheckedChange={value => handleToggle(row.original.id, 'browser', value)}
                  aria-label={`${row.original.title} browser notifications`}
                />
              )
            },
            {
              accessorKey: 'app',
              header: () => <div className='flex items-center justify-center gap-1.5'><SmartphoneIcon className='size-4' />App</div>,
              cell: ({ row }) => (
                <Switch
                  checked={row.original.app}
                  onCheckedChange={value => handleToggle(row.original.id, 'app', value)}
                  aria-label={`${row.original.title} app notifications`}
                />
              )
            }
          ]}
          tableOptions={{ getRowId: setting => setting.id }}
          enableRowSelection={false}
          emptyState='No notification settings found.'
          getHeaderCellProps={header => ({ className: header.column.id !== 'title' ? 'text-center' : undefined })}
          getBodyCellProps={cell => ({ className: cell.column.id !== 'title' ? 'text-center' : undefined })}
        />
        <div className='flex justify-end border-t px-6 py-4'>
          <Button>Save Changes</Button>
        </div>
      </CardContent>
    </Card>
  )
}
