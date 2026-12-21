// React Imports
import { useSyncExternalStore } from 'react'

// Next Imports
import { useRouter } from 'next/navigation'

// Third-party Imports
import { LogOutIcon } from 'lucide-react'
import { toast } from 'sonner'

// Component Imports
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu'
import { getStoredUserSnapshot, isAuthenticatedUser, signOut, subscribeToAuthChanges } from '@/lib/retail-api'

const STATIC_USER = {
  fullName: 'Store manager',
  email: 'RetailPro account',
  initials: 'JD'
}

const ProfileDropdown = () => {
  const router = useRouter()
  const userSnapshot = useSyncExternalStore(subscribeToAuthChanges, getStoredUserSnapshot, () => '')
  let user: { name: string; role: string } | null = null

  try {
    const parsed: unknown = JSON.parse(userSnapshot)

    if (isAuthenticatedUser(parsed)) user = { name: parsed.name, role: parsed.role }
  } catch {
    user = null
  }

  const handleSignOut = async () => {
    try {
      await signOut()
      router.replace('/pages/auth/login')
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Sign out failed.')
      router.replace('/pages/auth/login')
    }
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        render={<Button variant='ghost' size='icon' className='relative rounded-full hover:bg-transparent' />}
      >
        <Avatar>
          <AvatarFallback>{user?.name.slice(0, 2).toUpperCase() ?? STATIC_USER.initials}</AvatarFallback>
        </Avatar>
        <span className='ring-card absolute right-0 bottom-0 block size-2 rounded-full bg-green-600 ring-2' />
      </DropdownMenuTrigger>
      <DropdownMenuContent align='end' className='w-60'>
        <DropdownMenuGroup>
          <DropdownMenuLabel className='flex items-center gap-4 px-2 py-2.5 font-normal'>
            <div className='relative'>
              <Avatar className='size-10'>
                <AvatarFallback>{user?.name.slice(0, 2).toUpperCase() ?? 'RP'}</AvatarFallback>
              </Avatar>
              <span className='ring-card absolute right-0 bottom-0 block size-2 rounded-full bg-green-600 ring-2' />
            </div>
            <div className='flex flex-1 flex-col items-start'>
              <span className='text-foreground text-base font-semibold'>{user?.name ?? STATIC_USER.fullName}</span>
              <span className='text-muted-foreground text-sm'>{user?.role ?? 'Store team'}</span>
            </div>
          </DropdownMenuLabel>
        </DropdownMenuGroup>

        <DropdownMenuSeparator />

        <DropdownMenuGroup>
          <DropdownMenuItem variant='destructive' onClick={handleSignOut}>
            <LogOutIcon />
            <span>Sign out</span>
          </DropdownMenuItem>
        </DropdownMenuGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default ProfileDropdown
