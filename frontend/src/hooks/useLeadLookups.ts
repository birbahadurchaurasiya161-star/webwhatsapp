import { useApiData } from '@/hooks/useApiData'
import { authService } from '@/services/authService'
import { leadService } from '@/services/leadService'

/** Lead form / filters के लिए: इस workspace के lead sources और active team members */
export function useLeadLookups() {
  const sources = useApiData(() => leadService.sources(), 'lead-sources')
  const workspace = useApiData(() => authService.workspace(), 'workspace-members')

  return {
    sources: sources.data ?? [],
    members: (workspace.data?.members ?? []).filter((m) => m.status === 'active'),
  }
}
