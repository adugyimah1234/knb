import Link from 'next/link'

import { ArrowLeft } from 'lucide-react'

import { Button } from '@/components/ui/button'
import AuthShell from '@/views/pages/auth/auth-shell'
import ResetPasswordForm from '@/views/pages/auth/reset-password/reset-password-form'

type ResetPasswordProps = {
  email: string
  token: string
}

const ResetPassword = ({ email, token }: ResetPasswordProps) => {
  return (
    <AuthShell
      eyebrow='Account recovery'
      title='Choose a new password.'
      description='Create a fresh password for your RetailPro staff account.'
      note='Your new password must be at least 12 characters. Reset links expire after 60 minutes.'
    >
      <div className='flex flex-col gap-5'>
        <ResetPasswordForm email={email} token={token} />
        <Button
          variant='ghost'
          className='w-full text-[#536357] hover:text-[#245b3a]'
          render={<Link href='/pages/auth/login' />}
          nativeButton={false}
        >
          <ArrowLeft data-icon='inline-start' />
          Back to sign in
        </Button>
      </div>
    </AuthShell>
  )
}

export default ResetPassword
