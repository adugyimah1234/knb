import { apiRequest, type PaginatedData } from '@/lib/retail-api'
import type { EmployeeRecord, StoreLocationRecord } from '@/lib/admin-settings-api'

export type WorkforceShift = {
  id: number
  name: string
  starts_at: string
  ends_at: string
  break_minutes: number
  crosses_midnight: boolean
  is_active: boolean
  assignments_count: number
}

export type ShiftAssignmentRecord = {
  id: number
  user_id: number
  shift_id: number
  store_location_id: number | null
  date: string
  status: 'scheduled' | 'cancelled' | 'completed' | 'no_show'
  note: string | null
  user?: { id: number; name: string; email: string; role: string }
  shift: Pick<WorkforceShift, 'id' | 'name' | 'starts_at' | 'ends_at' | 'break_minutes' | 'crosses_midnight'>
  store_location?: Pick<StoreLocationRecord, 'id' | 'name'> | null
  attendance_record?: { id: number; status: string } | null
}

export type AttendanceRecord = {
  id: number
  user_id: number
  shift_assignment_id: number | null
  store_location_id: number | null
  clock_in_at: string
  clock_out_at: string | null
  break_minutes: number
  worked_minutes: string | null
  status: 'open' | 'completed'
  note: string | null
  user?: { id: number; name: string; email: string }
  shift_assignment?: {
    id: number
    shift?: { id: number; name: string }
  } | null
  store_location?: { id: number; name: string } | null
}

const getAllPages = async <T,>(path: string) => {
  const records: T[] = []
  let page = 1
  let lastPage = 1

  do {
    const result = await apiRequest<PaginatedData<T>>(`${path}&page=${page}`)

    records.push(...result.data)
    lastPage = result.last_page
    page += 1
  } while (page <= lastPage)

  return records
}

export const getWorkforceEmployees = () =>
  getAllPages<EmployeeRecord>('/employees?per_page=100')

export const getWorkforceShifts = () => apiRequest<WorkforceShift[]>('/shifts')

export const createWorkforceShift = (shift: {
  name: string
  starts_at: string
  ends_at: string
  break_minutes: number
}) =>
  apiRequest<WorkforceShift>('/shifts', {
    method: 'POST',
    body: JSON.stringify(shift),
  })

export const updateWorkforceShift = (
  shiftId: number,
  shift: Partial<Pick<WorkforceShift, 'name' | 'starts_at' | 'ends_at' | 'break_minutes' | 'is_active'>>
) =>
  apiRequest<WorkforceShift>(`/shifts/${shiftId}`, {
    method: 'PATCH',
    body: JSON.stringify(shift),
  })

export const getShiftAssignments = async (from: string, to: string) => {
  const search = new URLSearchParams({ from, to, per_page: '100' })

  return getAllPages<ShiftAssignmentRecord>(`/shift-assignments?${search.toString()}`)
}

export const assignWorkforceShift = (assignment: {
  user_id: number
  shift_id: number
  date: string
  store_location_id?: number
  note?: string
}) =>
  apiRequest<ShiftAssignmentRecord>('/shift-assignments', {
    method: 'POST',
    body: JSON.stringify(assignment),
  })

export const updateShiftAssignment = (
  assignmentId: number,
  update: { status?: 'cancelled' | 'no_show'; shift_id?: number; date?: string; note?: string }
) =>
  apiRequest<ShiftAssignmentRecord>(`/shift-assignments/${assignmentId}`, {
    method: 'PATCH',
    body: JSON.stringify(update),
  })

export const getAttendanceRecords = (filters: {
  from?: string
  to?: string
  status?: 'open' | 'completed'
  page?: number
}) => {
  const search = new URLSearchParams({ per_page: '100', page: String(filters.page ?? 1) })

  if (filters.from) search.set('from', filters.from)
  if (filters.to) search.set('to', filters.to)
  if (filters.status) search.set('status', filters.status)

  return apiRequest<PaginatedData<AttendanceRecord>>(`/attendance?${search.toString()}`)
}

export const clockIn = (input: { shift_assignment_id?: number }) =>
  apiRequest<AttendanceRecord>('/attendance/clock-in', {
    method: 'POST',
    body: JSON.stringify(input),
  })

export const clockOut = (breakMinutes?: number) =>
  apiRequest<AttendanceRecord>('/attendance/clock-out', {
    method: 'POST',
    body: JSON.stringify(typeof breakMinutes === 'number' ? { break_minutes: breakMinutes } : {}),
  })
