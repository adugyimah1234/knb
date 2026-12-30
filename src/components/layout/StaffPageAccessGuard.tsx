'use client'

import { useEffect, useMemo, useSyncExternalStore } from 'react'
import type { ReactNode } from 'react'

import { usePathname, useRouter } from 'next/navigation'

import {
  getAccessToken,
  getStoredUserSnapshot,
  subscribeToAuthChanges,
} from '@/lib/retail-api'
import { canAccessStaffPath, getStaffLandingPath, getStaffUserFromSnapshot } from '@/lib/staff-access'

const StaffPageAccessGuard = ({ children }: Readonly<{ children: ReactNode }>) => {
  const pathname = usePathname()
  const router = useRouter()
  const userSnapshot = useSyncExternalStore(subscribeToAuthChanges, getStoredUserSnapshot, () => '')
  const user = useMemo(() => getStaffUserFromSnapshot(userSnapshot), [userSnapshot])
  const hasAccess = Boolean(getAccessToken() && user && canAccessStaffPath(pathname, user))

  useEffect(() => {
    if (!getAccessToken() || !user) {
      router.replace('/pages/auth/login')

      return
    }

    if (!hasAccess) router.replace(getStaffLandingPath(user))
  }, [hasAccess, router, user])

  if (!hasAccess) return null

  return children
}

export default StaffPageAccessGuard
