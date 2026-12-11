import { createBrowserRouter, Outlet } from 'react-router'
import { AdminGuestRoute, AdminProtectedRoute } from '@/components/admin/AdminRouteGuards'
import { GuestRoute, ProtectedRoute } from '@/components/auth/RouteGuards'
import { AdminAuthProvider } from '@/context/AdminAuthProvider'
import { AdminLayout } from '@/layouts/AdminLayout'
import { AppLayout } from '@/layouts/AppLayout'
import { AdminAssetLibraryPage } from '@/pages/admin/AdminAssetLibraryPage'
import { AdminAuditLogsPage } from '@/pages/admin/AdminAuditLogsPage'
import { AdminDashboardPage } from '@/pages/admin/AdminDashboardPage'
import { AdminLoginPage } from '@/pages/admin/AdminLoginPage'
import { AdminPaymentsPage } from '@/pages/admin/AdminPaymentsPage'
import { AdminReportsPage } from '@/pages/admin/AdminReportsPage'
import { AdminSecurityPage } from '@/pages/admin/AdminSecurityPage'
import { AdminSubscriptionsPage } from '@/pages/admin/AdminSubscriptionsPage'
import { AdminSystemPage } from '@/pages/admin/AdminSystemPage'
import { AdminWhatsappPage } from '@/pages/admin/AdminWhatsappPage'
import { AdminPlansPage } from '@/pages/admin/AdminPlansPage'
import { AdminSettingsPage } from '@/pages/admin/AdminSettingsPage'
import { AdminTenantDetailPage } from '@/pages/admin/AdminTenantDetailPage'
import { AdminTenantsPage } from '@/pages/admin/AdminTenantsPage'
import { AdminUsersPage } from '@/pages/admin/AdminUsersPage'
import { AuthLayout } from '@/layouts/AuthLayout'
import { CheckEmailPage } from '@/pages/auth/CheckEmailPage'
import { ForgotPasswordPage } from '@/pages/auth/ForgotPasswordPage'
import { ResetPasswordPage } from '@/pages/auth/ResetPasswordPage'
import { AcceptInvitePage } from '@/pages/auth/AcceptInvitePage'
import { LoginPage } from '@/pages/auth/LoginPage'
import { RegisterPage } from '@/pages/auth/RegisterPage'
import { VerifyEmailPage } from '@/pages/auth/VerifyEmailPage'
import {
  CardIcon,
} from '@/components/icons'
import { DashboardLayout } from '@/layouts/DashboardLayout'
import { BillingPage } from '@/pages/app/BillingPage'
import { ComingSoonPage } from '@/pages/app/ComingSoonPage'
import { ContactDetailPage } from '@/pages/app/ContactDetailPage'
import { ContactsPage } from '@/pages/app/ContactsPage'
import { LeadDetailPage } from '@/pages/app/LeadDetailPage'
import { LeadSourcesPage } from '@/pages/app/LeadSourcesPage'
import { TasksPage } from '@/pages/app/TasksPage'
import { LeadsPage } from '@/pages/app/LeadsPage'
import { DashboardPage } from '@/pages/app/DashboardPage'
import { FacebookCallbackPage } from '@/pages/app/FacebookCallbackPage'
import { IntegrationsPage } from '@/pages/app/IntegrationsPage'
import { InstagramCallbackPage } from '@/pages/app/InstagramCallbackPage'
import { InstagramInboxPage } from '@/pages/app/InstagramInboxPage'
import { WhatsAppInboxPage } from '@/pages/app/WhatsAppInboxPage'
import { WhatsAppTemplatesPage } from '@/pages/app/WhatsAppTemplatesPage'
import { AutomationFlowPage } from '@/pages/app/AutomationFlowPage'
import { AutomationsPage } from '@/pages/app/AutomationsPage'
import { ReportsPage } from '@/pages/app/ReportsPage'
import { AssetLibraryPage } from '@/pages/app/AssetLibraryPage'
import { DesignsPage } from '@/pages/app/DesignsPage'
import { DesignEditorPage } from '@/pages/app/DesignEditorPage'
import { CampaignsPage } from '@/pages/app/CampaignsPage'
import { CampaignEditorPage } from '@/pages/app/CampaignEditorPage'
import { CampaignDetailPage } from '@/pages/app/CampaignDetailPage'
import { ContactListsPage } from '@/pages/app/ContactListsPage'
import { YouTubeCallbackPage } from '@/pages/app/YouTubeCallbackPage'
import { YouTubePage } from '@/pages/app/YouTubePage'
import { SettingsPage } from '@/pages/app/SettingsPage'
import { TeamPage } from '@/pages/app/TeamPage'
import { HomePage } from '@/pages/HomePage'
import { NotFoundPage } from '@/pages/NotFoundPage'
import { StatusPage } from '@/pages/StatusPage'

/**
 * सारे URLs (routes) यहीं तय होते हैं।
 *   GuestRoute     → सिर्फ़ बिना login (login के बाद /dashboard)
 *   ProtectedRoute → login + verified email ज़रूरी (नहीं तो /login)
 */
/** Sidebar modules जो अगले steps में बनेंगे (अभी साफ़ "coming soon", कोई नकली data नहीं) */
const COMING_SOON: { path: string; title: string; icon: typeof CardIcon; description: string }[] = []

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
          { path: 'subscriptions', element: <AdminSubscriptionsPage /> },
          { path: 'payments', element: <AdminPaymentsPage /> },
          { path: 'reports', element: <AdminReportsPage /> },
          { path: 'whatsapp', element: <AdminWhatsappPage /> },
          { path: 'system', element: <AdminSystemPage /> },
          { path: 'audit-logs', element: <AdminAuditLogsPage /> },
          { path: 'library', element: <AdminAssetLibraryPage /> },
          { path: 'settings', element: <AdminSettingsPage /> },
          { path: 'security', element: <AdminSecurityPage /> },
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
      // Team invite link — guest या login, दोनों में खुले
      { path: 'invite/:token', element: <AcceptInvitePage /> },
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
    /*
     * Customer app (sidebar layout) — login + verified email ज़रूरी।
     * Data API से tenant-scoped आता है (tenant middleware); UI guard सिर्फ़ सुविधा के लिए।
     */
    element: (
      <ProtectedRoute>
        <DashboardLayout />
      </ProtectedRoute>
    ),
    children: [
      { path: 'dashboard', element: <DashboardPage /> },
      { path: 'contacts', element: <ContactsPage /> },
      { path: 'contacts/lists', element: <ContactListsPage /> },
      { path: 'contacts/:id', element: <ContactDetailPage /> },
      { path: 'leads', element: <LeadsPage /> },
      { path: 'leads/sources', element: <LeadSourcesPage /> },
      { path: 'tasks', element: <TasksPage /> },
      { path: 'leads/:id', element: <LeadDetailPage /> },
      { path: 'team', element: <TeamPage /> },
      { path: 'integrations', element: <IntegrationsPage /> },
      { path: 'integrations/facebook/callback', element: <FacebookCallbackPage /> },
      { path: 'integrations/instagram/callback', element: <InstagramCallbackPage /> },
      { path: 'instagram', element: <InstagramInboxPage /> },
      { path: 'inbox', element: <WhatsAppInboxPage /> },
      { path: 'templates', element: <WhatsAppTemplatesPage /> },
      { path: 'automation', element: <AutomationsPage /> },
      { path: 'automation/flow/:id', element: <AutomationFlowPage /> },
      { path: 'reports', element: <ReportsPage /> },
      { path: 'library', element: <AssetLibraryPage /> },
      { path: 'designs', element: <DesignsPage /> },
      { path: 'designs/:id', element: <DesignEditorPage /> },
      { path: 'campaigns', element: <CampaignsPage /> },
      { path: 'campaigns/new', element: <CampaignEditorPage /> },
      { path: 'campaigns/:id', element: <CampaignDetailPage /> },
      { path: 'campaigns/:id/edit', element: <CampaignEditorPage /> },
      { path: 'integrations/youtube/callback', element: <YouTubeCallbackPage /> },
      { path: 'youtube', element: <YouTubePage /> },
      { path: 'settings', element: <SettingsPage /> },
      { path: 'billing', element: <BillingPage /> },
      ...COMING_SOON.map(({ path, ...props }) => ({ path, element: <ComingSoonPage {...props} /> })),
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
