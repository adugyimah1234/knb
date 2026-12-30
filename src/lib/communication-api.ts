import { apiRequest } from '@/lib/retail-api'

export type StaffDirectoryEntry = {
  id: number
  name: string
  email: string
  role: string
  phone: string | null
}

export type ChatThreadRecord = {
  id: number
  status: 'pending' | 'accepted' | 'blocked'
  peer: StaffDirectoryEntry
  latest_message: {
    body: string
    sender_id: number
    created_at: string
  } | null
  unread_count: number
  accepted_at: string | null
  created_at: string
  can_accept: boolean
}

export type ChatMessageRecord = {
  id: number
  sender_id: number
  sender_name: string
  body: string
  read_at: string | null
  created_at: string
}

export type AppNotificationRecord = {
  id: number
  type: string
  title: string
  message: string
  action_url: string | null
  data: Record<string, unknown> | null
  read_at: string | null
  created_at: string
}

export const getCommunicationUsers = () =>
  apiRequest<StaffDirectoryEntry[]>('/communication/users')

export const getChatThreads = () =>
  apiRequest<ChatThreadRecord[]>('/communication/threads')

export const startChatThread = (recipientId: number) =>
  apiRequest<ChatThreadRecord>('/communication/threads', {
    method: 'POST',
    body: JSON.stringify({ recipient_id: recipientId }),
  })

export const acceptChatThread = (threadId: number) =>
  apiRequest<ChatThreadRecord>(`/communication/threads/${threadId}/accept`, { method: 'POST', body: '{}' })

export const blockChatThread = (threadId: number) =>
  apiRequest<ChatThreadRecord>(`/communication/threads/${threadId}/block`, { method: 'POST', body: '{}' })

export const getChatMessages = (threadId: number) =>
  apiRequest<ChatMessageRecord[]>(`/communication/threads/${threadId}/messages`)

export const sendChatMessage = (threadId: number, body: string) =>
  apiRequest<ChatMessageRecord>(`/communication/threads/${threadId}/messages`, {
    method: 'POST',
    body: JSON.stringify({ body }),
  })

export const getAppNotifications = () =>
  apiRequest<{ notifications: AppNotificationRecord[]; unread_count: number }>('/notifications')

export const markAppNotificationRead = (id: number) =>
  apiRequest<AppNotificationRecord>(`/notifications/${id}/read`, { method: 'POST', body: '{}' })

export const markAllAppNotificationsRead = () =>
  apiRequest<{ updated: boolean }>('/notifications/read-all', { method: 'POST', body: '{}' })
