/** Instagram (official API) — tokens कभी frontend तक नहीं आते */
export interface InstagramAccount {
  id: number
  username: string
  name: string | null
  account_type: string | null
  profile_picture_url: string | null
  status: 'active' | 'error' | 'disconnected'
  is_subscribed: boolean
  last_error: string | null
  token_expires_at: string | null
  last_webhook_at: string | null
  auto_create_leads: boolean
  assigned_user: { id: string; name: string } | null
  connected_by: string | null
  connected_at: string | null
  conversations_count: number
}

export interface InstagramOverview {
  configured: boolean
  required_permissions: string[]
  accounts: InstagramAccount[]
}

export interface InstagramResult {
  message: string
  data: InstagramOverview
}

export interface InstagramConversation {
  id: string
  name: string
  username: string | null
  account: { id: number; username: string } | null
  status: 'open' | 'closed'
  assigned_user: { id: string; name: string } | null
  lead: { id: string; name: string | null; status: string } | null
  contact: { id: string; name: string | null } | null
  referral: { source?: string; ref?: string; ad_title?: string } | null
  last_message_at: string | null
  last_message_preview: string | null
  unread_count: number
  can_reply: boolean
  window_expires_at: string | null
}

export interface InstagramMessage {
  id: number
  direction: 'in' | 'out'
  type: string
  body: string | null
  attachments: { type: string; url?: string; title?: string }[]
  reactions: { customer?: string } | null
  is_deleted: boolean
  status: 'received' | 'queued' | 'sent' | 'failed' | 'read'
  error: string | null
  sent_by: string | null
  sent_at: string | null
}

export interface InstagramAbilities {
  reply: boolean
  assign: boolean
  view_all: boolean
}

export interface InstagramConversationList {
  data: InstagramConversation[]
  meta: { current_page: number; last_page: number; total: number; abilities: InstagramAbilities }
}

export interface InstagramThread {
  data: InstagramConversation & { messages: InstagramMessage[]; has_more: boolean }
  meta: { abilities: InstagramAbilities }
}
