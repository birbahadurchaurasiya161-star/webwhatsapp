import { createBrowserRouter } from 'react-router'
import { AppLayout } from '@/layouts/AppLayout'
import { AuthLayout } from '@/layouts/AuthLayout'
import { CheckEmailPage } from '@/pages/auth/CheckEmailPage'
import { RegisterPage } from '@/pages/auth/RegisterPage'
import { VerifyEmailPage } from '@/pages/auth/VerifyEmailPage'
import { HomePage } from '@/pages/HomePage'
import { NotFoundPage } from '@/pages/NotFoundPage'
import { StatusPage } from '@/pages/StatusPage'

/**
 * सारे URLs (routes) यहीं तय होते हैं।
 * आगे नए pages (login, dashboard, inbox…) यहीं जोड़ेंगे।
 */
export const router = createBrowserRouter([
  {
    // Sign up / email verification — अलग layout (बिना header/footer)
    element: <AuthLayout />,
    children: [
      { path: 'register', element: <RegisterPage /> },
      { path: 'verify-email/notice', element: <CheckEmailPage /> },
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
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
