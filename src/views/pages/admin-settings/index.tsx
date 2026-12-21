'use client'

import { useState } from 'react'

import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import AccessSettingsTab from '@/views/pages/admin-settings/access-settings-tab'
import DepartmentSettingsTab from '@/views/pages/admin-settings/department-settings-tab'
import FinanceSettingsTab from '@/views/pages/admin-settings/finance-settings-tab'
import LocationSettingsTab from '@/views/pages/admin-settings/location-settings-tab'
import NotificationTemplatesTab from '@/views/pages/admin-settings/notification-templates-tab'
import ProviderIntegrationsTab from '@/views/pages/admin-settings/provider-integrations-tab'
import StaffSettingsTab from '@/views/pages/admin-settings/staff-settings-tab'

const AdminSettings = () => {
  const [activeTab, setActiveTab] = useState('staff')

  return (
    <div className='flex flex-col gap-5'>
      <header>
        <h1 className='text-2xl font-semibold tracking-tight'>Settings</h1>
        <p className='mt-1 text-sm text-muted-foreground'>Manage staff access and store configuration.</p>
      </header>

      <Tabs value={activeTab} onValueChange={setActiveTab}>
        <div className='overflow-x-auto'>
          <TabsList className='h-9 w-max'>
            <TabsTrigger value='staff'>Staff</TabsTrigger>
            <TabsTrigger value='access'>Roles & access</TabsTrigger>
            <TabsTrigger value='locations'>Locations</TabsTrigger>
            <TabsTrigger value='finance'>Tax & currency</TabsTrigger>
            <TabsTrigger value='departments'>Departments</TabsTrigger>
            <TabsTrigger value='integrations'>Payments & messaging</TabsTrigger>
            <TabsTrigger value='notifications'>Message templates</TabsTrigger>
          </TabsList>
        </div>
        <TabsContent value='staff' className='pt-4'>
          {activeTab === 'staff' && <StaffSettingsTab />}
        </TabsContent>
        <TabsContent value='access' className='pt-4'>
          {activeTab === 'access' && <AccessSettingsTab />}
        </TabsContent>
        <TabsContent value='locations' className='pt-4'>
          {activeTab === 'locations' && <LocationSettingsTab />}
        </TabsContent>
        <TabsContent value='finance' className='pt-4'>
          {activeTab === 'finance' && <FinanceSettingsTab />}
        </TabsContent>
        <TabsContent value='departments' className='pt-4'>
          {activeTab === 'departments' && <DepartmentSettingsTab />}
        </TabsContent>
        <TabsContent value='integrations' className='pt-4'>
          {activeTab === 'integrations' && <ProviderIntegrationsTab />}
        </TabsContent>
        <TabsContent value='notifications' className='pt-4'>
          {activeTab === 'notifications' && <NotificationTemplatesTab />}
        </TabsContent>
      </Tabs>
    </div>
  )
}

export default AdminSettings
