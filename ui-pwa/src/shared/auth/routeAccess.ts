/**
 * Single source of truth for SPA route ↔ permission/feature access.
 * Keep aligned with backend `permission:` middleware on matching APIs.
 */

export type PermissionRef = string | readonly string[]

export type RouteAccess = {
  /** Path prefix (`/` is exact when `exact` is true). */
  path: string
  exact?: boolean
  /** Any-of when array. Omit only for integrator-only routes. */
  permission?: PermissionRef
  feature?: string
  integratorOnly?: boolean
}

/** Ordered preference for the post-login / forbidden-redirect landing page. */
export const HOME_CANDIDATES = [
  '/',
  '/maintenance',
  '/bookings',
  '/vehicles',
  '/calendar',
  '/customers',
  '/inventory',
  '/petty-cash',
  '/expenses',
  '/accounts',
  '/reports',
  '/hr',
  '/owners',
  '/violations',
  '/violation-inquiries',
  '/showroom',
  '/notifications',
  '/settings',
  '/staff',
  '/chat',
  '/profile',
] as const

/**
 * Longest-prefix wins (except exact `/`).
 * Detail routes inherit the parent entry (e.g. `/accounts/months/1` → `/accounts`).
 */
export const ROUTE_ACCESS: readonly RouteAccess[] = [
  // Home dashboard needs view of ops data — create-only users land on /bookings or /customers via HOME_CANDIDATES.
  { path: '/', exact: true, permission: ['reports.view', 'contracts.view', 'vehicles.view'] },
  /** List modules: `*.create` alone opens a create shell without requiring `*.view`. Calendar stays view-only (seeing the grid is viewing data). */
  { path: '/vehicles', permission: ['vehicles.view', 'vehicles.create'] },
  { path: '/bookings', permission: ['contracts.view', 'contracts.create'] },
  { path: '/contracts', permission: ['contracts.view', 'contracts.create'] },
  { path: '/calendar', permission: 'contracts.view' },
  { path: '/showroom', permission: 'showroom.run', feature: 'showroom' },
  { path: '/maintenance', permission: ['maintenance.view', 'maintenance.create'] },
  { path: '/inventory', permission: ['inventory.view', 'inventory.create'], feature: 'inventory' },
  { path: '/petty-cash', permission: ['petty_cash.view', 'petty_cash.manage', 'petty_cash.self_topup', 'hr.custody'], feature: 'petty_cash' },
  { path: '/expenses', permission: ['expenses.view', 'expenses.create', 'hr.expenses'] },
  { path: '/owners', permission: ['owners.view', 'owners.create'] },
  { path: '/violations', permission: ['violations.view', 'violations.create'] },
  { path: '/violation-inquiries', permission: 'violations.view' },
  { path: '/customers', permission: ['customers.view', 'customers.create'] },
  { path: '/department-notice', permission: 'department_notice.print', feature: 'department_notice' },
  { path: '/accounts', permission: 'accounting.view' },
  { path: '/reports', permission: ['reports.view', 'accounting.view'] },
  { path: '/hr', permission: 'hr.view', feature: 'hr' },
  { path: '/chat', permission: ['chat.view', 'chat.create'], feature: 'chat' },
  { path: '/staff', permission: 'staff.view' },
  { path: '/audit-logs', permission: 'audit.view' },
  { path: '/notifications', permission: 'notifications.view' },
  { path: '/settings', permission: 'settings.view' },
  { path: '/profile' },
  { path: '/integrator', integratorOnly: true },
]

export type AccessHelpers = {
  can: (permission: PermissionRef) => boolean
  featureEnabled: (flag: string) => boolean
  isIntegrator: boolean
}

type AccessUser = {
  permissions?: string[] | null
  is_integrator?: boolean
  role_name?: string | null
  feature_flags?: Record<string, boolean> | null
}

/** Build access helpers from a user payload (e.g. right after login). */
export function accessHelpersFromUser(user: AccessUser | null | undefined): AccessHelpers {
  const isIntegrator = Boolean(user?.is_integrator || user?.role_name === 'super_admin')
  const perms = user?.permissions || []
  const featureFlags = user?.feature_flags || {}
  return {
    isIntegrator,
    can(permission) {
      if (!user) return false
      if (isIntegrator) return true
      return normalizePermissions(permission).some((key) => perms.includes(key))
    },
    featureEnabled(flag) {
      if (!(flag in featureFlags)) return true
      return Boolean(featureFlags[flag])
    },
  }
}

export function normalizePermissions(permission: PermissionRef): string[] {
  if (typeof permission === 'string') return [permission]
  return [...permission]
}

export function matchRouteAccess(pathname: string): RouteAccess | null {
  const path = pathname.split('?')[0] || '/'
  if (path === '/') {
    return ROUTE_ACCESS.find((r) => r.path === '/' && r.exact) ?? null
  }

  let best: RouteAccess | null = null
  for (const rule of ROUTE_ACCESS) {
    if (rule.exact) continue
    if (path === rule.path || path.startsWith(`${rule.path}/`)) {
      if (!best || rule.path.length > best.path.length) best = rule
    }
  }
  return best
}

export function isRouteAllowed(pathname: string, helpers: AccessHelpers): boolean {
  const rule = matchRouteAccess(pathname)
  if (!rule) return true
  if (rule.integratorOnly) return helpers.isIntegrator
  if (rule.feature && !helpers.featureEnabled(rule.feature)) return false
  if (rule.permission && !helpers.can(rule.permission)) return false
  return true
}

/** First navigable home for the current user (never returns a forbidden path). */
export function firstAccessiblePath(helpers: AccessHelpers): string {
  for (const path of HOME_CANDIDATES) {
    if (isRouteAllowed(path, helpers)) return path
  }
  for (const rule of ROUTE_ACCESS) {
    if (rule.integratorOnly) continue
    if (isRouteAllowed(rule.path, helpers)) return rule.path
  }
  return '/login'
}

/** Nav/command-palette filter for a declared destination. */
export function canSeeNavTo(to: string, helpers: AccessHelpers): boolean {
  return isRouteAllowed(to, helpers)
}
