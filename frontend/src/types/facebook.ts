/** Facebook Lead Ads integration — tokens कभी frontend तक नहीं आते */
export interface FacebookLeadForm {
  id: number
  form_id: string
  name: string
  fb_status: string | null
  is_enabled: boolean
  assigned_user: { id: string; name: string } | null
  leads_count: number
  duplicates_count: number
  last_lead_at: string | null
  last_synced_at: string | null
}

export interface FacebookPage {
  id: number
  page_id: string
  name: string
  status: 'active' | 'error' | 'disconnected'
  is_subscribed: boolean
  last_error: string | null
  last_lead_at: string | null
  forms: FacebookLeadForm[]
}

export interface FacebookOverview {
  configured: boolean
  connected: boolean
  required_permissions: string[]
  integration: {
    status: 'active' | 'error' | 'disconnected'
    facebook_user: string | null
    token_expires_at: string | null
    data_access_expires_at: string | null
    last_error: string | null
    last_checked_at: string | null
    connected_at: string | null
    connected_by: string | null
  } | null
  pages: FacebookPage[]
}

export interface FacebookResult {
  message: string
  data: FacebookOverview
}
