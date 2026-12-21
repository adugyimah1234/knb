import type { Metadata } from 'next'

import ForgotPassword from '@/views/pages/auth/forgot-password'

export const metadata: Metadata = {
  title: 'Forgot password | RetailPro',
  description: 'Request a secure password reset link for your RetailPro staff account.',
}

const ForgotPasswordPage = () => {
  return <ForgotPassword />
}

export default ForgotPasswordPage
