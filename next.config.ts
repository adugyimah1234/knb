import type { NextConfig } from 'next'

const nextConfig: NextConfig = {
  basePath: process.env.BASEPATH ?? '',
  reactStrictMode: true,
  pageExtensions: ['js', 'jsx', 'ts', 'tsx'],
  turbopack: {
    root: process.cwd(),
  },
  redirects: async () => {
    return [
      {
        source: '/',
        destination: '/dashboard/orders',
        permanent: true
      },
      {
        source: '/login',
        destination: '/pages/auth/login',
        permanent: false
      },
      {
        source: '/forgot-password',
        destination: '/pages/auth/forgot-password',
        permanent: false
      },
      {
        source: '/reset-password',
        destination: '/pages/auth/reset-password',
        permanent: false
      },
      {
        source: '/apps/users',
        destination: '/apps/users/list',
        permanent: true
      }
    ]
  }
}

export default nextConfig
