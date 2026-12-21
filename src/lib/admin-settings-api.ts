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

export type ProviderDriver = 'paystack' | 'hubtel_checkout' | 'expresspay' | 'hubtel_sms' | 'smtp'

export type ProviderIntegrationRecord = {
  id: number
  code: string
  name: string
  category: 'payment' | 'sms' | 'email'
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
