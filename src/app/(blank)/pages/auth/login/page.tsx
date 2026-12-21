import type { Metadata } from 'next'

import Login from '@/views/pages/auth/login'

export const metadata: Metadata = {
  title: 'Sign in | RetailPro',
  description: 'Sign in securely to manage your store.',
}

const LoginPage = () => {
  return <Login />
}

export default LoginPage
