import { createBrowserRouter } from 'react-router'
import { GuestRoute, ProtectedRoute } from '@/components/auth/RouteGuards'
import { AppLayout } from '@/layouts/AppLayout'
import { AuthLayout } from '@/layouts/AuthLayout'
import { CheckEmailPage } from '@/pages/auth/CheckEmailPage'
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
    // Login / sign up / email verification — अलग layout (बिना header/footer)
    element: <AuthLayout />,
    children: [
      { path: 'login', element: <GuestRoute><LoginPage /></GuestRoute> },
      { path: 'register', element: <RegisterPage /> },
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
