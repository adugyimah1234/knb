'use client'

import { useState } from 'react'

import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import AiToolsTab from '@/views/pages/admin-settings/ai-tools-tab'
import ApiWebhooksTab from '@/views/pages/admin-settings/api-webhooks-tab'
import AccessSettingsTab from '@/views/pages/admin-settings/access-settings-tab'
import DepartmentSettingsTab from '@/views/pages/admin-settings/department-settings-tab'
import FinanceSettingsTab from '@/views/pages/admin-settings/finance-settings-tab'
import GeneralSettingsTab from '@/views/pages/admin-settings/general-settings-tab'
import LocationSettingsTab from '@/views/pages/admin-settings/location-settings-tab'
import NotificationTemplatesTab from '@/views/pages/admin-settings/notification-templates-tab'
import ProviderIntegrationsTab from '@/views/pages/admin-settings/provider-integrations-tab'
import StaffSettingsTab from '@/views/pages/admin-settings/staff-settings-tab'
import WebsiteSettingsTab from '@/views/pages/admin-settings/website-settings-tab'

const AdminSettings = () => {
  const [activeTab, setActiveTab] = useState('general')

  return (
    <div className='flex flex-col gap-5'>
      <header>
        <h1 className='text-2xl font-semibold tracking-tight' data-tour='settings-heading'>Settings</h1>
        <p className='mt-1 text-sm text-muted-foreground'>Manage your store identity, receipts, team, and operations.</p>
      </header>

      <Tabs value={activeTab} onValueChange={setActiveTab}>
        <div className='overflow-x-auto'>
          <TabsList className='h-9 w-max'>
            <TabsTrigger value='general' data-tour='settings-tab-general'>General</TabsTrigger>
            <TabsTrigger value='website' data-tour='settings-tab-website'>Website & CMS</TabsTrigger>
            <TabsTrigger value='locations' data-tour='settings-tab-locations'>Locations</TabsTrigger>
            <TabsTrigger value='finance' data-tour='settings-tab-finance'>Tax & currency</TabsTrigger>
            <TabsTrigger value='departments' data-tour='settings-tab-departments'>Departments</TabsTrigger>
            <TabsTrigger value='staff' data-tour='settings-tab-staff'>Staff</TabsTrigger>
            <TabsTrigger value='access' data-tour='settings-tab-access'>Roles & access</TabsTrigger>
            <TabsTrigger value='integrations' data-tour='settings-tab-integrations'>Payments & messaging</TabsTrigger>
            <TabsTrigger value='ai' data-tour='settings-tab-ai'>AI tools</TabsTrigger>
            <TabsTrigger value='api' data-tour='settings-tab-api'>API & webhooks</TabsTrigger>
            <TabsTrigger value='notifications' data-tour='settings-tab-notifications'>Message templates</TabsTrigger>
          </TabsList>
        </div>
        <TabsContent value='general' className='pt-4'>
          {activeTab === 'general' && <GeneralSettingsTab />}
        </TabsContent>
        <TabsContent value='website' className='pt-4'>
          {activeTab === 'website' && <WebsiteSettingsTab onOpenTab={setActiveTab} />}
        </TabsContent>
        <TabsContent value='staff' className='pt-4' data-tour='settings-staff'>
          {activeTab === 'staff' && <StaffSettingsTab />}
        </TabsContent>
        <TabsContent value='access' className='pt-4' data-tour='settings-access'>
          {activeTab === 'access' && <AccessSettingsTab />}
        </TabsContent>
        <TabsContent value='locations' className='pt-4' data-tour='settings-locations'>
          {activeTab === 'locations' && <LocationSettingsTab />}
        </TabsContent>
        <TabsContent value='finance' className='pt-4' data-tour='settings-finance'>
          {activeTab === 'finance' && <FinanceSettingsTab />}
        </TabsContent>
        <TabsContent value='departments' className='pt-4' data-tour='settings-departments'>
          {activeTab === 'departments' && <DepartmentSettingsTab />}
        </TabsContent>
        <TabsContent value='integrations' className='pt-4' data-tour='settings-integrations'>
          {activeTab === 'integrations' && <ProviderIntegrationsTab />}
        </TabsContent>
        <TabsContent value='ai' className='pt-4' data-tour='settings-ai'>
          {activeTab === 'ai' && <AiToolsTab />}
        </TabsContent>
        <TabsContent value='api' className='pt-4' data-tour='settings-api'>
          {activeTab === 'api' && <ApiWebhooksTab />}
        </TabsContent>
        <TabsContent value='notifications' className='pt-4' data-tour='settings-notifications'>
          {activeTab === 'notifications' && <NotificationTemplatesTab />}
        </TabsContent>
      </Tabs>
    </div>
  )
}

export default AdminSettings
