import AuthShell from '@/views/pages/auth/auth-shell'
import LoginForm from '@/views/pages/auth/login/login-form'

const Login = () => {
  return (
    <AuthShell
      eyebrow='Store team access'
      title='Welcome back.'
      description='Sign in to see how your store is doing.'
      note='Staff accounts are created by your store administrator. Your login is protected with secure, token-based access.'
    >
      <LoginForm />
    </AuthShell>
  )
}

export default Login
