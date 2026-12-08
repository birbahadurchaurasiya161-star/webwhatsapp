import { useContext } from 'react'
import { AuthContext } from '@/context/auth-context'

/** const { session, logout } = useAuth() — किसी भी component में login user */
export function useAuth() {
  const context = useContext(AuthContext)
  if (!context) {
    throw new Error('useAuth must be used inside <AuthProvider>')
  }
  return context
}
