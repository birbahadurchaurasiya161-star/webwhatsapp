import { useState } from 'react'
import { getErrorMessage } from '@/lib/api'
import { taskService } from '@/services/taskService'
import type { Task } from '@/types/task'

/** Checkbox से task पूरा / फिर से खोलना — Tasks page और Tasks card दोनों में */
export function useTaskToggle(onDone: (task: Task) => void, onError: (message: string) => void) {
  const [busyId, setBusyId] = useState<string | null>(null)

  async function toggle(task: Task) {
    setBusyId(task.id)
    try {
      const saved = await taskService.update(task.id, { status: task.status === 'completed' ? 'pending' : 'completed' })
      onDone(saved)
    } catch (e) {
      onError(getErrorMessage(e))
    } finally {
      setBusyId(null)
    }
  }

  return { busyId, toggle }
}
