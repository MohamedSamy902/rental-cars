import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react'
import { api, getToken, setToken } from '@/shared/api/client'
import { normalizePermissions, type PermissionRef } from '@/shared/auth/routeAccess'

export type AuthUser = {
  id: number
  name: string
  /** Person-facing label — never a bare role title when identity exists. */
  display_name?: string | null
  email: string
  phone?: string | null
  /** Linked HR employee — used to lock petty-cash spend to self. */
  employee_id?: number | null
  role?: string | null
  role_name?: string | null
  permissions?: string[]
  direct_permissions?: string[]
  is_integrator?: boolean
  feature_flags?: Record<string, boolean>
  operational_flags?: {
    expense_ask_petty_cash_source?: boolean
  }
}

type AuthApi = {
  user: AuthUser | null
  loading: boolean
  /** Login with email or Egyptian mobile phone. */
  login: (login: string, password: string) => Promise<void>
  logout: () => Promise<void>
  /** Replace session user after self-profile save (keeps token; no logout). */
  applyUser: (next: AuthUser) => void
  /** Re-fetch GET /me into AuthContext. */
  refreshUser: () => Promise<AuthUser | null>
  can: (permission: PermissionRef) => boolean
  featureEnabled: (flag: string) => boolean
  isIntegrator: boolean
  featureFlags: Record<string, boolean>
}

const AuthContext = createContext<AuthApi | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<AuthUser | null>(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    const token = getToken()
    if (!token) {
      setLoading(false)
      return
    }
    api<AuthUser>('/me')
      .then(setUser)
      .catch((e) => {
        // امسح التوكن فقط عند رفض المصادقة — أخطاء الشبكة/٥٠٠ لا تسجّل خروجاً كاذباً.
        const status = (e as { status?: number })?.status
        if (status === 401 || status === 403) {
          setToken(null)
          setUser(null)
        }
      })
      .finally(() => setLoading(false))
  }, [])

  const applyUser = useCallback((next: AuthUser) => {
    setUser(next)
  }, [])

  const refreshUser = useCallback(async () => {
    const token = getToken()
    if (!token) {
      setUser(null)
      return null
    }
    try {
      const next = await api<AuthUser>('/me')
      setUser(next)
      return next
    } catch (e) {
      const status = (e as { status?: number })?.status
      if (status === 401 || status === 403) {
        setToken(null)
        setUser(null)
      }
      return null
    }
  }, [])

  const value = useMemo<AuthApi>(() => {
    const isIntegrator = Boolean(user?.is_integrator || user?.role_name === 'super_admin')
    const perms = user?.permissions || []
    const featureFlags = user?.feature_flags || {}
    return {
      user,
      loading,
      isIntegrator,
      featureFlags,
      applyUser,
      refreshUser,
      can(permission: PermissionRef) {
        if (!user) return false
        if (isIntegrator) return true
        return normalizePermissions(permission).some((key) => perms.includes(key))
      },
      featureEnabled(flag: string) {
        if (!(flag in featureFlags)) return true
        return Boolean(featureFlags[flag])
      },
      async login(login, password) {
        const identifier = login.trim()
        const payload = identifier.includes('@')
          ? { login: identifier, email: identifier, password }
          : { login: identifier, phone: identifier, password }
        const res = await api<{ token: string; user: AuthUser }>('/login', {
          method: 'POST',
          json: payload,
        })
        setToken(res.token)
        setUser(res.user)
      },
      async logout() {
        try {
          await api('/logout', { method: 'POST' })
        } catch {
          /* ignore */
        }
        setToken(null)
        setUser(null)
      },
    }
  }, [user, loading, applyUser, refreshUser])

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth outside provider')
  return ctx
}
