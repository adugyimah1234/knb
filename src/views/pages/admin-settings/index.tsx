'use client'

import { useState, type ComponentType } from 'react'

import { Building2, PlugZap, Settings2, Users } from 'lucide-react'

import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import AiToolsTab from '@/views/pages/admin-settings/ai-tools-tab'
import ApiWebhooksTab from '@/views/pages/admin-settings/api-webhooks-tab'
import AccessSettingsTab from '@/views/pages/admin-settings/access-settings-tab'
import DepartmentSettingsTab from '@/views/pages/admin-settings/department-settings-tab'
import DeliverySettingsTab from '@/views/pages/admin-settings/delivery-settings-tab'
import FinanceSettingsTab from '@/views/pages/admin-settings/finance-settings-tab'
import GeneralSettingsTab from '@/views/pages/admin-settings/general-settings-tab'
import LocationSettingsTab from '@/views/pages/admin-settings/location-settings-tab'
import NotificationTemplatesTab from '@/views/pages/admin-settings/notification-templates-tab'
import ProviderIntegrationsTab from '@/views/pages/admin-settings/provider-integrations-tab'
import StaffSettingsTab from '@/views/pages/admin-settings/staff-settings-tab'
import WebsiteSettingsTab from '@/views/pages/admin-settings/website-settings-tab'

type GroupKey = 'general' | 'team' | 'integrations' | 'advanced'
type SubTabKey =
  | 'store'
  | 'brand'
  | 'receipt'
  | 'theme'
  | 'locations'
  | 'tax'
  | 'delivery'
  | 'website'
  | 'staff'
  | 'departments'
  | 'roles'
  | 'payments'
  | 'messaging'
  | 'signin'
  | 'api'
  | 'ai'
  | 'templates'

type SettingsGroup = {
  key: GroupKey
  label: string
  description: string
  icon: ComponentType<{ className?: string }>
  subTabs: { key: SubTabKey; label: string }[]
}

const settingsGroups: SettingsGroup[] = [
  {
    key: 'general',
    label: 'General setup',
    description: 'Start here',
    icon: Building2,
    subTabs: [
      { key: 'store', label: 'Store identity' },
      { key: 'brand', label: 'Brand assets' },
      { key: 'receipt', label: 'Receipt settings' },
      { key: 'theme', label: 'Company theme' },
      { key: 'locations', label: 'Locations' },
      { key: 'tax', label: 'Tax & currency' },
      { key: 'delivery', label: 'Delivery' },
      { key: 'website', label: 'Website' },
    ],
  },
  {
    key: 'team',
    label: 'Team',
    description: 'People & access',
    icon: Users,
    subTabs: [
      { key: 'staff', label: 'Staff' },
      { key: 'departments', label: 'Departments' },
      { key: 'roles', label: 'Roles & access' },
    ],
  },
  {
    key: 'integrations',
    label: 'Integrations',
    description: 'Payments & tools',
    icon: PlugZap,
    subTabs: [
      { key: 'payments', label: 'Payments' },
      { key: 'messaging', label: 'Email & SMS' },
      { key: 'signin', label: 'Customer sign-in' },
      { key: 'api', label: 'API & webhooks' },
      { key: 'ai', label: 'AI tools' },
    ],
  },
  {
    key: 'advanced',
    label: 'Advanced',
    description: 'Templates',
    icon: Settings2,
    subTabs: [{ key: 'templates', label: 'Message templates' }],
  },
]

const AdminSettings = () => {
  const [activeGroup, setActiveGroup] = useState<GroupKey>('general')
  const [activeSubTab, setActiveSubTab] = useState<SubTabKey>('store')

  const selectedGroup = settingsGroups.find(group => group.key === activeGroup) ?? settingsGroups[0]

  const selectGroup = (group: SettingsGroup) => {
    setActiveGroup(group.key)
    setActiveSubTab(group.subTabs[0].key)
  }

  const openSettingsTab = (tab: string) => {
    if (tab === 'api') {
      setActiveGroup('integrations')
      setActiveSubTab('api')
    }
  }

  const renderActiveSubTab = () => {
    switch (activeSubTab) {
      case 'store':
        return <GeneralSettingsTab section='identity' />
      case 'brand':
        return <GeneralSettingsTab section='brand' />
      case 'receipt':
        return <GeneralSettingsTab section='receipt' />
      case 'theme':
        return <GeneralSettingsTab section='theme' />
      case 'locations':
        return <LocationSettingsTab />
      case 'tax':
        return <FinanceSettingsTab />
      case 'delivery':
        return <DeliverySettingsTab />
      case 'website':
        return <WebsiteSettingsTab onOpenTab={openSettingsTab} />
      case 'staff':
        return <StaffSettingsTab />
      case 'departments':
        return <DepartmentSettingsTab />
      case 'roles':
        return <AccessSettingsTab />
      case 'payments':
        return <ProviderIntegrationsTab section='payments' />
      case 'messaging':
        return <ProviderIntegrationsTab section='messaging' />
      case 'signin':
        return <ProviderIntegrationsTab section='signin' />
      case 'api':
        return <ApiWebhooksTab />
      case 'ai':
        return <AiToolsTab />
      case 'templates':
        return <NotificationTemplatesTab />
    }
  }

  return (
    <div className='settings-page flex w-full flex-col gap-5'>
      <header>
        <h1 className='text-2xl font-semibold tracking-tight'>Settings</h1>
        <p className='mt-1 text-sm text-muted-foreground'>
          Set up your store, team, and integrations in a clear, guided order.
        </p>
      </header>

      <div className='grid items-start gap-5 lg:grid-cols-[14rem_minmax(0,1fr)]'>
        <Card className='lg:sticky lg:top-24'>
          <CardContent className='p-2'>
            <nav aria-label='Settings groups' className='flex flex-wrap gap-1 lg:flex-col'>
              {settingsGroups.map(group => {
                const Icon = group.icon
                const isActive = group.key === activeGroup

                return (
                  <Button
                    key={group.key}
                    type='button'
                    variant={isActive ? 'secondary' : 'ghost'}
                    className='h-auto w-full justify-start px-3 py-2.5 text-left'
                    onClick={() => selectGroup(group)}
                    aria-current={isActive ? 'page' : undefined}
                  >
                    <Icon className='size-4 shrink-0' />
                    <span className='min-w-0'>
                      <span className='block font-medium'>{group.label}</span>
                      <span className='block text-xs font-normal text-muted-foreground'>{group.description}</span>
                    </span>
                  </Button>
                )
              })}
            </nav>
          </CardContent>
        </Card>

        <div className='min-w-0'>
          <div
            className='settings-subtabs mb-5 flex w-full gap-1 overflow-x-auto border-b pb-3'
            role='tablist'
            aria-label={`${selectedGroup.label} settings`}
          >
            {selectedGroup.subTabs.map(subTab => (
              <Button
                key={subTab.key}
                type='button'
                size='sm'
                variant={activeSubTab === subTab.key ? 'secondary' : 'ghost'}
                className='w-full justify-center'
                onClick={() => setActiveSubTab(subTab.key)}
                role='tab'
                aria-selected={activeSubTab === subTab.key}
                data-tour={`settings-tab-${subTab.key}`}
              >
                {subTab.label}
              </Button>
            ))}
          </div>

          <div role='tabpanel'>
            {renderActiveSubTab()}
          </div>
        </div>
      </div>
    </div>
  )
}

export default AdminSettings
