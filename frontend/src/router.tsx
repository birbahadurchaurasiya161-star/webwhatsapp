import { createBrowserRouter, Outlet } from 'react-router'
import { AdminGuestRoute, AdminProtectedRoute } from '@/components/admin/AdminRouteGuards'
import { GuestRoute, ProtectedRoute } from '@/components/auth/RouteGuards'
import { AdminAuthProvider } from '@/context/AdminAuthProvider'
import { AdminLayout } from '@/layouts/AdminLayout'
import { AppLayout } from '@/layouts/AppLayout'
import { AdminAuditLogsPage } from '@/pages/admin/AdminAuditLogsPage'
import { AdminDashboardPage } from '@/pages/admin/AdminDashboardPage'
import { AdminLoginPage } from '@/pages/admin/AdminLoginPage'
import { AdminPlansPage } from '@/pages/admin/AdminPlansPage'
import { AdminSettingsPage } from '@/pages/admin/AdminSettingsPage'
import { AdminTenantDetailPage } from '@/pages/admin/AdminTenantDetailPage'
import { AdminTenantsPage } from '@/pages/admin/AdminTenantsPage'
import { AdminUsersPage } from '@/pages/admin/AdminUsersPage'
import { AuthLayout } from '@/layouts/AuthLayout'
import { CheckEmailPage } from '@/pages/auth/CheckEmailPage'
import { ForgotPasswordPage } from '@/pages/auth/ForgotPasswordPage'
import { ResetPasswordPage } from '@/pages/auth/ResetPasswordPage'
import { LoginPage } from '@/pages/auth/LoginPage'
import { RegisterPage } from '@/pages/auth/RegisterPage'
import { VerifyEmailPage } from '@/pages/auth/VerifyEmailPage'
import { DashboardPage } from '@/pages/DashboardPage'
import { HomePage } from '@/pages/HomePage'
import { NotFoundPage } from '@/pages/NotFoundPage'
import { StatusPage } from '@/pages/StatusPage'

/**
 * सारे URLs (routes) यहीं तय होते हैं।
 *   GuestRoute     → सिर्फ़ बिना login (login के बाद /dashboard)
 *   ProtectedRoute → login + verified email ज़रूरी (नहीं तो /login)
 */
export const router = createBrowserRouter([
  {
    /*
     * Super Admin Panel — अलग session provider + layout।
     * UI guard सिर्फ़ सुविधा के लिए; असली रोक API पर (super.admin middleware → 403)।
     */
    path: 'admin',
    element: (
      <AdminAuthProvider>
        <Outlet />
      </AdminAuthProvider>
    ),
    children: [
      { path: 'login', element: <AdminGuestRoute><AdminLoginPage /></AdminGuestRoute> },
      {
        element: (
          <AdminProtectedRoute>
            <AdminLayout />
          </AdminProtectedRoute>
        ),
        children: [
          { index: true, element: <AdminDashboardPage /> },
          { path: 'businesses', element: <AdminTenantsPage /> },
          { path: 'businesses/:id', element: <AdminTenantDetailPage /> },
          { path: 'users', element: <AdminUsersPage /> },
          { path: 'plans', element: <AdminPlansPage /> },
          { path: 'audit-logs', element: <AdminAuditLogsPage /> },
          { path: 'settings', element: <AdminSettingsPage /> },
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
  {
    // Login / sign up / email verification — अलग layout (बिना header/footer)
    element: <AuthLayout />,
    children: [
      { path: 'login', element: <GuestRoute><LoginPage /></GuestRoute> },
      { path: 'register', element: <RegisterPage /> },
      // Forgot / reset — login हो या न हो, दोनों में खुलें (email link किसी भी browser में खुल सकता है)
      { path: 'forgot-password', element: <ForgotPasswordPage /> },
      { path: 'reset-password/:token', element: <ResetPasswordPage /> },
      {
        path: 'verify-email/notice',
        element: (
          <ProtectedRoute allowUnverified>
            <CheckEmailPage />
          </ProtectedRoute>
        ),
      },
      { path: 'verify-email/success', element: <VerifyEmailPage /> },
      // Email वाला link: /verify-email/{user}/{hash}?expires=…&signature=…
      { path: 'verify-email/:user/:hash', element: <VerifyEmailPage /> },
    ],
  },
  {
    path: '/',
    element: <AppLayout />,
    children: [
      { index: true, element: <HomePage /> },
      { path: 'status', element: <StatusPage /> },
      {
        path: 'dashboard',
        element: (
          <ProtectedRoute>
            <DashboardPage />
          </ProtectedRoute>
        ),
      },
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
