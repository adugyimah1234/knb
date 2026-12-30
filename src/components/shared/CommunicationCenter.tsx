'use client'

import { useCallback, useEffect, useMemo, useState, useSyncExternalStore, type FormEvent } from 'react'

import { Bell, Check, LoaderCircle, MessageCircle, Send, UserRound, Users, X } from 'lucide-react'
import { toast } from 'sonner'

import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import {
  acceptChatThread,
  blockChatThread,
  getAppNotifications,
  getChatMessages,
  getChatThreads,
  getCommunicationUsers,
  markAllAppNotificationsRead,
  markAppNotificationRead,
  sendChatMessage,
  startChatThread,
  type AppNotificationRecord,
  type ChatMessageRecord,
  type ChatThreadRecord,
  type StaffDirectoryEntry,
} from '@/lib/communication-api'
import {
  getStoredUserSnapshot,
  isAuthenticatedUser,
  subscribeToAuthChanges,
} from '@/lib/retail-api'

type Panel = 'notifications' | 'chat'

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const roleLabel = (role: string) => {
  const labels: Record<string, string> = {
    admin: 'Administrator',
    manager: 'Manager',
    cashier: 'Cashier',
    rider: 'Delivery rider',
  }

  return labels[role] ?? role
}

const CommunicationCenter = () => {
  const userSnapshot = useSyncExternalStore(
    subscribeToAuthChanges,
    getStoredUserSnapshot,
    () => ''
  )

  const user = useMemo(() => {
    try {
      const value: unknown = JSON.parse(userSnapshot)

      return isAuthenticatedUser(value) ? value : null
    } catch {
      return null
    }
  }, [userSnapshot])

  const [panel, setPanel] = useState<Panel | null>(null)
  const [notifications, setNotifications] = useState<AppNotificationRecord[]>([])
  const [unreadCount, setUnreadCount] = useState(0)
  const [threads, setThreads] = useState<ChatThreadRecord[]>([])
  const [directory, setDirectory] = useState<StaffDirectoryEntry[]>([])
  const [activeThreadId, setActiveThreadId] = useState<number | null>(null)
  const [messages, setMessages] = useState<ChatMessageRecord[]>([])
  const [draft, setDraft] = useState('')
  const [isLoading, setIsLoading] = useState(false)
  const [isSending, setIsSending] = useState(false)

  const activeThread = useMemo(
    () => threads.find(thread => thread.id === activeThreadId) ?? null,
    [activeThreadId, threads]
  )

  const loadNotifications = useCallback(async () => {
    try {
      const result = await getAppNotifications()

      setNotifications(result.notifications)
      setUnreadCount(result.unread_count)
    } catch {
      // The notification panel remains available when a transient request fails.
    }
  }, [])

  const loadThreads = useCallback(async () => {
    try {
      setThreads(await getChatThreads())
    } catch {
      // Keep the last successful chat snapshot while the connection recovers.
    }
  }, [])

  const loadDirectory = useCallback(async () => {
    try {
      setDirectory(await getCommunicationUsers())
    } catch {
      // Directory access is enforced by the API.
    }
  }, [])

  const loadMessages = useCallback(async (threadId: number) => {
    try {
      setMessages(await getChatMessages(threadId))
      await loadThreads()
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }, [loadThreads])

  useEffect(() => {
    if (!user) return

    // Initial API snapshots are intentionally loaded after mount.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadNotifications()
    void loadThreads()
    void loadDirectory()

    const interval = window.setInterval(() => {
      void loadNotifications()
      void loadThreads()
    }, 8000)

    return () => window.clearInterval(interval)
  }, [loadDirectory, loadNotifications, loadThreads, user])

  useEffect(() => {
    if (!activeThreadId) {
      // Clearing a stale conversation is a synchronous effect boundary.
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setMessages([])

      return
    }

    void loadMessages(activeThreadId)
  }, [activeThreadId, loadMessages])

  if (!user) return null

  const openPanel = (nextPanel: Panel) => {
    setPanel(current => current === nextPanel ? null : nextPanel)
  }

  const openThread = (threadId: number) => {
    setPanel('chat')
    setActiveThreadId(threadId)
  }

  const startThread = async (recipientId: number) => {
    setIsLoading(true)

    try {
      const thread = await startChatThread(recipientId)

      await loadThreads()
      setActiveThreadId(thread.id)
      setPanel('chat')
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }

  const acceptThread = async (threadId: number) => {
    try {
      await acceptChatThread(threadId)
      await loadThreads()
      setActiveThreadId(threadId)
      toast.success('Chat request accepted.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  const blockThread = async (threadId: number) => {
    try {
      await blockChatThread(threadId)
      await loadThreads()
      setActiveThreadId(null)
      toast.success('Conversation blocked.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  const sendMessage = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!activeThreadId || !draft.trim()) return

    setIsSending(true)

    try {
      const message = await sendChatMessage(activeThreadId, draft.trim())

      setMessages(current => [...current, message])
      setDraft('')
      await loadThreads()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setIsSending(false)
    }
  }

  const markRead = async (notification: AppNotificationRecord) => {
    if (notification.read_at) return

    try {
      await markAppNotificationRead(notification.id)
      await loadNotifications()
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  const markAllRead = async () => {
    try {
      await markAllAppNotificationsRead()
      await loadNotifications()
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  const chatUnread = threads.reduce((total, thread) => total + thread.unread_count, 0)

  return (
    <div className='relative'>
      <div className='flex items-center gap-1'>
        <Button
          variant='ghost'
          size='icon-sm'
          aria-label='Notifications'
          onClick={() => openPanel('notifications')}
        >
          <Bell />
          {unreadCount > 0 && (
            <span className='absolute -right-0.5 -top-0.5 flex size-4 items-center justify-center rounded-full bg-destructive text-[9px] text-white'>
              {unreadCount > 9 ? '9+' : unreadCount}
            </span>
          )}
        </Button>
        <Button
          variant='ghost'
          size='icon-sm'
          aria-label='Team chat'
          onClick={() => openPanel('chat')}
        >
          <MessageCircle />
          {chatUnread > 0 && (
            <span className='absolute -right-0.5 -top-0.5 flex size-4 items-center justify-center rounded-full bg-primary text-[9px] text-primary-foreground'>
              {chatUnread > 9 ? '9+' : chatUnread}
            </span>
          )}
        </Button>
      </div>

      {panel && (
        <section className='bg-popover text-popover-foreground absolute right-0 top-10 z-[80] flex max-h-[calc(100dvh-7rem)] w-[min(25rem,calc(100vw-1.5rem))] flex-col overflow-hidden rounded-xl border shadow-xl'>
          <div className='flex items-center justify-between border-b px-4 py-3'>
            <div>
              <p className='font-semibold'>{panel === 'notifications' ? 'Notifications' : 'Team chat'}</p>
              <p className='text-xs text-muted-foreground'>
                {panel === 'notifications' ? 'Updates that need your attention' : 'Messages within your store team'}
              </p>
            </div>
            <Button variant='ghost' size='icon-sm' aria-label='Close panel' onClick={() => setPanel(null)}>
              <X />
            </Button>
          </div>

          {panel === 'notifications' ? (
            <div className='flex min-h-0 flex-1 flex-col'>
              <div className='flex items-center justify-between border-b px-4 py-2'>
                <span className='text-xs text-muted-foreground'>{unreadCount} unread</span>
                <Button variant='ghost' size='sm' disabled={unreadCount === 0} onClick={() => void markAllRead()}>
                  Mark all read
                </Button>
              </div>
              <div className='overflow-y-auto'>
                {notifications.length === 0 ? (
                  <p className='p-6 text-center text-sm text-muted-foreground'>You are all caught up.</p>
                ) : notifications.map(notification => (
                  <button
                    key={notification.id}
                    type='button'
                    className={`w-full border-b px-4 py-3 text-left transition-colors hover:bg-muted/50 ${
                      notification.read_at ? 'opacity-70' : 'bg-primary/5'
                    }`}
                    onClick={() => void markRead(notification)}
                  >
                    <span className='flex items-start justify-between gap-3'>
                      <span>
                        <span className='block text-sm font-medium'>{notification.title}</span>
                        <span className='mt-1 block text-xs leading-5 text-muted-foreground'>{notification.message}</span>
                      </span>
                      {!notification.read_at && <span className='mt-1 size-2 shrink-0 rounded-full bg-primary' />}
                    </span>
                    <span className='mt-2 block text-[10px] text-muted-foreground'>
                      {new Date(notification.created_at).toLocaleString()}
                    </span>
                  </button>
                ))}
              </div>
            </div>
          ) : (
            <div className='grid min-h-[28rem] grid-cols-[10rem_minmax(0,1fr)]'>
              <aside className='border-r'>
                <div className='border-b p-2'>
                  <p className='px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground'>
                    {user.role === 'admin' ? 'All staff' : 'Admin & accepted peers'}
                  </p>
                  {directory.map(person => (
                    <button
                      key={person.id}
                      type='button'
                      className='flex w-full items-center gap-2 rounded-md px-2 py-2 text-left text-xs hover:bg-muted'
                      onClick={() => void startThread(person.id)}
                      disabled={isLoading}
                    >
                      <UserRound className='size-3.5 shrink-0' />
                      <span className='min-w-0'>
                        <span className='block truncate font-medium'>{person.name}</span>
                        <span className='block truncate text-[10px] text-muted-foreground'>{roleLabel(person.role)}</span>
                      </span>
                    </button>
                  ))}
                </div>
                <div className='p-2'>
                  <p className='px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground'>Conversations</p>
                  {threads.map(thread => (
                    <button
                      key={thread.id}
                      type='button'
                      className={`flex w-full items-center justify-between gap-2 rounded-md px-2 py-2 text-left text-xs hover:bg-muted ${
                        activeThreadId === thread.id ? 'bg-muted' : ''
                      }`}
                      onClick={() => openThread(thread.id)}
                    >
                      <span className='min-w-0'>
                        <span className='block truncate font-medium'>{thread.peer.name}</span>
                        <span className='block truncate text-[10px] text-muted-foreground'>
                          {thread.status === 'pending' ? 'Request pending' : thread.latest_message?.body ?? 'Start a conversation'}
                        </span>
                      </span>
                      {thread.unread_count > 0 && (
                        <Badge variant='default' className='h-5 min-w-5 justify-center px-1'>{thread.unread_count}</Badge>
                      )}
                    </button>
                  ))}
                </div>
              </aside>

              <div className='flex min-h-0 flex-col'>
                {!activeThread ? (
                  <div className='flex flex-1 flex-col items-center justify-center gap-2 p-6 text-center'>
                    <Users className='size-7 text-muted-foreground' />
                    <p className='text-sm font-medium'>Choose someone to chat with</p>
                    <p className='text-xs text-muted-foreground'>
                      {user.role === 'admin'
                        ? 'Administrators can start a conversation with any active staff member.'
                        : 'Request a chat with another staff member. Your request is sent to them for approval.'}
                    </p>
                  </div>
                ) : (
                  <>
                    <div className='flex items-center justify-between border-b px-3 py-2'>
                      <div>
                        <p className='text-sm font-medium'>{activeThread.peer.name}</p>
                        <p className='text-[10px] text-muted-foreground'>
                          {roleLabel(activeThread.peer.role)} · {activeThread.status}
                        </p>
                      </div>
                      {activeThread.can_accept && (
                        <div className='flex gap-1'>
                          <Button size='sm' variant='outline' onClick={() => void blockThread(activeThread.id)}>Block</Button>
                          <Button size='sm' onClick={() => void acceptThread(activeThread.id)}>
                            <Check data-icon='inline-start' /> Accept
                          </Button>
                        </div>
                      )}
                    </div>
                    <div className='flex-1 overflow-y-auto p-3'>
                      {messages.length === 0 ? (
                        <p className='p-4 text-center text-xs text-muted-foreground'>No messages yet.</p>
                      ) : messages.map(message => (
                        <div
                          key={message.id}
                          className={`mb-2 flex ${message.sender_id === user.id ? 'justify-end' : 'justify-start'}`}
                        >
                          <div className={`max-w-[85%] rounded-lg px-3 py-2 text-xs ${
                            message.sender_id === user.id ? 'bg-primary text-primary-foreground' : 'bg-muted'
                          }`}>
                            <p>{message.body}</p>
                            <p className='mt-1 text-[9px] opacity-70'>
                              {new Date(message.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
                            </p>
                          </div>
                        </div>
                      ))}
                    </div>
                    <form onSubmit={sendMessage} className='flex gap-2 border-t p-3'>
                      <Input
                        value={draft}
                        onChange={event => setDraft(event.target.value)}
                        placeholder={activeThread.status === 'pending' ? 'Request pending...' : 'Write a message...'}
                        disabled={activeThread.status === 'pending' || isSending}
                      />
                      <Button size='icon' type='submit' disabled={activeThread.status === 'pending' || isSending || !draft.trim()}>
                        {isSending ? <LoaderCircle className='animate-spin' /> : <Send />}
                      </Button>
                    </form>
                  </>
                )}
              </div>
            </div>
          )}
        </section>
      )}
    </div>
  )
}

export default CommunicationCenter
