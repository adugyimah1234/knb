import UserSettingsTabs from '@/views/pages/user-settings/user-settings-tabs'

const UserSettings = () => {
  return (
    <div>
      <div className='mb-4 md:mb-6 lg:mb-10'>
        <h1 className='text-xl font-bold'>My account</h1>
        <p className='text-muted-foreground'>Manage your staff profile and sign-in password.</p>
      </div>
      <UserSettingsTabs />
    </div>
  )
}

export default UserSettings
