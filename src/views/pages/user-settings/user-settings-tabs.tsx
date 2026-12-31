import Link from 'next/link'

import { ArrowUpRight } from 'lucide-react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import UserGeneral from '@/views/pages/user-settings/general'

const UserSettingsTabs = () => (
  <div className='space-y-10'>
    <UserGeneral />
    <Card>
      <CardHeader>
        <CardTitle className='text-base'>Store and workspace settings</CardTitle>
        <CardDescription>Manage store identity, brand, locations, staff, and integrations from administration settings.</CardDescription>
      </CardHeader>
      <CardContent>
        <Button render={<Link href='/settings' />} nativeButton={false}>
          Open settings
          <ArrowUpRight data-icon='inline-end' />
        </Button>
      </CardContent>
    </Card>
  </div>
)

export default UserSettingsTabs
