import { ApiError, type OfflineSalePayload, type PosBootstrapData, type PosSale } from '@/lib/retail-api'

export type OfflineSaleQueueStatus = 'pending' | 'syncing' | 'failed' | 'synced'

export type OfflineSaleQueueEntry = {
  client_order_id: string
  user_id: number
  payload: OfflineSalePayload
  status: OfflineSaleQueueStatus
  created_at: string
  updated_at: string
  attempts: number
  last_error: string | null
  sale_number: string | null
}

type CachedCatalog = {
  user_id: number
  bootstrap: PosBootstrapData
  cached_at: string
}

const databaseName = 'retailpro-pos-offline'
const databaseVersion = 1

const openDatabase = () =>
  new Promise<IDBDatabase>((resolve, reject) => {
    if (typeof indexedDB === 'undefined') {
      reject(new Error('Offline storage is unavailable in this browser.'))

      return
    }

    const request = indexedDB.open(databaseName, databaseVersion)

    request.onupgradeneeded = () => {
      const database = request.result

      if (!database.objectStoreNames.contains('catalogs')) {
        database.createObjectStore('catalogs', { keyPath: 'user_id' })
      }

      if (!database.objectStoreNames.contains('sales')) {
        const sales = database.createObjectStore('sales', { keyPath: 'client_order_id' })

        sales.createIndex('by_user', 'user_id', { unique: false })
      }
    }

    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error ?? new Error('Offline storage could not be opened.'))
    request.onblocked = () => reject(new Error('Offline storage is blocked by another open tab.'))
  })

const transactionComplete = (transaction: IDBTransaction) =>
  new Promise<void>((resolve, reject) => {
    transaction.oncomplete = () => resolve()
    transaction.onerror = () => reject(transaction.error ?? new Error('Offline storage transaction failed.'))
    transaction.onabort = () => reject(transaction.error ?? new Error('Offline storage transaction was aborted.'))
  })

const requestResult = <T>(request: IDBRequest<T>) =>
  new Promise<T>((resolve, reject) => {
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error ?? new Error('Offline storage request failed.'))
  })

export const cachePosBootstrap = async (userId: number, bootstrap: PosBootstrapData) => {
  const database = await openDatabase()
  const transaction = database.transaction('catalogs', 'readwrite')

  transaction.objectStore('catalogs').put({
    user_id: userId,
    bootstrap,
    cached_at: new Date().toISOString()
  } satisfies CachedCatalog)
  await transactionComplete(transaction)
  database.close()
}

export const getCachedPosBootstrap = async (userId: number) => {
  const database = await openDatabase()
  const transaction = database.transaction('catalogs', 'readonly')
  const result = await requestResult(transaction.objectStore('catalogs').get(userId) as IDBRequest<CachedCatalog | undefined>)

  await transactionComplete(transaction)
  database.close()

  return result ?? null
}

export const addOfflineSale = async (userId: number, payload: OfflineSalePayload) => {
  const now = new Date().toISOString()

  const entry: OfflineSaleQueueEntry = {
    client_order_id: payload.client_order_id,
    user_id: userId,
    payload,
    status: 'pending',
    created_at: now,
    updated_at: now,
    attempts: 0,
    last_error: null,
    sale_number: null
  }

  const database = await openDatabase()
  const transaction = database.transaction('sales', 'readwrite')

  transaction.objectStore('sales').add(entry)
  await transactionComplete(transaction)
  database.close()

  return entry
}

export const getOfflineSales = async (userId: number) => {
  const database = await openDatabase()
  const transaction = database.transaction('sales', 'readonly')
  const request = transaction.objectStore('sales').index('by_user').getAll(userId) as IDBRequest<OfflineSaleQueueEntry[]>
  const entries = await requestResult(request)

  await transactionComplete(transaction)
  database.close()

  return entries.sort((left, right) => right.created_at.localeCompare(left.created_at))
}

export const updateOfflineSale = async (
  entry: OfflineSaleQueueEntry,
  update: Partial<Pick<OfflineSaleQueueEntry, 'status' | 'attempts' | 'last_error' | 'sale_number'>>
) => {
  const database = await openDatabase()
  const transaction = database.transaction('sales', 'readwrite')

  transaction.objectStore('sales').put({
    ...entry,
    ...update,
    updated_at: new Date().toISOString()
  } satisfies OfflineSaleQueueEntry)
  await transactionComplete(transaction)
  database.close()
}

export const syncOfflineSaleQueue = async (
  userId: number,
  syncSale: (payload: OfflineSalePayload) => Promise<PosSale>
) => {
  const entries = await getOfflineSales(userId)
  const pending = entries.filter(entry => entry.status === 'pending' || entry.status === 'syncing')
  const results: OfflineSaleQueueEntry[] = []

  for (const entry of pending) {
    await updateOfflineSale(entry, { status: 'syncing', attempts: entry.attempts + 1, last_error: null })

    try {
      const sale = await syncSale(entry.payload)

      const syncedEntry = {
        ...entry,
        status: 'synced' as const,
        attempts: entry.attempts + 1,
        last_error: null,
        sale_number: sale.sale_number,
        updated_at: new Date().toISOString()
      }

      await updateOfflineSale(entry, {
        status: syncedEntry.status,
        attempts: syncedEntry.attempts,
        last_error: null,
        sale_number: syncedEntry.sale_number
      })
      results.push(syncedEntry)
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        await updateOfflineSale(entry, {
          status: 'pending',
          attempts: entry.attempts + 1,
          last_error: error.message
        })

        throw error
      }

      const message = error instanceof Error ? error.message : 'The offline sale could not be synchronized.'
      const isNetworkError = message.includes('Unable to reach the RetailPro API.')

      const failedEntry = {
        ...entry,
        status: isNetworkError ? 'pending' as const : 'failed' as const,
        attempts: entry.attempts + 1,
        last_error: message,
        updated_at: new Date().toISOString()
      }

      await updateOfflineSale(entry, {
        status: failedEntry.status,
        attempts: failedEntry.attempts,
        last_error: message
      })
      results.push(failedEntry)
    }
  }

  return results
}

export const retryFailedOfflineSales = async (userId: number) => {
  const entries = await getOfflineSales(userId)
  const database = await openDatabase()
  const transaction = database.transaction('sales', 'readwrite')
  const now = new Date().toISOString()

  entries
    .filter(entry => entry.status === 'failed')
    .forEach(entry =>
      transaction.objectStore('sales').put({
        ...entry,
        status: 'pending',
        last_error: null,
        updated_at: now
      } satisfies OfflineSaleQueueEntry)
    )

  await transactionComplete(transaction)
  database.close()
}
