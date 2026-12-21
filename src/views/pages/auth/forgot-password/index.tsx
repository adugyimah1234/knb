import Link from 'next/link'

import { ArrowLeft } from 'lucide-react'

import { Button } from '@/components/ui/button'
import AuthShell from '@/views/pages/auth/auth-shell'
import ForgotPasswordForm from '@/views/pages/auth/forgot-password/forgot-password-form'

const ForgotPassword = () => {
  return (
    <AuthShell
      eyebrow='Account recovery'
      title='Forgot your password?'
      description='Enter your staff email and we’ll send a secure link to reset your password.'
      note='For security, we’ll show the same confirmation whether or not an active staff account uses that email.'
    >
      <div className='flex flex-col gap-5'>
        <ForgotPasswordForm />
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

export default ForgotPassword
