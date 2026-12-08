import { useApiData } from '@/hooks/useApiData'
import { authService } from '@/services/authService'

/** इस workspace के active team members (assign dropdowns के लिए) */
export function useWorkspaceMembers() {
  const workspace = useApiData(() => authService.workspace(), 'workspace-members')
  return (workspace.data?.members ?? []).filter((m) => m.status === 'active')
}
