import { apiRequest, type PaginatedData } from '@/lib/retail-api'

export type StaffRole = 'admin' | 'manager' | 'cashier' | 'rider'
export type EmploymentType = 'full_time' | 'part_time' | 'contract' | 'temporary' | 'casual' | 'intern'

export type StaffUser = {
  id: number
  name: string
  email: string
  phone: string | null
  role: StaffRole
  is_active: boolean
  start_date: string | null
  roles: { id: number; name: string; slug: string }[]
}

export type EmployeeProfile = {
  id: number
  user_id: number
  employee_number: string | null
  job_title: string | null
  employment_type: EmploymentType
  hire_date: string | null
  termination_date: string | null
  department_id: number | null
  store_location_id: number | null
  manager_id: number | null
  department?: { id: number; name: string } | null
  store_location?: { id: number; name: string } | null
  manager?: { id: number; name: string } | null
}

export type EmployeeRecord = StaffUser & { employee_profile: EmployeeProfile }

export type DepartmentRecord = {
  id: number
  parent_id: number | null
  name: string
  code: string | null
  is_active: boolean
  employees_count: number
  parent?: { id: number; name: string } | null
}

export type StoreLocationRecord = {
  id: number
  code: string
  name: string
  location_type: 'store' | 'warehouse'
  phone: string | null
  email: string | null
  address: string | null
  city: string | null
  region: string | null
  country: string
  timezone: string
  currency: string
  is_primary: boolean
  is_active: boolean
  product_stocks_count: number
}

export type CurrencyRecord = {
  id: number
  code: string
  name: string
  symbol: string
  decimal_places: number
  exchange_rate: string
  is_base: boolean
  is_active: boolean
}

export type ExchangeRateRecord = {
  id: number
  currency_code: string
  rate_to_base: string
  effective_at: string
  source: string
}

export type TaxRateRecord = {
  id: number
  name: string
  code: string
  rate: string
  is_compound: boolean
  position: number
  is_active: boolean
}

export type PermissionRecord = {
  id: number
  name: string
  slug: string
  action: string
  resource: string
  description: string | null
}

export type ApplicationModuleRecord = {
  id: number
  name: string
  key: string
  description: string | null
  is_enabled: boolean
  sort_order: number
  permissions: PermissionRecord[]
}

export type RoleRecord = {
  id: number
  name: string
  slug: string
  description: string | null
  is_system: boolean
  permissions: Pick<PermissionRecord, 'id' | 'name' | 'slug'>[]
}

export type StaffPayload = {
  name: string
  email: string
  phone: string | null
  role: StaffRole
  start_date: string | null
  password?: string
}

export type EmployeeProfilePayload = {
  user_id?: number
  employee_number: string | null
  job_title: string | null
  employment_type: EmploymentType
  hire_date: string | null
  department_id: number | null
  store_location_id: number | null
  manager_id: number | null
}

export type LocationPayload = Omit<
  StoreLocationRecord,
  'id' | 'product_stocks_count'
>

export type DepartmentPayload = Pick<DepartmentRecord, 'name' | 'code' | 'parent_id' | 'is_active'>

export type CurrencyPayload = Pick<CurrencyRecord, 'code' | 'name' | 'symbol' | 'decimal_places'>

export type TaxRatePayload = Pick<
  TaxRateRecord,
  'name' | 'code' | 'rate' | 'is_compound' | 'position' | 'is_active'
>

export type DeliveryMethodRecord = {
  id: number
  name: string
  code: string
  provider: string | null
  base_fee: string
  free_delivery_minimum: string | null
  estimated_days_min: number
  estimated_days_max: number
  is_active: boolean
}

export type DeliveryZoneRateRecord = {
  id: number
  delivery_zone_id: number
  delivery_method_id: number
  minimum_weight: string
  maximum_weight: string | null
  fee: string
  method?: DeliveryMethodRecord
}

export type DeliveryZoneRecord = {
  id: number
  name: string
  code: string | null
  description: string | null
  regions: string[]
  postal_codes: string[]
  is_active: boolean
  rates?: DeliveryZoneRateRecord[]
}

export type DeliveryMethodPayload = Pick<
  DeliveryMethodRecord,
  'name' | 'code' | 'base_fee' | 'free_delivery_minimum' | 'estimated_days_min' | 'estimated_days_max' | 'is_active'
> & {
  provider?: string
}

export type DeliveryZonePayload = Pick<
  DeliveryZoneRecord,
  'name' | 'code' | 'description' | 'regions' | 'postal_codes' | 'is_active'
>

export type DeliveryZoneRatePayload = Pick<
  DeliveryZoneRateRecord,
  'delivery_method_id' | 'minimum_weight' | 'maximum_weight' | 'fee'
>

export type ProviderDriver = 'paystack' | 'hubtel_checkout' | 'expresspay' | 'hubtel_sms' | 'smtp' | 'gemini' | 'google'

export type ProviderIntegrationRecord = {
  id: number
  code: string
  name: string
  category: 'payment' | 'sms' | 'email' | 'ai' | 'auth'
  driver: ProviderDriver
  configuration: Record<string, unknown> | null
  credential_fields: string[]
  credentials_configured: boolean
  is_test_mode: boolean
  is_enabled: boolean
  is_default: boolean
  connection_status: 'not_tested' | 'connected' | 'failed'
  last_tested_at: string | null
  last_error: string | null
  webhook_url: string | null
}

export type ProviderIntegrationPayload = {
  code?: string
  name?: string
  driver?: ProviderDriver
  credentials?: Record<string, string>
  configuration?: Record<string, unknown>
  is_test_mode?: boolean
  is_enabled?: boolean
  is_default?: boolean
}

export type NotificationTemplateRecord = {
  id: number
  code: string
  name: string
  channel: 'sms' | 'email'
  subject: string | null
  body: string
  variables: string[] | null
  is_active: boolean
}

export type NotificationTemplatePayload = Partial<
  Pick<NotificationTemplateRecord, 'name' | 'subject' | 'body' | 'is_active'>
>

export type GeneralSettingsRecord = {
  app_name: string
  business_name: string
  theme_preset: 'neutral' | 'blue' | 'emerald' | 'amber' | 'rose' | 'violet' | 'orange' | 'cyan' | 'custom'
  theme_primary: string
  theme_accent: string
  theme_heading_font: 'geist' | 'inter' | 'serif' | 'mono'
  theme_font: 'geist' | 'inter' | 'serif' | 'mono'
  theme_radius: 'sharp' | 'rounded' | 'pill'
  legal_name: string
  business_email: string
  business_phone: string
  business_website: string
  business_address: string
  business_city: string
  business_region: string
  business_country: string
  business_tax_id: string
  receipt_heading: string
  receipt_tax_notice: string
  receipt_footer: string
  receipt_paper_width: '58mm' | '80mm'
  receipt_show_logo: boolean
  receipt_show_business_contact: boolean
  receipt_show_customer: boolean
  receipt_show_cashier: boolean
  receipt_show_tax_breakdown: boolean
  receipt_show_payment_details: boolean
  logo_url: string | null
  favicon_url: string | null
}

export type GeneralSettingsPayload = Omit<GeneralSettingsRecord, 'logo_url' | 'favicon_url'>

export const getGeneralSettings = () =>
  apiRequest<GeneralSettingsRecord>('/admin/general-settings')

export const getPublicGeneralSettings = () =>
  apiRequest<GeneralSettingsRecord>('/general-settings/public')

export const saveGeneralSettings = (payload: GeneralSettingsPayload) =>
  apiRequest<GeneralSettingsRecord>('/admin/general-settings', {
    method: 'PUT',
    body: JSON.stringify(payload),
  })

export const uploadGeneralSettingsAsset = (asset: 'logo' | 'favicon', file: File) => {
  const form = new FormData()

  form.append('file', file)

  return apiRequest<GeneralSettingsRecord>(`/admin/general-settings/assets/${asset}`, {
    method: 'POST',
    body: form,
  })
}

export const deleteGeneralSettingsAsset = (asset: 'logo' | 'favicon') =>
  apiRequest<GeneralSettingsRecord>(`/admin/general-settings/assets/${asset}`, { method: 'DELETE' })

export type WebsiteSettingsRecord = {
  storefront_enabled: boolean
}

export const getWebsiteSettings = () =>
  apiRequest<WebsiteSettingsRecord>('/admin/website-settings')

export const saveWebsiteSettings = (payload: WebsiteSettingsRecord) =>
  apiRequest<WebsiteSettingsRecord>('/admin/website-settings', {
    method: 'PUT',
    body: JSON.stringify(payload),
  })

const getAllPages = async <T,>(path: string): Promise<T[]> => {
  const records: T[] = []
  let page = 1
  let lastPage = 1

  do {
    const result = await apiRequest<PaginatedData<T>>(`${path}?per_page=100&page=${page}`)

    records.push(...result.data)
    lastPage = result.last_page
    page += 1
  } while (page <= lastPage)

  return records
}

export const getAdminStaff = () => getAllPages<StaffUser>('/staff')

export const createAdminStaff = (payload: StaffPayload) =>
  apiRequest<StaffUser>('/staff', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminStaff = (id: number, payload: Partial<StaffPayload> & { is_active?: boolean }) =>
  apiRequest<StaffUser>(`/staff/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getAdminEmployees = () => getAllPages<EmployeeRecord>('/employees')

export const createEmployeeProfile = (payload: EmployeeProfilePayload & { user_id: number }) =>
  apiRequest<EmployeeProfile>('/employees', { method: 'POST', body: JSON.stringify(payload) })

export const updateEmployeeProfile = (userId: number, payload: EmployeeProfilePayload) =>
  apiRequest<EmployeeProfile>(`/employees/${userId}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getAdminDepartments = () => apiRequest<DepartmentRecord[]>('/departments')

export const createAdminDepartment = (payload: DepartmentPayload) =>
  apiRequest<DepartmentRecord>('/departments', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminDepartment = (id: number, payload: Partial<DepartmentPayload>) =>
  apiRequest<DepartmentRecord>(`/departments/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getAdminLocations = () => getAllPages<StoreLocationRecord>('/locations')

export const createAdminLocation = (payload: LocationPayload) =>
  apiRequest<StoreLocationRecord>('/locations', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminLocation = (id: number, payload: Partial<LocationPayload>) =>
  apiRequest<StoreLocationRecord>(`/locations/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getAdminCurrencies = () => apiRequest<CurrencyRecord[]>('/currencies')

export const createAdminCurrency = (payload: CurrencyPayload) =>
  apiRequest<CurrencyRecord>('/currencies', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminCurrency = (id: number, payload: Partial<CurrencyPayload> & { is_active?: boolean }) =>
  apiRequest<CurrencyRecord>(`/currencies/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const setBaseCurrency = (code: string) =>
  apiRequest<CurrencyRecord>('/currencies/base', { method: 'POST', body: JSON.stringify({ code }) })

export const getCurrencyRates = (currencyId: number) =>
  apiRequest<PaginatedData<ExchangeRateRecord>>(`/currencies/${currencyId}/rates`)

export const createCurrencyRate = (currencyId: number, rateToBase: string, effectiveAt: string) =>
  apiRequest<ExchangeRateRecord>(`/currencies/${currencyId}/rates`, {
    method: 'POST',
    body: JSON.stringify({ rate_to_base: rateToBase, effective_at: effectiveAt }),
  })

export const getAdminTaxRates = () => apiRequest<TaxRateRecord[]>('/tax-rates')

export const createAdminTaxRate = (payload: TaxRatePayload) =>
  apiRequest<TaxRateRecord>('/tax-rates', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminTaxRate = (id: number, payload: Partial<TaxRatePayload>) =>
  apiRequest<TaxRateRecord>(`/tax-rates/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const getDeliveryMethods = () =>
  apiRequest<DeliveryMethodRecord[]>('/delivery-methods')

export const createDeliveryMethod = (payload: DeliveryMethodPayload) =>
  apiRequest<DeliveryMethodRecord>('/delivery-methods', {
    method: 'POST',
    body: JSON.stringify(payload),
  })

export const getDeliveryZones = () =>
  apiRequest<DeliveryZoneRecord[]>('/delivery-zones')

export const createDeliveryZone = (payload: DeliveryZonePayload) =>
  apiRequest<DeliveryZoneRecord>('/delivery-zones', {
    method: 'POST',
    body: JSON.stringify(payload),
  })

export const createDeliveryZoneRate = (zoneId: number, payload: DeliveryZoneRatePayload) =>
  apiRequest<DeliveryZoneRateRecord>(`/delivery-zones/${zoneId}/rates`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })

export const getAdminRoles = () => apiRequest<RoleRecord[]>('/admin/roles')

export const createAdminRole = (payload: Pick<RoleRecord, 'name' | 'slug' | 'description'>) =>
  apiRequest<RoleRecord>('/admin/roles', { method: 'POST', body: JSON.stringify(payload) })

export const updateAdminRole = (
  id: number,
  payload: Partial<Pick<RoleRecord, 'name' | 'slug' | 'description'>>
) => apiRequest<RoleRecord>(`/admin/roles/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const syncAdminRolePermissions = (roleId: number, permissionIds: number[]) =>
  apiRequest<RoleRecord>(`/admin/roles/${roleId}/permissions`, {
    method: 'PUT',
    body: JSON.stringify({ permission_ids: permissionIds }),
  })

export const syncAdminStaffRoles = (staffId: number, roleIds: number[]) =>
  apiRequest<StaffUser>(`/admin/users/${staffId}/roles`, {
    method: 'PUT',
    body: JSON.stringify({ role_ids: roleIds }),
  })

export const getAdminModules = () => apiRequest<ApplicationModuleRecord[]>('/admin/modules')

export const updateAdminModule = (id: number, payload: Partial<Pick<ApplicationModuleRecord, 'is_enabled'>>) =>
  apiRequest<ApplicationModuleRecord>(`/admin/modules/${id}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })

export const getProviderIntegrations = () =>
  apiRequest<ProviderIntegrationRecord[]>('/admin/integrations')

export const createProviderIntegration = (payload: ProviderIntegrationPayload) =>
  apiRequest<ProviderIntegrationRecord>('/admin/integrations', {
    method: 'POST',
    body: JSON.stringify(payload),
  })

export const updateProviderIntegration = (id: number, payload: ProviderIntegrationPayload) =>
  apiRequest<ProviderIntegrationRecord>(`/admin/integrations/${id}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })

export const testPaystackIntegration = (id: number) =>
  apiRequest<{ connection_status: string; last_tested_at: string }>(`/admin/integrations/${id}/test-paystack`, {
    method: 'POST',
  })

export const sendIntegrationTestEmail = (id: number, payload: { recipient: string; subject: string; content: string }) =>
  apiRequest<{ id: number; status: string; recipient: string }>(`/admin/integrations/${id}/send-test-email`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })

export const sendIntegrationTestSms = (id: number, payload: { recipient: string; content: string }) =>
  apiRequest<{ id: number; provider_message_id: string | null; status: string; recipient: string }>(
    `/admin/integrations/${id}/send-test-sms`,
    {
      method: 'POST',
      body: JSON.stringify(payload),
    }
  )

export const getAdminNotificationTemplates = () =>
  apiRequest<NotificationTemplateRecord[]>('/admin/notification-templates')

export const updateAdminNotificationTemplate = (id: number, payload: NotificationTemplatePayload) =>
  apiRequest<NotificationTemplateRecord>(`/admin/notification-templates/${id}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })

export type SalesChannelRecord = {
  id: number
  code: string
  name: string
  channel_type: 'shop_pos' | 'storefront' | 'marketplace'
  store_location_id: number
  currency: string
  is_active: boolean
  is_sandbox: boolean
  location?: { id: number; code: string; name: string }
  api_clients_count?: number
}

export type ApiClientRecord = {
  id: number
  name: string
  key_id: string
  scopes: string[]
  allowed_ips: string[] | null
  allowed_origins: string[] | null
  rate_limit_per_minute: number
  is_active: boolean
  expires_at: string | null
  created_at: string
}

export type ChannelProductRecord = {
  id: number
  name: string
  sku: string
  price: string
  is_active: boolean
  pivot: { is_published: boolean; published_at: string | null }
}

export type ChannelWebhookRecord = {
  id: number
  url: string
  event_types: string[]
  is_active: boolean
  last_delivered_at: string | null
  deliveries_count: number
}

export type WebhookDeliveryRecord = {
  id: number
  event_id: string
  event: string
  topic: string
  status: 'pending' | 'sending' | 'delivered' | 'dead_letter'
  attempt_count: number
  response_status: number | null
  created_at: string
  subscription?: { id: number; url: string }
}

export type GeneratedCredential = {
  secret: string
  secret_notice: string
  client?: { id: number; name: string; key_id: string; scopes: string[]; expires_at: string | null }
  subscription?: { id: number; url: string; event_types: string[]; is_active: boolean }
}

export const getSalesChannels = () => apiRequest<SalesChannelRecord[]>('/admin/sales-channels')

export const createSalesChannel = (payload: {
  code: string
  name: string
  channel_type: SalesChannelRecord['channel_type']
  store_location_id: number
  currency: string
  is_sandbox: boolean
}) => apiRequest<SalesChannelRecord>('/admin/sales-channels', { method: 'POST', body: JSON.stringify(payload) })

export const getChannelProducts = (channelId: number) =>
  apiRequest<ChannelProductRecord[]>(`/admin/sales-channels/${channelId}/products`)

export const setChannelProductPublished = (channelId: number, productId: number, isPublished: boolean) =>
  apiRequest<{ product_id: number; is_published: boolean; published_at: string | null }>(
    `/admin/sales-channels/${channelId}/products/${productId}`,
    { method: 'PATCH', body: JSON.stringify({ is_published: isPublished }) }
  )

export const getChannelClients = (channelId: number) =>
  apiRequest<ApiClientRecord[]>(`/admin/sales-channels/${channelId}/clients`)

export const createChannelClient = (
  channelId: number,
  payload: { name: string; scopes: string[]; allowed_origins?: string[] }
) =>
  apiRequest<GeneratedCredential>(`/admin/sales-channels/${channelId}/clients`, { method: 'POST', body: JSON.stringify(payload) })

export const rotateChannelClient = (channelId: number, clientId: number) =>
  apiRequest<GeneratedCredential>(`/admin/sales-channels/${channelId}/clients/${clientId}/rotate`, { method: 'POST', body: '{}' })

export const revokeChannelClient = (channelId: number, clientId: number) =>
  apiRequest<{ id: number; is_active: boolean }>(`/admin/sales-channels/${channelId}/clients/${clientId}`, { method: 'DELETE' })

export const getChannelWebhooks = (channelId: number) =>
  apiRequest<ChannelWebhookRecord[]>(`/admin/sales-channels/${channelId}/webhooks`)

export const createChannelWebhook = (channelId: number, payload: { url: string; event_types: string[] }) =>
  apiRequest<GeneratedCredential>(`/admin/sales-channels/${channelId}/webhooks`, { method: 'POST', body: JSON.stringify(payload) })

export const updateChannelWebhook = (channelId: number, subscriptionId: number, payload: { is_active: boolean }) =>
  apiRequest<ChannelWebhookRecord>(`/admin/sales-channels/${channelId}/webhooks/${subscriptionId}`, { method: 'PATCH', body: JSON.stringify(payload) })

export const rotateChannelWebhook = (channelId: number, subscriptionId: number) =>
  apiRequest<GeneratedCredential>(`/admin/sales-channels/${channelId}/webhooks/${subscriptionId}/rotate`, { method: 'POST', body: '{}' })

export const getChannelWebhookDeliveries = (channelId: number) =>
  apiRequest<PaginatedData<WebhookDeliveryRecord>>(`/admin/sales-channels/${channelId}/webhook-deliveries?per_page=50`)

export const replayChannelWebhookDelivery = (channelId: number, deliveryId: number) =>
  apiRequest<WebhookDeliveryRecord>(`/admin/sales-channels/${channelId}/webhook-deliveries/${deliveryId}/replay`, { method: 'POST', body: '{}' })
