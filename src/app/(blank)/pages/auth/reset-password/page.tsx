import type { Metadata } from 'next'

import ResetPassword from '@/views/pages/auth/reset-password'

export const metadata: Metadata = {
  title: 'Reset password | RetailPro',
  description: 'Set a new password for your RetailPro staff account.',
}

type ResetPasswordPageProps = {
  searchParams: Promise<{ reset?: string | string[] }>
}

const ResetPasswordPage = async ({ searchParams }: ResetPasswordPageProps) => {
  const params = await searchParams
  const reset = typeof params.reset === 'string' ? params.reset : ''
  let email = ''
  let token = ''

  if (reset) {
    try {
      const payload: unknown = JSON.parse(Buffer.from(reset, 'base64url').toString('utf8'))

      if (
        typeof payload === 'object' &&
        payload !== null &&
        'email' in payload &&
        'token' in payload &&
        typeof payload.email === 'string' &&
        typeof payload.token === 'string'
      ) {
        email = payload.email
        token = payload.token
      }
    } catch {
      email = ''
      token = ''
    }
  }

  return <ResetPassword email={email} token={token} />
}

export default ResetPasswordPage
